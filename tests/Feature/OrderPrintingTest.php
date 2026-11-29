<?php

use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\User;
use App\Services\OrderPrintingService;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['restaurant.printing.token' => str_repeat('a', 64)]);
    // It is 17:00 in Paris and the first slot is at 18:00: these tests print at once (the delay has its own tests below).
    RestaurantSetting::query()->whereKey(1)->update(['print_lead_minutes' => 240]);
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->customer = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $product = Product::create(['name' => 'Curry — Poulet', 'price' => 1200]);
    // Orders are accepted by default: only accepted orders are printed automatically.
    $this->makeOrder = function ($date = '2026-09-18', bool $accepted = true) use ($product) {
        $order = app(OrderService::class)->place(
            $this->customer, app(SlotService::class)->forDate($date)[0]['id'], '0612345678',
            (string) Str::uuid(), ['product:'.$product->id => 2], customerMessage: "Sans oignons\n<script>alert(1)</script>"
        );
        if ($accepted) {
            $order->update(['status' => 'preparing']);
        }

        return $order;
    };
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('tickets require admin and contain escaped snapshots and only the restaurant current day', function () {
    $order = ($this->makeOrder)();
    $future = ($this->makeOrder)('2026-09-19');
    $this->get(route('admin.orders.tickets'))->assertRedirect(route('login'));
    $this->actingAs($this->customer)->get(route('admin.orders.tickets'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.orders.tickets', ['date' => '2026-09-19', 'width' => 58]))
        ->assertOk()->assertSee('data-ticket="'.$order->id.'"', false)
        ->assertDontSee('data-ticket="'.$future->id.'"', false)
        ->assertSee('<span class="dish-qty">2×</span><span class="dish-name">Curry — Poulet</span>', false)->assertSee($order->number)
        ->assertSee($order->customer_message)->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('width: 58mm', false)->assertSee('size: 58mm', false)
        // Regression: a fixed page height on computers centred the ticket on the roll paper (white bands).
        ->assertSee('@page { margin: 0; }', false)
        ->assertSee('@media (pointer: coarse) { @page { size: 58mm', false);
    $this->getJson(route('admin.orders.tickets', ['width' => 999]))->assertUnprocessable();
});

test('agent requires its own secret and automatically claims each eligible order once', function () {
    $order = ($this->makeOrder)();
    ($this->makeOrder)('2026-09-19');
    $cancelled = ($this->makeOrder)();
    $cancelled->update(['status' => 'cancelled']);
    $this->postJson('/api/printing/claim')->assertUnauthorized();
    $this->actingAs($this->admin)->postJson('/api/printing/claim')->assertUnauthorized();
    $this->withToken(str_repeat('a', 64));
    $job = $this->postJson('/api/printing/claim')->assertOk()->json('job');
    expect($job['text'])->toContain('COMMANDE '.$order->label(), '2 x Curry — Poulet', 'Sans oignons');
    $this->postJson('/api/printing/claim')->assertJsonPath('job', null);
    $this->postJson('/api/printing/jobs/'.$job['id'].'/acknowledge', ['token' => (string) Str::uuid(), 'success' => true])->assertOk();
    expect(DB::table('order_print_jobs')->value('status'))->toBe('printing');
    $this->postJson('/api/printing/jobs/'.$job['id'].'/acknowledge', ['token' => $job['token'], 'success' => true])->assertOk();
    $this->postJson('/api/printing/claim')->assertJsonPath('job', null);
    expect(DB::table('order_print_jobs')->value('status'))->toBe('submitted');
});

test('daily batch is idempotent includes all statuses and does not duplicate automatic pending work', function () {
    ($this->makeOrder)();
    ($this->makeOrder)()->update(['status' => 'completed']);
    ($this->makeOrder)()->update(['status' => 'cancelled']);
    ($this->makeOrder)('2026-09-19');
    $batch = (string) Str::uuid();
    $this->actingAs($this->customer)->post(route('admin.orders.print'), ['batch' => $batch])->assertForbidden();
    $this->actingAs($this->admin)->post(route('admin.orders.print'), ['batch' => $batch])->assertRedirect();
    $this->post(route('admin.orders.print'), ['batch' => $batch])->assertRedirect();
    expect(DB::table('order_print_jobs')->where('status', 'pending')->count())->toBe(3);
    $service = app(OrderPrintingService::class);
    $jobs = [$service->claim(), $service->claim(), $service->claim()];
    expect(array_column($jobs, 'id'))->toHaveCount(3)->and($service->claim())->toBeNull();
});

test('uncertain delivery needs explicit retry and a late acknowledgement cannot affect a new claim', function () {
    ($this->makeOrder)();
    $service = app(OrderPrintingService::class);
    $first = $service->claim();
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(6));
    expect($service->claim())->toBeNull();
    expect(DB::table('order_print_jobs')->value('status'))->toBe('uncertain');
    $service->retry($first['id']);
    $second = $service->claim();
    expect($second['id'])->toBe($first['id'])->and($second['token'])->not->toBe($first['token']);
    expect($service->acknowledge($first['id'], $first['token'], true, null))->toBeFalse();
    expect($service->acknowledge($second['id'], $second['token'], true, null))->toBeTrue();
});

test('menu snapshots and multiline comments survive printing and old pending tickets are skipped', function () {
    $order = ($this->makeOrder)();
    $order->items()->first()->update(['item_type' => 'menu', 'name' => 'Menu duo', 'composition' => [['name' => 'Curry — Crevettes', 'quantity' => 1]]]);
    $service = app(OrderPrintingService::class);
    expect($service->text($order->load(['slot', 'items'])))->toContain('2 x Menu duo', '- 1 x Curry — Crevettes (par menu)', "Sans oignons\n");
    $service->enqueueToday((string) Str::uuid());
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-19 15:00:00', 'UTC'));
    expect($service->claim())->toBeNull();
});

test('the agent reports its printers and the admin picks the one used for every ticket', function () {
    $this->withToken(str_repeat('a', 64));
    $this->postJson('/api/printing/claim', ['printers' => ['EPSON TM-T20III', 'Microsoft Print to PDF'], 'fallback' => false])
        ->assertOk()->assertJson(['job' => null, 'printer' => null]);
    $this->withToken('');
    $this->actingAs($this->admin)->get(route('admin.orders'))->assertOk()
        ->assertSee('Poste d’impression connecté.')->assertSee('EPSON TM-T20III');

    $this->actingAs($this->admin)->put(route('admin.printing.printer'), ['printer' => 'Imprimante inconnue', 'width' => 80])
        ->assertSessionHasErrors('printer');
    $this->actingAs($this->customer)->put(route('admin.printing.printer'), ['printer' => 'EPSON TM-T20III', 'width' => 58])->assertForbidden();
    $this->actingAs($this->admin)->put(route('admin.printing.printer'), ['printer' => 'EPSON TM-T20III', 'width' => 58])
        ->assertSessionHas('success');

    $order = ($this->makeOrder)();
    $job = $this->withToken(str_repeat('a', 64))->postJson('/api/printing/claim', ['fallback' => false])
        ->assertOk()->assertJson(['printer' => 'EPSON TM-T20III', 'width' => 58])->json('job');
    expect($job['printer'])->toBe('EPSON TM-T20III')->and($job['width'])->toBe(58)->and($job['text'])->toContain($order->number);
});

test('an agent without its own printer keeps tickets queued until one is chosen', function () {
    ($this->makeOrder)();
    $this->withToken(str_repeat('a', 64))->postJson('/api/printing/claim', ['printers' => ['EPSON'], 'fallback' => false])
        ->assertOk()->assertJson(['job' => null]);
    expect(DB::table('order_print_jobs')->where('status', 'pending')->count())->toBe(0);
    // Older agents started with -PrinterName still print with it.
    expect($this->postJson('/api/printing/claim')->assertOk()->json('job.printer'))->toBeNull();
});

test('one order ticket is printed directly on the chosen printer, whatever its pickup day', function () {
    $future = ($this->makeOrder)('2026-09-19');
    $this->actingAs($this->admin)->get(route('admin.orders.show', $future))->assertOk()
        ->assertSee('Imprimer ou voir le ticket')->assertDontSee(route('admin.orders.print-one', $future));
    $this->actingAs($this->admin)->post(route('admin.orders.print-one', $future), ['request' => (string) Str::uuid()])
        ->assertSessionHas('error');

    app(OrderPrintingService::class)->reportAgent(['EPSON']);
    app(OrderPrintingService::class)->choosePrinter('EPSON', 80);
    $this->actingAs($this->admin)->get(route('admin.orders.show', $future))->assertOk()
        ->assertSee(route('admin.orders.print-one', $future))->assertSee('Imprimer le ticket');
    $request = (string) Str::uuid();
    $this->actingAs($this->admin)->post(route('admin.orders.print-one', $future), ['request' => $request])
        ->assertSessionHas('success', 'Ticket envoyé à l’imprimante « EPSON ».');
    // Resubmitting the same form does not print twice.
    $this->actingAs($this->admin)->post(route('admin.orders.print-one', $future), ['request' => $request]);

    $this->withToken(str_repeat('a', 64));
    $job = $this->postJson('/api/printing/claim', ['fallback' => false])->assertOk()->json('job');
    expect($job['text'])->toContain($future->number)->and($job['printer'])->toBe('EPSON');
    expect($this->postJson('/api/printing/claim', ['fallback' => false])->json('job'))->toBeNull();

    // A request the agent picks up too late is dropped rather than printed out of the blue.
    $this->actingAs($this->admin)->post(route('admin.orders.print-one', $future), ['request' => (string) Str::uuid()]);
    CarbonImmutable::setTestNow(now()->addMinutes(OrderPrintingService::SINGLE_TICKET_TTL_MINUTES + 1));
    expect($this->postJson('/api/printing/claim', ['fallback' => false])->json('job'))->toBeNull();
});

test('agent tickets use a kitchen layout: large pickup time and number, one block per dish', function () {
    $order = ($this->makeOrder)();
    $order->items()->create(['item_type' => 'menu', 'item_id' => 1, 'name' => 'Menu duo', 'quantity' => 1, 'unit_price' => 1500,
        'composition' => [['name' => 'Nems', 'quantity' => 2]]]);
    $this->withToken(str_repeat('a', 64));
    $lines = collect($this->postJson('/api/printing/claim')->assertOk()->json('job.lines'));
    $styles = $lines->pluck('style', 'text');
    expect($styles['RETRAIT '.substr($order->slot->starts_at, 0, 5)])->toBe('title')
        ->and($styles['COMMANDE '.$order->label()])->toBe('title')
        ->and($styles['3 ARTICLES'])->toBe('center')
        ->and($styles['2 x Curry — Poulet'])->toBe('item')
        // A single menu: no "(par menu)" noise.
        ->and($styles['- 2 x Nems'])->toBe('sub')
        ->and($styles['Sans oignons'])->toBe('bold');
    // A rule closes every dish block.
    $texts = $lines->pluck('text')->all();
    expect($texts[array_search('2 x Curry — Poulet', $texts, true) + 1])->toBe(str_repeat('-', 24))
        ->and($lines->firstWhere('text', str_repeat('-', 24))['style'])->toBe('rule');

    $this->actingAs($this->admin)->get(route('admin.orders.tickets'))->assertOk()
        ->assertSee('<p class="pickup">Retrait '.substr($order->slot->starts_at, 0, 5).'</p>', false)
        ->assertSee('3 articles')
        ->assertSee('<li>- 2 × Nems</li>', false);
});

test('every order prints a kitchen copy and a dining-room copy with boxes to tick', function () {
    $order = ($this->makeOrder)();
    $order->items()->create(['item_type' => 'menu', 'item_id' => 1, 'name' => 'Menu duo', 'quantity' => 1, 'unit_price' => 1500,
        'composition' => [['name' => 'Nems', 'quantity' => 2]]]);
    $this->withToken(str_repeat('a', 64));
    $tickets = $this->postJson('/api/printing/claim')->assertOk()->json('job.tickets');
    expect($tickets)->toHaveCount(2);
    [$kitchen, $room] = array_map(fn ($ticket) => collect($ticket['lines'])->pluck('style', 'text'), $tickets);
    expect($kitchen['CUISINE'])->toBe('title')->and($kitchen['2 x Curry — Poulet'])->toBe('item')->and($kitchen['- 2 x Nems'])->toBe('sub')
        ->and($room['SALLE'])->toBe('title')->and($room['[ ] 2 x Curry — Poulet'])->toBe('item-box')->and($room['[ ] 2 x Nems'])->toBe('sub-box');

    $this->actingAs($this->admin)->get(route('admin.orders.tickets'))->assertOk()
        ->assertSee('data-copy="cuisine"', false)->assertSee('data-copy="salle"', false)
        ->assertSee('<li><span class="box"></span>2 × Nems</li>', false);
});

test('an automatic ticket is printed 30 minutes before pickup, not when the order arrives', function () {
    RestaurantSetting::query()->whereKey(1)->update(['print_lead_minutes' => 30]);
    $first = ($this->makeOrder)(); // pickup 18:00 in Paris, it is 17:00
    $this->withToken(str_repeat('a', 64));
    $this->postJson('/api/printing/claim')->assertOk()->assertJsonPath('job', null);
    expect(DB::table('order_print_jobs')->count())->toBe(0);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:29:00', 'UTC'));
    $this->postJson('/api/printing/claim')->assertJsonPath('job', null);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:30:00', 'UTC'));
    $job = $this->postJson('/api/printing/claim')->assertOk()->json('job');
    expect($job['text'])->toContain('COMMANDE '.$first->label());
    $this->postJson('/api/printing/claim')->assertJsonPath('job', null);
});

test('an order is not printed automatically before the restaurant accepts it', function () {
    $order = ($this->makeOrder)(accepted: false);
    $this->withToken(str_repeat('a', 64));
    $this->postJson('/api/printing/claim')->assertOk()->assertJsonPath('job', null);
    expect(DB::table('order_print_jobs')->count())->toBe(0);

    $order->update(['status' => 'preparing']);
    expect($this->postJson('/api/printing/claim')->assertOk()->json('job.text'))->toContain('COMMANDE '.$order->label());
});

test('a queued automatic ticket is skipped if its order goes back to waiting for acceptance', function () {
    $order = ($this->makeOrder)();
    DB::table('order_print_jobs')->insert(['order_id' => $order->id, 'request_key' => 'auto:'.$order->id, 'automatic' => true,
        'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    $order->update(['status' => 'received']);
    expect(app(OrderPrintingService::class)->claim())->toBeNull()
        ->and(DB::table('order_print_jobs')->value('status'))->toBe('skipped');
});

test('the printing delay is set with the service settings and shown on the board', function () {
    $this->actingAs($this->admin)->get(route('admin.slots'))->assertOk()->assertSee('name="print_lead_minutes"', false)->assertSee('value="240"', false);
    $this->patch(route('admin.settings'), ['default_amount_capacity' => 200, 'print_lead_minutes' => 45])->assertSessionHasNoErrors();
    expect(RestaurantSetting::findOrFail(1)->print_lead_minutes)->toBe(45);
    $this->get(route('admin.orders'))->assertOk()->assertSee('45 min avant son heure de retrait');

    $this->patch(route('admin.settings'), ['default_amount_capacity' => 200, 'print_lead_minutes' => 500])
        ->assertSessionHasErrors(['print_lead_minutes' => 'Indiquez un délai d’impression entre 0 et 240 minutes.']);
    $this->patch(route('admin.settings'), ['default_amount_capacity' => 150])->assertSessionHasNoErrors();
    expect(RestaurantSetting::findOrFail(1)->print_lead_minutes)->toBe(45);
});
