<?php

namespace App\Http\Controllers;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Services\CatalogService;
use App\Services\DynamicMenuService;
use App\Services\FeaturedProductService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PhoneVerificationService;
use App\Services\PromotionService;
use App\Services\ReorderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StoreController extends Controller
{
    public function dashboard(Request $request): View|RedirectResponse
    {
        if ($request->user()?->role === 'admin') {
            return redirect()->route('admin.dashboard');
        }
        if ($request->session()->get('cart', []) !== []) {
            return redirect()->route('checkout');
        }

        return $this->orders($request);
    }

    public function catalog(Request $request, CatalogService $catalog): View|RedirectResponse
    {
        $type = $request->routeIs('offers') ? 'offer' : $request->string('type')->toString();
        $type = in_array($type, ['product', 'menu', 'offer'], true) ? $type : 'product';
        if ($type === 'menu') {
            return app(DynamicMenuController::class)->index($request);
        }
        // Neither the products reserved for offers nor those reserved for menus are sold on their own.
        $query = $type === 'product' ? Product::query()->where('available', true)->whereNull('parent_id')->soldAlone()->with('variants')
            : $catalog->model($type)::query()->where('available', true);
        if ($type === 'product' && $request->filled('category')) {
            // A dish is listed under the category chosen for display, otherwise under its own type's category.
            $category = $request->integer('category');
            $query->where(fn ($q) => $q->where('display_category_id', $category)->orWhere(fn ($q) => $q->whereNull('display_category_id')->where('category_id', $category)));
        }
        if ($type === 'offer') {
            $query->where('starts_at', '<=', now())->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
        }

        $items = ($type === 'product' ? $query->orderBy('position') : $query)->orderBy('name')->get();
        if ($request->routeIs('home') && $type === 'product') {
            // Current offers come first, limited-time ones ahead, then the most ordered dishes.
            $items = $this->currentOffers($catalog)->concat(app(FeaturedProductService::class)->select($items));
        }
        $categories = Category::query()->orderBy('position')->get();
        if ($request->routeIs('menu') && $type === 'product' && ! $request->filled('category')) {
            // "Tout voir" follows the category chips: offers, then each category in its order, drinks always last.
            $order = $categories->values()->mapWithKeys(fn (Category $category, int $index) => [$category->id => $category->getAttribute('code') === 'drink' ? PHP_INT_MAX : $index]);
            $rank = fn (CatalogItem $item) => $order[$item instanceof Product ? (int) $item->displayCategoryId() : 0] ?? PHP_INT_MAX - 1;
            $items = $this->currentOffers($catalog)->concat($items->sortBy([
                fn (CatalogItem $a, CatalogItem $b) => $rank($a) <=> $rank($b),
                // Inside a category: the order dragged in the back office, then the name.
                fn (CatalogItem $a, CatalogItem $b) => ($a instanceof Product ? (int) $a->getAttribute('position') : 0) <=> ($b instanceof Product ? (int) $b->getAttribute('position') : 0),
                fn (CatalogItem $a, CatalogItem $b) => $a->name <=> $b->name,
            ])->values());
        }

        return view('restaurant.catalog', ['items' => $items, 'categories' => $categories, 'type' => $type, 'catalog' => $catalog, 'home' => $request->routeIs('home'), 'slides' => $request->routeIs('home') ? $this->heroSlides($catalog) : [], 'currentOrders' => $request->routeIs('home') ? $this->currentOrders($request) : collect(),
            'opening' => $request->routeIs('home') ? app(SlotService::class)->openingStatus($settings = RestaurantSetting::query()->findOrFail(1)) : null,
            'contactSettings' => $settings ?? null, 'lastOrder' => $request->routeIs('home') ? $this->lastOrder($request) : null]);
    }

    /**
     * The customer's orders still on their way (awaiting payment, received, accepted or ready), next pickup first.
     * Shown at the top of the home page until the order is completed or cancelled.
     *
     * @return Collection<int, Order>
     */
    private function currentOrders(Request $request): Collection
    {
        // Guests have no online tracking: no banner either.
        if (! $request->user()) {
            return collect();
        }
        $today = CarbonImmutable::now(RestaurantSetting::query()->findOrFail(1)->timezone)->format('Y-m-d');

        return Order::query()->with('slot')->where('user_id', $request->user()->id)->where('source', 'online')
            ->whereIn('status', [...Order::ACTIVE, 'awaiting_payment'])
            ->whereHas('slot', fn ($q) => $q->whereDate('date', '>=', $today))->get()
            ->sortBy(fn (Order $order) => $order->slot->date->format('Y-m-d').' '.$order->slot->starts_at)->values();
    }

    /** The signed-in customer's last collected order, offered again on the home page (« Reprendre ma commande »). */
    private function lastOrder(Request $request): ?Order
    {
        if (! $request->user() || $request->user()->role === 'admin') {
            return null;
        }

        return Order::query()->with('items')->where('user_id', $request->user()->id)->where('source', 'online')
            ->where('status', 'completed')->latest('id')->first();
    }

    /**
     * Offers available right now: limited-time ones first, ending soonest, then the permanent ones by name.
     *
     * @return Collection<int, Offer>
     */
    private function currentOffers(CatalogService $catalog): Collection
    {
        return Offer::query()->where('available', true)->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderByRaw('ends_at is null')->orderBy('ends_at')->orderBy('name')->get()
            ->filter(fn (Offer $offer) => $catalog->available($offer))->values();
    }

    /**
     * Current offers and chef dishes shown in the home carousel.
     *
     * @return list<array{label: string, days: string|null, name: string, price: string, image: string|null, url: string}>
     */
    private function heroSlides(CatalogService $catalog): array
    {
        $price = fn (int $cents, bool $from = false) => ($from ? 'À partir de ' : '').number_format($cents / 100, 2, ',', ' ').' €';
        $image = fn (?string $path) => $path ? Storage::disk('public')->url($path) : null;
        $slides = [];
        foreach ($this->currentOffers($catalog)->take(3) as $offer) {
            $slides[] = ['label' => 'Offre du moment', 'days' => $offer->weekdayLabel(), 'name' => $offer->name, 'price' => $price($offer->price), 'image' => $image($offer->image), 'url' => route('offers').'#carte'];
        }
        $chef = Category::query()->where('code', 'chef_main')->where('menu_only', false)->orderBy('id')->value('id');
        $dishes = $chef ? Product::query()->where('available', true)->whereNull('parent_id')->soldAlone()
            ->where('category_id', $chef)->with('variants')->orderBy('name')->get() : collect();
        foreach ($dishes as $dish) {
            $available = $dish->has_variants ? $dish->variants->contains(fn (Product $variant) => $catalog->available($variant)) : $catalog->available($dish);
            if (! $available || count($slides) >= 6) {
                continue;
            }
            $photo = $dish->image ?: ($dish->has_variants ? $dish->variants->first(fn (Product $v) => $v->available && $v->image)?->image : null);
            $slides[] = ['label' => 'Plat du chef', 'days' => $dish->weekdayLabel(), 'name' => $dish->name, 'price' => $price($dish->price, $dish->has_variants), 'image' => $image($photo), 'url' => route('menu', ['category' => $dish->displayCategoryId()]).'#carte'];
        }

        return $slides;
    }

    public function cart(Request $request, CatalogService $catalog, SlotService $slots): View|RedirectResponse
    {
        $settings = RestaurantSetting::query()->findOrFail(1);
        /** @var array<string, int> $cart */
        $cart = $request->session()->get('cart', []);
        $weekdays = $catalog->cartWeekdays($cart);
        $bookingDates = $this->bookingDates($slots, $settings, $weekdays);
        $date = $this->date($request, $settings, $bookingDates);
        if ($date !== null && ! in_array($date, array_column($bookingDates, 'date'), true)) {
            return redirect()->route('cart')->withErrors(['date' => $weekdays === null ? 'Cette journée n’est pas ouverte à la réservation.' : 'Votre panier ne peut pas être retiré ce jour-là.']);
        }
        $lines = [];
        $total = 0;
        foreach ($cart as $key => $quantity) {
            if (str_starts_with($key, 'composed:')) {
                try {
                    $quoted = app(DynamicMenuService::class)->quote($key, $quantity);
                    $lines[] = ['key' => $key, 'item' => null, 'name' => $quoted['name'], 'price' => $quoted['unit_price'], 'composition' => $quoted['composition'], 'quantity' => $quantity, 'available' => true];
                    $total += $quoted['unit_price'] * $quantity;
                } catch (ValidationException) {
                    $lines[] = ['key' => $key, 'item' => null, 'name' => 'Composition à modifier', 'price' => 0, 'composition' => [], 'quantity' => $quantity, 'available' => false];
                }

                continue;
            }
            [$type, $id] = explode(':', $key);
            $item = $catalog->model($type)::withTrashed()->find($id);
            $lines[] = ['key' => $key, 'item' => $item, 'name' => $item instanceof Product ? $item->displayName() : ($item ? $item->name : 'Article retiré'), 'price' => $item ? $item->price : 0, 'composition' => [], 'quantity' => $quantity, 'available' => $type !== 'menu' && $item && $catalog->available($item)];
            $total += ($item->price ?? 0) * $quantity;
        }
        // Promotional offers for the chosen pickup day, as the order will be priced.
        $promotion = app(PromotionService::class)->apply(array_map(fn ($line) => ['item_type' => $line['item'] instanceof Product ? 'product' : 'other', 'item_id' => $line['item']?->id, 'quantity' => $line['quantity'], 'unit_price' => $line['price']], $lines),
            $date ? CarbonImmutable::parse($date.' 12:00', $settings->timezone) : null);
        foreach ($promotion['lines'] as $index => $promoted) {
            $lines[$index]['original_price'] = $promoted['unit_price'] !== $lines[$index]['price'] ? $lines[$index]['price'] : null;
            $lines[$index]['promotion'] = $promoted['pricing_snapshot']['promotion'] ?? null;
            $lines[$index]['price'] = $promoted['unit_price'];
        }
        $discounts = $promotion['discounts'];
        $hints = $promotion['hints'];
        $total = $promotion['total'];
        $request->session()->put('cart_displayed_total', $total);
        if (! $request->session()->has('checkout_key')) {
            $request->session()->put('checkout_key', (string) Str::uuid());
        }

        $user = $request->user();
        $paymentMethods = app(PaymentService::class)->allowedPaymentMethods($user, $user?->phone, $user ? null : app(PaymentService::class)->guestPhoneVerifiedAt($request->session(), null));

        return view('restaurant.cart', ['suggestions' => $request->routeIs('admin.*') || $lines === [] ? collect() : $this->suggestions($cart, $catalog, $date ? CarbonImmutable::parse($date.' 12:00', $settings->timezone) : null), 'lines' => $lines, 'discounts' => $discounts, 'hints' => $hints, 'total' => $total, 'date' => $date, 'slots' => $date ? $slots->forDate($date, $total) : [], 'settings' => $settings, 'bookingDates' => $bookingDates, 'weekdays' => $weekdays, 'paymentMethods' => $paymentMethods]);
    }

    /**
     * Desserts and drinks offered at the bottom of the cart, as the big ordering sites do: available, sold alone,
     * without variants to choose, and not already in the cart.
     *
     * @param  array<string, int>  $cart
     * @return Collection<int, Product>
     */
    private function suggestions(array $cart, CatalogService $catalog, ?CarbonImmutable $pickup): Collection
    {
        $categories = Category::query()->whereIn('code', ['dessert', 'drink'])->where('menu_only', false)->pluck('id');
        if ($categories->isEmpty()) {
            return collect();
        }

        return Product::query()->where('available', true)->whereNull('parent_id')->where('has_variants', false)->soldAlone()
            ->where(fn ($q) => $q->whereIn('display_category_id', $categories)->orWhere(fn ($q) => $q->whereNull('display_category_id')->whereIn('category_id', $categories)))
            ->orderBy('position')->orderBy('name')->get()
            ->reject(fn (Product $product) => isset($cart['product:'.$product->id]) || $product->requiresSide() || ! $catalog->productAvailable($product, pickup: $pickup))
            ->take(6)->values();
    }

    public function updateCart(Request $request, CatalogService $catalog): RedirectResponse|JsonResponse
    {
        if ($request->filled('key')) {
            $data = $request->validate(['key' => 'required|string|max:3000', 'quantity' => 'required|integer|min:0|max:50']);
            $cart = $request->session()->get('cart', []);
            abort_unless(array_key_exists($data['key'], $cart), 422);
            if ((int) $data['quantity'] === 0) {
                unset($cart[$data['key']]);
            } else {
                $catalog->quote([$data['key'] => (int) $data['quantity']]);
                $cart[$data['key']] = (int) $data['quantity'];
            }
            $request->session()->put('cart', $cart);
            $request->session()->put('checkout_key', (string) Str::uuid());

            return back()->with('success', 'Panier mis à jour.');
        }
        $data = $request->validate(['type' => 'required|in:product,menu,offer', 'id' => 'required|integer|min:1', 'quantity' => 'required|integer|min:0|max:50', 'mode' => 'sometimes|in:add,set']);
        $item = $catalog->model($data['type'])::withTrashed()->whereKey($data['id'])->firstOrFail();
        if ($data['type'] === 'menu' && (int) $data['quantity'] > 0) {
            return $request->wantsJson() ? response()->json(['redirect' => route('menus.index')]) : redirect()->route('menus.index');
        }
        if ((int) $data['quantity'] > 0 && ! $catalog->available($item)) {
            return $request->wantsJson() ? response()->json(['message' => 'Cet article n’est plus disponible.'], 422) : back()->withErrors(['cart' => 'Cet article n’est plus disponible.']);
        }
        /** @var array<string, int> $cart */
        $cart = $request->session()->get('cart', []);
        $key = $data['type'].':'.$data['id'];
        if ($item instanceof Product && $item->requiresSide() && $request->filled('side_id') && (int) $data['quantity'] > 0) {
            $request->validate(['side_id' => 'required|integer|min:1']);
            $key = app(DynamicMenuService::class)->key(['main' => $item->id, 'side' => $request->integer('side_id')]);
            app(DynamicMenuService::class)->quote($key, (int) $data['quantity']);
        }
        $quantity = ($data['mode'] ?? 'set') === 'add' ? ($cart[$key] ?? 0) + (int) $data['quantity'] : (int) $data['quantity'];
        if ($quantity === 0) {
            unset($cart[$key]);
        } else {
            $cart[$key] = min(50, $quantity);
        }
        abort_if(count($cart) > 50, 422, 'Le panier contient trop de références.');
        $request->session()->put('cart', $cart);
        $request->session()->put('checkout_key', (string) Str::uuid());
        if ($request->wantsJson()) {
            // Added from the menu card: the page stays, a side panel shows the cart.
            $summary = $catalog->summary($cart);

            return response()->json(['count' => array_sum($cart), 'total' => $summary['total'], 'added' => $item instanceof Product ? $item->displayName() : $item->name,
                'html' => view('restaurant.cart-drawer', ['summary' => $summary, 'added' => $key])->render()]);
        }

        return back()->with('success', 'Panier mis à jour.');
    }

    public function slots(Request $request, SlotService $slots): JsonResponse
    {
        $settings = RestaurantSetting::query()->findOrFail(1);
        $bookingDates = $this->bookingDates($slots, $settings, app(CatalogService::class)->cartWeekdays($request->session()->get('cart', [])));
        $date = $this->date($request, $settings, $bookingDates);

        return response()->json(['slots' => $date && in_array($date, array_column($bookingDates, 'date'), true) ? $slots->forDate($date, $this->cartAmount($request)) : [], 'dates' => $bookingDates])->header('Cache-Control', 'no-store');
    }

    public function place(Request $request, OrderService $orders): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'slot_id' => 'required|integer|exists:time_slots,id', 'phone' => 'required|string|max:30', 'idempotency_key' => 'required|uuid',
            'customer_message' => 'nullable|string|max:1000', 'payment_method' => 'sometimes|string|in:onsite,online',
            // Without an account, the customer says who will collect the order.
            ...($user ? [] : ['first_name' => 'required|string|max:120', 'last_name' => 'required|string|max:120']),
        ], ['first_name.required' => 'Indiquez votre prénom.', 'last_name.required' => 'Indiquez votre nom.', 'phone.required' => 'Indiquez votre numéro de téléphone.'], ['first_name' => 'prénom', 'last_name' => 'nom', 'phone' => 'téléphone']);
        /** @var array<string, int> $cart */
        $cart = $request->session()->get('cart', []);
        if (collect(array_keys($cart))->contains(fn ($key) => str_starts_with($key, 'menu:'))) {
            return back()->withErrors(['cart' => 'Les anciennes formules doivent être retirées du panier et recomposées avec le constructeur de menu.']);
        }
        if (! $user) {
            // A guest order already placed with this key is only handed back to the session that placed it (double
            // submission): another browser presenting the same key must not get someone else's order.
            $existing = Order::query()->whereNull('user_id')->where('idempotency_key', $data['idempotency_key'])->value('id');
            if ($existing !== null && ! in_array((int) $existing, array_map('intval', (array) $request->session()->get('guest_orders', [])), true)) {
                return redirect()->route('cart')->withErrors(['cart' => 'Ce formulaire de commande n’est plus valable. Vérifiez votre panier puis confirmez à nouveau.']);
            }
        }
        $payments = app(PaymentService::class);
        $guestVerifiedAt = $user ? null : $payments->guestPhoneVerifiedAt($request->session(), $data['phone']);
        // Without an explicit choice: on site when allowed, otherwise online (the cart always sends the choice).
        $allowed = $payments->allowedPaymentMethods($user, $data['phone'], $guestVerifiedAt);
        $method = $data['payment_method'] ?? (! $allowed['onsite']['allowed'] && $allowed['online']['allowed'] ? 'online' : 'onsite');
        $arguments = [(int) $data['slot_id'], $data['phone'], $data['idempotency_key'], $cart, $request->session()->get('cart_displayed_total'), $data['customer_message'] ?? null, $method];
        $order = $user ? $orders->place($user, ...$arguments) : $orders->placeAsGuest($data['first_name'], $data['last_name'], ...[...$arguments, $guestVerifiedAt]);
        $request->session()->forget(['cart', 'checkout_key']);
        if ($order->isGuest()) {
            // Only this browser session may open the confirmation page.
            $ids = array_map('intval', (array) $request->session()->get('guest_orders', []));
            $request->session()->put('guest_orders', array_slice(array_values(array_unique([...$ids, $order->id])), -10));
        }

        if ($order->status === 'awaiting_payment') {
            try {
                return redirect()->away($payments->checkoutUrl($order));
            } catch (ValidationException $exception) {
                return redirect()->to($this->customerPage($order))->withErrors($exception->errors());
            }
        }

        return redirect()->to($this->customerPage($order))->with('success', $order->payment_method === 'online' ? 'Paiement reçu, merci ! Votre commande est transmise au restaurant.' : 'Votre commande est enregistrée. Paiement sur place lors du retrait.');
    }

    /** A guest order is only shown to the browser session that placed it. */
    private function authorizeGuest(Request $request, Order $order): void
    {
        abort_unless($order->isGuest() && in_array($order->id, array_map('intval', (array) $request->session()->get('guest_orders', [])), true), 404);
    }

    private function customerPage(Order $order): string
    {
        return $order->isGuest() ? route('orders.confirmation', $order) : route('orders.show', $order);
    }

    public function orders(Request $request): View
    {
        return view('restaurant.orders', ['orders' => Order::query()->with('slot')->where('user_id', $request->user()?->id)->latest()->paginate(15)]);
    }

    public function show(Request $request, Order $order): View
    {
        // 404 rather than 403: another customer's order must not even be seen to exist.
        abort_unless(($order->user_id !== null && $order->user_id === $request->user()?->id) || $request->user()?->role === 'admin', 404);

        return $this->orderPage($request, $order);
    }

    /** "Recommander": the past order's articles join the cart at today's prices; those no longer sold are listed. */
    public function reorder(Request $request, Order $order, ReorderService $reorder): RedirectResponse
    {
        abort_unless($order->user_id !== null && $order->user_id === $request->user()?->id, 404);
        ['cart' => $lines, 'missing' => $missing] = $reorder->cartFrom($order->load('items'));
        if ($lines === []) {
            return back()->withErrors(['cart' => 'Les articles de cette commande ne sont plus disponibles. Composez un nouveau panier depuis la carte.']);
        }
        /** @var array<string, int> $cart */
        $cart = $request->session()->get('cart', []);
        foreach ($lines as $key => $quantity) {
            $cart[$key] = min(50, ($cart[$key] ?? 0) + $quantity);
        }
        abort_if(count($cart) > 50, 422, 'Le panier contient trop de références.');
        $request->session()->put('cart', $cart);
        $request->session()->put('checkout_key', (string) Str::uuid());
        $message = 'Les articles de la commande '.$order->label().' sont dans votre panier, aux prix du jour.';
        if ($missing !== []) {
            $message .= ' Plus disponible'.(count($missing) > 1 ? 's' : '').' : '.implode(', ', array_unique($missing)).'.';
        }

        return redirect()->route('cart')->with('success', $message);
    }

    /** What a guest sees right after ordering: a summary, without tracking. */
    public function confirmation(Request $request, Order $order): View
    {
        $this->authorizeGuest($request, $order);

        return $this->orderPage($request, $order);
    }

    private function orderPage(Request $request, Order $order): View
    {
        $editing = $request->routeIs('admin.*') && $order->isActive() ? $this->editingData($request, $order) : [];

        return view('restaurant.order', ['order' => $order->load(['slot', 'items']), 'histories' => DB::table('order_status_histories')->where('order_id', $order->id)->orderBy('id')->get(), ...$editing]);
    }

    /** Current status for the customer's order page, which refreshes itself when the restaurant moves the order along. */
    /** Polled every 3 seconds by the customer's order pages (home banner, order list, order page). */
    public function liveOrders(Request $request): JsonResponse
    {
        return response()->json(['signature' => Order::liveSignature((int) $request->user()?->id)])->header('Cache-Control', 'no-store');
    }

    public function tracking(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id !== null && $order->user_id === $request->user()?->id, 404);

        return response()->json(['status' => $order->status, 'signature' => md5($order->status.'|'.$order->time_slot_id.'|'.$order->total.'|'.$order->paid_at)])->header('Cache-Control', 'no-store');
    }

    /**
     * What the restaurant can add to an order, and the slots it can move it to.
     *
     * @return array<string, mixed>
     */
    private function editingData(Request $request, Order $order): array
    {
        $catalog = app(CatalogService::class);
        $choices = [];
        foreach (Product::query()->where('available', true)->soldAlone()->where('has_variants', false)->with('parent')->orderBy('name')->orderBy('variant_label')->get() as $product) {
            if ($catalog->productAvailable($product)) {
                $choices[] = ['key' => 'product:'.$product->id, 'label' => $product->displayName().' · '.number_format($product->price / 100, 2, ',', ' ').' €'];
            }
        }
        foreach ($this->currentOffers($catalog) as $offer) {
            $choices[] = ['key' => 'offer:'.$offer->id, 'label' => 'Offre : '.$offer->name.' · '.number_format($offer->price / 100, 2, ',', ' ').' €'];
        }
        $settings = RestaurantSetting::query()->findOrFail(1);
        $slots = app(SlotService::class);
        $dates = $slots->bookingDates($settings);
        $current = $order->slot->date->format('Y-m-d');
        if (! in_array($current, array_column($dates, 'date'), true)) {
            array_unshift($dates, ['date' => $current, 'label' => $order->slot->date->translatedFormat('l j F')]);
        }
        $date = in_array($request->query('jour'), array_column($dates, 'date'), true) ? (string) $request->query('jour') : $current;
        $now = CarbonImmutable::now($settings->timezone);

        return [
            'addChoices' => $choices,
            'rescheduleDates' => $dates,
            'rescheduleDate' => $date,
            // Every slot still to come; the restaurant may go beyond the online capacity, the remaining amount is shown.
            'rescheduleSlots' => array_values(array_filter($slots->forDate($date), fn (array $slot) => ! $slot['manually_closed'] && CarbonImmutable::parse($date.' '.$slot['start'], $settings->timezone)->gt($now))),
        ];
    }

    public function account(Request $request): View
    {
        $user = $request->user();
        abort_unless($user !== null, 401);
        // Only the customer's own website orders: those an admin keys in for a phone customer are not theirs.
        $orders = Order::query()->where('user_id', $user->id)->where('source', 'online');
        $counted = (clone $orders)->whereNotIn('status', ['cancelled', 'awaiting_payment']);
        $favorite = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.user_id', $user->id)->where('orders.source', 'online')->whereNotIn('orders.status', ['cancelled', 'awaiting_payment'])
            ->where('order_items.item_type', '!=', 'promotion')
            ->selectRaw('order_items.name as name, SUM(order_items.quantity) as units')->groupBy('order_items.name')
            ->orderByDesc('units')->orderBy('order_items.name')->toBase()->first();

        return view('restaurant.account', [
            'user' => $user,
            'stats' => ['orders' => (clone $counted)->count(), 'spent' => (int) (clone $counted)->sum('total'), 'favorite' => $favorite?->name],
            'recentOrders' => (clone $orders)->with('slot')->latest('id')->take(3)->get(),
            'activeOrder' => (clone $orders)->with('slot')->whereIn('status', [...Order::ACTIVE, 'awaiting_payment'])->latest('id')->first(),
            'passkeys' => DB::table('passkeys')->where('user_id', $user->id)->count(),
        ]);
    }

    public function saveAccount(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'first_name' => 'nullable|string|max:255', 'phone' => ['nullable', 'string', 'regex:/^\+?[0-9][0-9 .()\-]{7,24}$/']]);
        $user = $request->user();
        abort_unless($user !== null, 401);
        $phone = empty($data['phone']) ? null : app(PhoneVerificationService::class)->normalize($data['phone']);
        unset($data['phone']);
        $user->forceFill($data)->save();
        if (! config('services.phone_verification.enabled')) {
            $user->forceFill(['phone' => $phone, 'pending_phone' => null, 'phone_verified_at' => $phone === $user->phone ? $user->phone_verified_at : null])->save();

            return back()->with('success', 'Vos informations ont été enregistrées.');
        }
        if ($phone !== $user->phone) {
            $user->forceFill(['pending_phone' => $phone])->save();

            return redirect()->route('phone.show')->with('success', 'Vos informations sont enregistrées. Vérifiez votre nouveau numéro pour l’utiliser.');
        }

        return back()->with('success', 'Vos informations ont été enregistrées.');
    }

    private function cartAmount(Request $request): int
    {
        /** @var array<string, int> $cart */
        $cart = $request->session()->get('cart', []);
        if ($cart === []) {
            return 0;
        }
        try {
            return app(CatalogService::class)->quote($cart)['total'];
        } catch (ValidationException) {
            return PHP_INT_MAX;
        }
    }

    /** @param  array<int, array{date: string}>  $bookingDates */
    private function date(Request $request, RestaurantSetting $settings, array $bookingDates): ?string
    {
        $today = CarbonImmutable::now($settings->timezone)->startOfDay();
        $request->validate(['date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:'.$today->format('Y-m-d'), 'before_or_equal:'.$today->addDays(SlotService::HORIZON)->format('Y-m-d')]]);
        if ($request->filled('date')) {
            return $request->string('date')->toString();
        }

        return $bookingDates[0]['date'] ?? null;
    }

    /**
     * Opening days offered for pickup, keeping only the weekdays every item of the cart allows.
     *
     * @param  list<int>|null  $weekdays
     * @return array<int, array{date: string, label: string}>
     */
    private function bookingDates(SlotService $slots, RestaurantSetting $settings, ?array $weekdays): array
    {
        $dates = $slots->bookingDates($settings);

        return $weekdays === null ? $dates : array_values(array_filter($dates, fn (array $day) => in_array(CarbonImmutable::parse($day['date'])->isoWeekday(), $weekdays, true)));
    }
}
