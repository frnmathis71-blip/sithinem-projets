<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\RestaurantSetting;
use App\Models\TimeSlot;
use App\Services\AdminOperations;
use App\Services\CatalogManagementService;
use App\Services\CatalogService;
use App\Services\OrderPrintingService;
use App\Services\OrderSearch;
use App\Services\OrderService;
use App\Services\SlotService;
use App\Services\StatisticsService;
use App\Support\OrderPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    public function dashboard(Request $request, StatisticsService $statistics): View
    {
        if (! $request->routeIs('admin.statistics')) {
            return $this->orders($request);
        }
        $settings = RestaurantSetting::query()->findOrFail(1);

        return view('restaurant.admin.dashboard', ['report' => $statistics->report($settings->timezone), 'orders' => Order::query()->with('slot')->whereIn('status', Order::ACTIVE)->whereHas('slot', fn (Builder $q) => $q->whereDate('date', now($settings->timezone)->format('Y-m-d')))->get(), 'pushConfigured' => (bool) config('restaurant.vapid.public_key'), 'failedNotifications' => DB::table('notification_outbox')->whereNull('sent_at')->whereNotNull('last_error')->count()]);
    }

    public function orderFeed(Request $request): JsonResponse
    {
        $board = $this->boardQuery($request);
        $orders = $board['query']->get();
        $html = view('restaurant.admin.order-cards', ['orders' => $orders, 'scope' => $board['scope'], 'date' => $board['date']])->render();
        $pendingHtml = view('restaurant.admin.pending-orders', ['orders' => $orders])->render();
        $day = CarbonImmutable::parse($board['date']);
        $day->locale('fr');

        // "accepted": what the kitchen screen counts, as it only shows the accepted orders to prepare.
        $data = ['preparing' => $orders->whereIn('status', Order::ACTIVE)->count(), 'accepted' => $orders->whereIn('status', Order::ACCEPTED)->count(), 'date' => $board['date'], 'date_label' => $day->translatedFormat('l j F Y'), 'html' => $html, 'pending_html' => $pendingHtml, 'signature' => hash('sha256', $html.$pendingHtml)];
        if ($request->boolean('incoming')) {
            // "Mode commande": today's orders still waiting to be accepted, whatever day or view the board shows.
            $data['incoming'] = app(AdminOperations::class)->incomingOrders()->map(fn (Order $order) => OrderPresenter::order($order))->values()->all();
        }

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    /** Quick search: JSON for the search window (Ctrl+K), a results page otherwise. */
    public function search(Request $request, OrderSearch $search): View|JsonResponse
    {
        $term = mb_substr((string) $request->query('q', ''), 0, 100);
        $orders = $search->find($term);
        if ($request->wantsJson()) {
            return response()->json(['results' => $orders->map(fn (Order $order) => OrderSearch::present($order))->values()->all()])->header('Cache-Control', 'no-store');
        }

        return view('restaurant.admin.search', ['term' => $term, 'results' => $orders->map(fn (Order $order) => OrderSearch::present($order))]);
    }

    public function orders(Request $request): View
    {
        $board = $this->boardQuery($request);

        return view('restaurant.admin.board', ['orders' => $board['query']->get(), 'date' => $board['date'], 'scope' => $board['scope'], 'pushConfigured' => (bool) config('restaurant.vapid.public_key'),
            'printingConfigured' => app(OrderPrintingService::class)->configured(),
            'printer' => app(OrderPrintingService::class)->settings(),
            'printIssues' => DB::table('order_print_jobs')->whereIn('status', ['failed', 'uncertain'])->orderByDesc('id')->limit(20)->get(),
            'printPending' => DB::table('order_print_jobs')->whereIn('status', ['pending', 'printing'])->count(),
            'printLead' => RestaurantSetting::query()->findOrFail(1)->print_lead_minutes,
        ]);
    }

    /** @return array{query: Builder<Order>, date: string, scope: string} */
    private function boardQuery(Request $request): array
    {
        return app(AdminOperations::class)->boardQuery($request);
    }

    public function status(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        $status = app(AdminOperations::class)->changeStatus($request, $order);
        if ($request->wantsJson()) {
            return response()->json(['status' => $status, 'status_label' => Order::STATUSES[$status]]);
        }

        return back()->with('success', $status === 'completed' ? 'Commande terminée et déplacée dans l’historique.' : 'Commande passée à « '.Order::STATUSES[$status].' ».');
    }

    public function addItem(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['item' => 'required|string', 'quantity' => 'required|integer|min:1|max:50']);
        app(OrderService::class)->addItem($order, $request->user(), $data['item'], (int) $data['quantity']);

        return back()->with('success', 'Article ajouté. Nouveau total : '.number_format($order->fresh()->total / 100, 2, ',', ' ').' €.');
    }

    public function removeItem(Request $request, Order $order, int $item): RedirectResponse
    {
        app(OrderService::class)->removeItem($order, $request->user(), $item);

        return back()->with('success', 'Article retiré. Nouveau total : '.number_format($order->fresh()->total / 100, 2, ',', ' ').' €.');
    }

    public function reschedule(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['slot_id' => 'required|integer|exists:time_slots,id']);
        $changed = app(OrderService::class)->reschedule($order, $request->user(), (int) $data['slot_id']);

        return redirect()->route('admin.orders.show', $order)->with('success', $changed ? 'Heure de retrait modifiée. Le client est prévenu.' : 'La commande était déjà sur ce créneau.');
    }

    public function slots(Request $request, SlotService $slots): View
    {
        $request->validate(['date' => 'sometimes|required|date_format:Y-m-d']);
        $settings = RestaurantSetting::query()->findOrFail(1);
        $date = $request->string('date', CarbonImmutable::now($settings->timezone)->format('Y-m-d'))->toString();

        $remaining = app(AdminOperations::class)->remainingSlots($date);

        return view('restaurant.admin.slots', ['settings' => $settings, 'date' => $date, 'slots' => $slots->forDate($date), 'hours' => $slots->hours($date),
            'serviceSlots' => $remaining->count(), 'serviceClosed' => $remaining->isNotEmpty() && $remaining->every(fn (TimeSlot $slot) => $slot->manually_closed),
            'openOrders' => app(AdminOperations::class)->openOrders($date)]);
    }

    public function closeService(Request $request): RedirectResponse
    {
        $closed = $request->boolean('closed');
        $count = app(AdminOperations::class)->setServiceClosed($request);
        $open = $closed ? app(AdminOperations::class)->openOrders($request->string('date')->toString())->count() : 0;

        return back()->with('success', $closed
            ? "Service fermé : {$count} créneau(x) restant(s) ne sont plus proposés aux clients. Les commandes déjà passées sont conservées."
                .($open > 0 ? " Attention : {$open} commande(s) encore en cours, listée(s) en haut de la page." : '')
            : "Service rouvert : {$count} créneau(x) restant(s) sont de nouveau proposés aux clients.");
    }

    public function saveSlot(Request $request, TimeSlot $slot): RedirectResponse
    {
        app(AdminOperations::class)->saveSlot($request, $slot);

        return back()->with('success', 'Créneau mis à jour. Toutes les commandes existantes sont conservées.');
    }

    public function settings(Request $request): RedirectResponse
    {
        app(AdminOperations::class)->saveCapacity($request);

        return back()->with('success', 'Réglages enregistrés. La capacité par défaut s’applique aux créneaux sans personnalisation.');
    }

    public function contact(): View
    {
        return view('restaurant.admin.contact', ['settings' => RestaurantSetting::query()->findOrFail(1)]);
    }

    public function saveContact(Request $request): RedirectResponse
    {
        $data = $request->validate(['contact_phone' => ['nullable', 'string', 'regex:/^\+?[0-9][0-9 .()\-]{7,24}$/']], ['contact_phone.regex' => 'Saisissez un numéro de téléphone valide, par exemple 01 23 45 67 89.']);
        RestaurantSetting::query()->whereKey(1)->update(['contact_phone' => isset($data['contact_phone']) ? trim($data['contact_phone']) : null]);

        return back()->with('success', 'Coordonnées enregistrées. Elles sont visibles sur la page Contact.');
    }

    public function calendar(Request $request): View
    {
        $calendar = app(AdminOperations::class)->calendar($request);

        return view('restaurant.admin.calendar', ['weekly' => DB::table('opening_hours')->orderBy('weekday')->get(), 'exceptions' => DB::table('opening_exceptions')->orderByDesc('date')->get(), ...$calendar]);
    }

    public function reorderProducts(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer|distinct|exists:products,id']);
        app(CatalogManagementService::class)->reorder(array_values(array_map('intval', $data['ids'])));

        return response()->json(['message' => 'Ordre enregistré.']);
    }

    public function productAvailability(Request $request, Product $product): RedirectResponse|JsonResponse
    {
        abort_if($product->parent_id !== null, 404);
        $available = (bool) $request->validate(['available' => 'required|boolean'])['available'];
        app(CatalogManagementService::class)->setAvailable($product, $available);
        $message = '« '.$product->name.' » '.($available ? 'est de nouveau en vente.' : 'est indiqué en rupture : il n’est plus proposé aux clients.');

        return $request->wantsJson() ? response()->json(['message' => $message, 'available' => $available]) : back()->with('success', $message);
    }

    public function toggleDay(string $date): RedirectResponse
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        abort_unless($parsed && $parsed->format('Y-m-d') === $date, 404);
        $open = app(AdminOperations::class)->toggleDay($date);
        $parsed->locale('fr');
        $label = $parsed->translatedFormat('l j F');

        return back()->with('success', ucfirst($label).($open ? ' : restaurant ouvert.' : ' : restaurant fermé. Les commandes déjà passées sont conservées.'));
    }

    public function saveHours(Request $request): RedirectResponse
    {
        app(AdminOperations::class)->saveHours($request);

        return back()->with('success', 'Horaires enregistrés. Vérifiez les commandes existantes si vous avez réduit les horaires.');
    }

    public function saveException(Request $request): RedirectResponse
    {
        app(AdminOperations::class)->saveException($request);

        return back()->with('success', 'Exception enregistrée. Les commandes sont conservées ; consultez les créneaux de cette date.');
    }

    public function deleteException(int $exception): RedirectResponse
    {
        app(AdminOperations::class)->deleteException($exception);

        return back()->with('success', 'Les horaires habituels s’appliquent à nouveau.');
    }

    public function card(): View
    {
        return view('restaurant.admin.card', ['categories' => Category::query()->orderBy('position')->orderBy('id')->get(), 'products' => Product::query()->with('variants')->whereNull('parent_id')->orderBy('position')->orderBy('name')->get(), 'menus' => Menu::query()->orderBy('name')->get(), 'offers' => Offer::query()->orderBy('name')->get(), 'promotions' => Promotion::query()->orderByDesc('active')->orderBy('name')->get()]);
    }

    public function catalog(): RedirectResponse
    {
        return redirect()->route('admin.card');
    }

    public function editItem(string $kind, CatalogService $catalog, ?int $item = null): View|RedirectResponse
    {
        if ($kind === 'menu') {
            return redirect()->route('admin.menu-rules');
        }
        $entry = $item ? $catalog->model($kind)::query()->findOrFail($item) : new ($catalog->model($kind));
        abort_if($entry instanceof Product && $entry->parent_id !== null, 404);
        $operations = app(AdminOperations::class);

        return view('restaurant.admin.item', ['kind' => $kind, 'item' => $entry, 'categories' => Category::query()->orderBy('position')->get(), 'products' => $operations->compositionProducts($kind)->get(), 'composition' => $operations->composition($kind, $item)]);
    }

    public function saveItem(Request $request, string $kind, ?int $item = null): RedirectResponse
    {
        if ($kind === 'menu') {
            return redirect()->route('admin.menu-rules');
        }
        app(AdminOperations::class)->saveItem($request, $kind, $item);

        return redirect()->route('admin.card')->with('success', 'Article enregistré.');
    }

    public function archiveItem(string $kind, int $item): RedirectResponse
    {
        app(AdminOperations::class)->archiveItem($kind, $item);

        return redirect()->route('admin.card')->with('success', 'Article archivé. Les anciennes commandes sont conservées.');
    }

    public function categories(): RedirectResponse
    {
        return redirect()->to(route('admin.card').'#categories');
    }

    public function saveCategory(Request $request): RedirectResponse
    {
        app(AdminOperations::class)->saveCategory($request, withTabs: true);

        return back()->with('success', 'Catégorie enregistrée.');
    }

    /** Moves a menu tab ("offers", "menus" or a category id) one position up or down. */
    public function moveTab(Request $request, string $tab): RedirectResponse
    {
        $direction = $request->validate(['direction' => 'required|in:up,down'])['direction'];
        app(AdminOperations::class)->moveTab($tab, $direction === 'up' ? -1 : 1);

        return redirect()->to(route('admin.card').'#categories')->with('success', 'Ordre des onglets de la carte mis à jour.');
    }

    /** Places the "Offres" or "Menus" tab at the chosen position. */
    public function placeTab(Request $request, string $tab): RedirectResponse
    {
        $position = $request->validate(['position' => 'required|integer|min:0|max:999'])['position'];
        app(AdminOperations::class)->placeTab($tab, (int) $position);

        return redirect()->to(route('admin.card').'#categories')->with('success', 'Ordre des onglets de la carte mis à jour.');
    }

    public function deleteCategory(Category $category): RedirectResponse
    {
        app(AdminOperations::class)->deleteCategory($category->id);

        return redirect()->to(route('admin.card').'#categories')->with('success', 'Catégorie supprimée. Ses produits sont conservés dans « Sans catégorie » et désactivés. Reclassez-les avant de les remettre en vente.');
    }
}
