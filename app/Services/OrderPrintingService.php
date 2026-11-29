<?php

namespace App\Services;

use App\Models\Order;
use App\Models\RestaurantSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderPrintingService
{
    public function configured(): bool
    {
        return strlen((string) config('restaurant.printing.token')) >= 32;
    }

    /** Seconds without a poll after which the printing agent is shown as disconnected. */
    public const AGENT_TIMEOUT = 30;

    /** Manual single-ticket requests older than this are dropped instead of printing out of the blue. */
    public const SINGLE_TICKET_TTL_MINUTES = 10;

    /** @return array{printer: ?string, width: int, printers: list<string>, connected: bool} */
    public function settings(): array
    {
        $row = DB::table('printing_settings')->orderBy('id')->first();
        $printers = json_decode((string) ($row->available_printers ?? '[]'), true);

        return [
            'printer' => $row->printer ?? null,
            'width' => (int) ($row->width_mm ?? 80),
            'printers' => is_array($printers) ? array_values(array_filter($printers, 'is_string')) : [],
            'connected' => $row?->agent_seen_at !== null
                && CarbonImmutable::parse($row->agent_seen_at)->greaterThan(now()->subSeconds(self::AGENT_TIMEOUT)),
        ];
    }

    public function choosePrinter(string $printer, int $width): void
    {
        $this->settingsRow();
        DB::table('printing_settings')->orderBy('id')->limit(1)
            ->update(['printer' => $printer, 'width_mm' => $width, 'updated_at' => now()]);
    }

    /** @param list<string> $printers Windows printers installed on the agent's computer. */
    public function reportAgent(?array $printers): void
    {
        $this->settingsRow();
        $data = ['agent_seen_at' => now(), 'updated_at' => now()];
        if ($printers !== null) {
            $data['available_printers'] = json_encode(array_values(array_unique($printers)), JSON_UNESCAPED_UNICODE);
        }
        DB::table('printing_settings')->orderBy('id')->limit(1)->update($data);
    }

    private function settingsRow(): void
    {
        if (! DB::table('printing_settings')->exists()) {
            DB::table('printing_settings')->insert(['width_mm' => 80, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Sends one order's ticket to the printing agent, whatever its pickup day. */
    public function enqueueOne(Order $order, string $request): bool
    {
        return app(RestaurantLock::class)->run(fn () => $this->enqueue($order, 'order:'.$request.':'.$order->id, false) > 0);
    }

    /** @return Builder<Order> */
    public function today(): Builder
    {
        $date = CarbonImmutable::now(RestaurantSetting::query()->findOrFail(1)->timezone)->format('Y-m-d');

        return Order::query()->with(['slot', 'items'])
            ->whereHas('slot', fn (Builder $query) => $query->whereDate('date', $date))
            ->orderBy('time_slot_id')->orderBy('id');
    }

    /**
     * Today's accepted orders whose automatic ticket is due (an order still "received" waits to be accepted): from the set delay before pickup (30 minutes by default).
     * An order placed later than that is printed at once.
     *
     * @return Collection<int, Order>
     */
    public function dueForPrinting(): Collection
    {
        $settings = RestaurantSetting::query()->findOrFail(1);
        $until = CarbonImmutable::now($settings->timezone)->addMinutes(max(0, $settings->print_lead_minutes));

        return $this->today()->whereIn('status', Order::ACCEPTED)->get()->filter(fn (Order $order) => CarbonImmutable::parse(
            $order->slot->date->format('Y-m-d').' '.$order->slot->starts_at, $settings->timezone)->lte($until))->values();
    }

    public function enqueueToday(string $batch): int
    {
        return app(RestaurantLock::class)->run(function () use ($batch) {
            $count = 0;
            foreach ($this->today()->get() as $order) {
                $this->enqueue($order, 'auto:'.$order->id, true);
                DB::table('order_print_jobs')->where('request_key', 'auto:'.$order->id)->where('status', 'pending')
                    ->update(['status' => 'skipped', 'updated_at' => now()]);
                $count += $this->enqueue($order, 'batch:'.$batch.':'.$order->id, false);
            }

            return $count;
        });
    }

    private function enqueue(Order $order, string $key, bool $automatic): int
    {
        return DB::table('order_print_jobs')->insertOrIgnore([
            'order_id' => $order->id, 'request_key' => $key, 'automatic' => $automatic,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{id: int, token: string, title: string, text: string, lines: list<array{text: string, style: string}>, tickets: list<array{title: string, lines: list<array{text: string, style: string}>}>, printer: ?string, width: int}|null */
    public function claim(): ?array
    {
        return app(RestaurantLock::class)->run(function () {
            // Retain uncertain deliveries for explicit review, never print them twice automatically.
            DB::table('order_print_jobs')->where('status', 'printing')->where('claimed_at', '<', now()->subMinutes(5))
                ->update(['status' => 'uncertain', 'error' => 'Le poste n’a pas confirmé l’envoi. Vérifiez l’imprimante avant de relancer.', 'updated_at' => now()]);
            foreach ($this->dueForPrinting() as $order) {
                $this->enqueue($order, 'auto:'.$order->id, true);
            }
            while ($job = DB::table('order_print_jobs')->where('status', 'pending')->orderBy('id')->first()) {
                $order = Order::query()->with(['slot', 'items'])->whereKey($job->order_id)->firstOrFail();
                $today = CarbonImmutable::now(RestaurantSetting::query()->findOrFail(1)->timezone)->format('Y-m-d');
                $single = str_starts_with($job->request_key, 'order:');
                $stale = $single
                    ? CarbonImmutable::parse($job->created_at)->lessThan(now()->subMinutes(self::SINGLE_TICKET_TTL_MINUTES))
                    : $order->slot->date->format('Y-m-d') !== $today || ($job->automatic && ! in_array($order->status, Order::ACCEPTED, true));
                if ($stale) {
                    DB::table('order_print_jobs')->where('id', $job->id)->update(['status' => 'skipped', 'updated_at' => now()]);

                    continue;
                }
                $token = (string) Str::uuid();
                DB::table('order_print_jobs')->where('id', $job->id)->update([
                    'status' => 'printing', 'claim_token' => $token, 'claimed_at' => now(), 'updated_at' => now(),
                ]);

                $settings = $this->settings();

                return ['id' => (int) $job->id, 'token' => $token, 'title' => 'Sithinem '.$order->label(), 'text' => $this->text($order), 'lines' => $this->lines($order),
                    'tickets' => $this->tickets($order),
                    'printer' => $settings['printer'], 'width' => $settings['width']];
            }

            return null;
        });
    }

    public function acknowledge(int $id, string $token, bool $success, ?string $error): bool
    {
        return DB::table('order_print_jobs')->where('id', $id)->where('claim_token', $token)
            ->whereIn('status', ['printing', 'uncertain'])->update([
                'status' => $success ? 'submitted' : 'failed', 'submitted_at' => $success ? now() : null,
                'error' => $success ? null : $error, 'updated_at' => now(),
            ]) > 0;
    }

    public function retry(int $id): void
    {
        DB::table('order_print_jobs')->where('id', $id)->whereIn('status', ['failed', 'uncertain'])
            ->update(['status' => 'pending', 'claim_token' => null, 'claimed_at' => null, 'error' => null, 'updated_at' => now()]);
    }

    public function text(Order $order): string
    {
        return implode("\n", array_column($this->lines($order), 'text'));
    }

    /**
     * The two copies printed for every order: the kitchen ticket, then the dining-room ticket whose dishes
     * and sides have a box to tick when they are handed over.
     *
     * @return list<array{title: string, lines: list<array{text: string, style: string}>}>
     */
    public function tickets(Order $order): array
    {
        return [
            ['title' => 'Sithinem '.$order->label().' cuisine', 'lines' => $this->lines($order)],
            ['title' => 'Sithinem '.$order->label().' salle', 'lines' => $this->lines($order, room: true)],
        ];
    }

    /**
     * Ticket lines with their print style, read by the printing agent. Kitchen-ticket layout: centred header,
     * one block per dish with the quantity in its own column, details indented below, a rule between dishes.
     * Styles: "title" (large, centred), "center" (bold, centred), "large", "bold", "normal",
     * "item" ("2 x Name": quantity column + bold name), "sub" (indented under the dish), "rule" (separator).
     * "item-box" and "sub-box" (room copy) add a box to tick before the dish or side.
     * Older agents print the plain `text` of each line instead.
     *
     * @return list<array{text: string, style: string}>
     */
    public function lines(Order $order, bool $room = false): array
    {
        $lines = [];
        $add = function (string $text, string $style = 'normal') use (&$lines): void {
            // Strip printer/control characters from customer content; line breaks become separate lines.
            foreach (explode("\n", preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $text) ?? '') as $line) {
                $lines[] = ['text' => $line, 'style' => $style];
            }
        };
        $rule = fn () => $add(str_repeat('-', 24), 'rule');

        $box = $room ? '[ ] ' : '';
        $add($room ? 'SALLE' : 'CUISINE', 'title');
        $add('SITHINEM', 'center');
        $add('COMMANDE '.$order->label(), 'title');
        $add($order->number, 'center');
        $rule();
        $add('RETRAIT '.substr($order->slot->starts_at, 0, 5), 'title');
        $add($order->slot->date->format('d/m/Y'), 'center');
        $add($order->customer_name, 'center');
        $add(mb_strtoupper(Order::STATUSES[$order->status]), 'center');
        $rule();
        // How the order is paid, or still has to be: read by the counter at pickup.
        foreach (app(PaymentService::class)->summary($order)['lines'] as $line) {
            $add(mb_strtoupper(str_replace('€', 'EUR', $line)), 'bold');
        }
        $rule();
        $dishes = $order->items->where('item_type', '!=', 'promotion');
        $count = (int) $dishes->sum('quantity');
        $add($count.' ARTICLE'.($count > 1 ? 'S' : ''), 'center');
        $rule();
        foreach ($dishes as $item) {
            $add($box.$item->quantity.' x '.$item->name, $room ? 'item-box' : 'item');
            if ($item->item_type !== 'product') {
                foreach ($item->composition ?? [] as $part) {
                    // Quantities are per menu: say so only when several menus are ordered.
                    $add(($room ? $box : '- ').$part['quantity'].' x '.$part['name'].($item->quantity > 1 ? ' (par menu)' : ''), $room ? 'sub-box' : 'sub');
                }
            }
            $rule();
        }
        $promotions = $order->items->where('item_type', 'promotion');
        foreach ($promotions as $item) {
            // Price information only: the free dishes already have their own line.
            $add(strtoupper($item->name).' : '.number_format($item->unit_price / 100, 2, ',', ' ').' EUR');
        }
        if ($promotions->isNotEmpty()) {
            $rule();
        }
        $add('COMMENTAIRE CLIENT', 'center');
        $add($order->customer_message ?: 'Aucun commentaire.', $order->customer_message ? 'bold' : 'normal');

        return $lines;
    }
}
