<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Offer;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Services\CatalogService;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffOrderController extends Controller
{
    public function create(Request $request, CatalogService $catalog, SlotService $slots): View|RedirectResponse
    {
        return app(StoreController::class)->cart($request, $catalog, $slots);
    }

    public function store(Request $request, OrderService $orders): RedirectResponse
    {
        $data = $request->validate([
            'customer_name' => 'required|string|max:255',
            'source' => 'required|in:phone,counter',
            'phone' => 'required|string|max:30',
            'slot_id' => 'required|integer|exists:time_slots,id',
            'idempotency_key' => 'required|uuid',
            'expected_total' => 'required|integer|min:0',
            'customer_message' => 'nullable|string|max:1000',
        ]);
        $actor = $request->user();
        abort_unless($actor !== null && $actor->role === 'admin', 403);
        /** @var array<string, int> $cart */
        $cart = $request->session()->get('cart', []);
        $order = $orders->placeForStaff($actor, (int) $data['slot_id'], $data['phone'], $data['idempotency_key'], $cart,
            $data['customer_name'], $data['source'], (int) $data['expected_total'], $data['customer_message'] ?? null);
        $request->session()->forget(['cart', 'checkout_key', 'cart_displayed_total']);

        return redirect()->route('admin.orders.show', $order)->with('success', 'Commande enregistrée. Vous pouvez maintenant enregistrer son encaissement.');
    }

    /**
     * Quick telephone order, on a single page: the dishes and offers with their quantities, the customer's name and the
     * pickup slot. No phone, no account, always paid on site. Formulas to compose go through the full order taking.
     */
    public function quick(Request $request, CatalogService $catalog, SlotService $slots): View
    {
        $settings = RestaurantSetting::query()->findOrFail(1);
        $bookingDates = $slots->bookingDates($settings);
        $dates = array_column($bookingDates, 'date');
        $date = $request->string('date')->toString();
        $date = in_array($date, $dates, true) ? $date : ($dates[0] ?? null);
        $pickup = $date ? CarbonImmutable::parse($date.' 12:00', $settings->timezone) : null;

        $products = Product::query()->where('available', true)->where('has_variants', false)->soldAlone()->with('parent')
            ->orderBy('position')->orderBy('name')->get()
            ->filter(fn (Product $product) => $catalog->productAvailable($product, false, $pickup));
        $categories = Category::query()->orderBy('position')->get();
        $sections = [];
        $offers = Offer::query()->where('available', true)->orderBy('name')->get()->filter(fn (Offer $offer) => $catalog->available($offer, $pickup));
        if ($offers->isNotEmpty()) {
            $sections[] = ['name' => 'Offres', 'items' => $offers->map(fn (Offer $offer) => ['key' => 'offer:'.$offer->id, 'name' => $offer->name, 'price' => $offer->price])->values()->all()];
        }
        $byCategory = $products->groupBy(fn (Product $product) => (int) $product->displayCategoryId());
        foreach ($categories->pluck('name', 'id')->put(0, 'Autres') as $id => $name) {
            if ($byCategory->has($id)) {
                $sections[] = ['name' => $name, 'items' => $byCategory->get($id)->map(fn (Product $product) => ['key' => 'product:'.$product->id, 'name' => $product->displayName(), 'price' => $product->price])->values()->all()];
            }
        }

        /** @var array<string, mixed> $quantities */
        $quantities = (array) $request->old('items', (array) $request->query('items', []));

        return view('restaurant.admin.phone-order', ['settings' => $settings, 'bookingDates' => $bookingDates, 'date' => $date,
            'slots' => $date ? collect($slots->forDate($date))->where('selectable', true)->values()->all() : [],
            'sections' => $sections, 'quantities' => $quantities, 'idempotencyKey' => $this->text($request->old('idempotency_key')) ?: (string) Str::uuid(),
            'customerName' => $this->text($request->old('customer_name', $request->query('customer_name'))),
            'customerMessage' => $this->text($request->old('customer_message', $request->query('customer_message')))]);
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    public function storeQuick(Request $request, OrderService $orders): RedirectResponse
    {
        $data = $request->validate([
            'customer_name' => 'required|string|max:255',
            'slot_id' => 'required|integer|exists:time_slots,id',
            'idempotency_key' => 'required|uuid',
            'items' => 'nullable|array|max:200',
            'items.*' => 'nullable|integer|min:0|max:50',
            'customer_message' => 'nullable|string|max:1000',
        ], ['slot_id.required' => 'Choisissez le créneau de retrait.', 'customer_name.required' => 'Indiquez le nom du client.']);
        $actor = $request->user();
        abort_unless($actor !== null && $actor->role === 'admin', 403);
        $cart = [];
        foreach ((array) ($data['items'] ?? []) as $key => $quantity) {
            if ((int) $quantity > 0 && preg_match('/^(product|offer):\d+$/D', (string) $key)) {
                $cart[(string) $key] = (int) $quantity;
            }
        }
        if ($cart === []) {
            throw ValidationException::withMessages(['items' => 'Ajoutez au moins un article à la commande.']);
        }
        $order = $orders->placeForStaff($actor, (int) $data['slot_id'], null, $data['idempotency_key'], $cart,
            $data['customer_name'], 'phone', null, $data['customer_message'] ?? null);

        return redirect()->route('admin.orders.show', $order)->with('success', 'Commande téléphone enregistrée. Paiement sur place au retrait.');
    }
}
