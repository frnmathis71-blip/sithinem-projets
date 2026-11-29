<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\MenuRule;
use App\Models\Offer;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Services\CatalogService;
use App\Services\DynamicMenuService;
use App\Services\OrderService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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

        return redirect()->route('admin.orders.show', $order)->with('success', 'Commande enregistrée et acceptée : elle part directement en cuisine. Paiement sur place au retrait.');
    }

    /**
     * Quick telephone order, on a single page: the dishes and offers with their quantities, the customer's name and the
     * pickup slot. No phone, no account, always paid on site. Formulas are composed in a dialog on the same page.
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
                $sections[] = ['name' => $name, 'items' => $this->groupVariants($byCategory->get($id))];
            }
        }

        /** @var array<string, mixed> $quantities */
        $quantities = (array) $request->old('items', (array) $request->query('items', []));
        $formulas = array_values(array_filter((array) $request->old('formulas', (array) $request->query('formulas', [])), 'is_array'));

        return view('restaurant.admin.phone-order', ['settings' => $settings, 'bookingDates' => $bookingDates, 'date' => $date,
            'slots' => $date ? collect($slots->forDate($date))->where('selectable', true)->values()->all() : [],
            'sections' => $sections, 'quantities' => $quantities, 'formulaChoices' => $this->formulaChoices($catalog, $pickup), 'formulas' => $formulas, 'idempotencyKey' => $this->text($request->old('idempotency_key')) ?: (string) Str::uuid(),
            'customerName' => $this->text($request->old('customer_name', $request->query('customer_name'))),
            'customerMessage' => $this->text($request->old('customer_message', $request->query('customer_message')))]);
    }

    /**
     * Formulas on sale for the pickup day, as steps to choose from in the composing dialog. Classic formulas get one
     * step per category (the side following the dish, when the dish takes one); menus made of steps keep theirs.
     * "allows" lists, for a dish, the products it accepts in the steps depending on it.
     *
     * @return list<array<string, mixed>>
     */
    private function formulaChoices(CatalogService $catalog, ?CarbonImmutable $pickup): array
    {
        $menus = app(DynamicMenuService::class);
        $rules = MenuRule::query()->with('menuSteps.category')->where('available', true)->orderBy('position')->orderBy('id')->get();
        $products = null;
        $result = [];
        foreach ($rules as $rule) {
            if ($rule->uses_steps) {
                $choices = $menus->stepChoices($rule, $pickup);
                if (! $choices['available']) {
                    continue;
                }
                $steps = array_map(fn (array $entry) => ['key' => (string) $entry['step']->id, 'rank' => $entry['rank'], 'title' => $entry['step']->title(),
                    'min' => $entry['step']->minimum(), 'max' => $entry['step']->maximum(), 'required' => $entry['step']->required, 'included' => $entry['step']->included,
                    'depends_on' => $entry['step']->depends_on, 'options' => array_map(fn (array $option) => ['id' => $option['id'], 'name' => $option['name'], 'supplement' => $option['supplement'], 'allows' => $option['allows']], $entry['options'])], $choices['steps']);
            } else {
                if (! $menus->validCategories($rule->categories())) {
                    continue;
                }
                $products ??= Product::query()->with('parent')->where('available', true)->where('has_variants', false)->get()
                    ->filter(fn (Product $product) => $catalog->productAvailable($product, false, $pickup));
                $steps = [];
                $dishRank = null;
                foreach ($rule->steps() as $index => $code) {
                    $options = $products->filter(fn (Product $product) => $product->categoryCode() === $code);
                    $steps[] = ['key' => $code, 'rank' => $index + 1, 'title' => Category::LABELS[$code] ?? $code, 'min' => 1, 'max' => 1, 'required' => $code !== 'side', 'included' => false,
                        'depends_on' => $code === 'side' ? $dishRank : null, 'options' => $options->map(fn (Product $product) => ['id' => $product->id, 'name' => $product->displayName(), 'supplement' => 0,
                            'allows' => $code === 'main' ? array_values(array_intersect($menus->sides($product), $products->modelKeys())) : []])->values()->all()];
                    $dishRank = $code === 'main' ? $index + 1 : $dishRank;
                }
                if (collect($steps)->contains(fn (array $step) => $step['required'] && $step['options'] === [])) {
                    continue;
                }
            }
            $result[] = ['id' => $rule->id, 'name' => $rule->label(), 'price' => $rule->price, 'steps' => $steps];
        }

        return $result;
    }

    /**
     * One entry per dish of the card, in the card's order: a dish sold as is, or a dish with its variants side by side
     * ("NOUILLES RAMEN": Poulet, Bœuf, Crevette), each variant with its own price and quantity.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array{name: string, key?: string, price?: int, variants?: array<int, array{key: string, name: string, label: string, price: int}>}>
     */
    private function groupVariants(Collection $products): array
    {
        return $products->groupBy(fn (Product $product) => $product->parent_id ?? 'p'.$product->id)
            ->sortBy([
                fn (Collection $a, Collection $b) => (int) (($a->first()->parent ?? $a->first())->getAttribute('position')) <=> (int) (($b->first()->parent ?? $b->first())->getAttribute('position')),
                fn (Collection $a, Collection $b) => ($a->first()->parent ?? $a->first())->name <=> ($b->first()->parent ?? $b->first())->name,
            ])
            ->map(function (Collection $group) {
                $first = $group->first();
                if ($first->parent_id === null) {
                    return ['name' => $first->name, 'key' => 'product:'.$first->id, 'price' => $first->price];
                }

                return ['name' => $first->parent->name ?? $first->name, 'variants' => $group
                    ->sortBy([fn (Product $a, Product $b) => (int) $a->getAttribute('position') <=> (int) $b->getAttribute('position'), fn (Product $a, Product $b) => $a->id <=> $b->id])
                    ->map(fn (Product $variant) => ['key' => 'product:'.$variant->id, 'name' => $variant->displayName(), 'label' => (string) ($variant->variant_label ?: $variant->name), 'price' => $variant->price])
                    ->values()->all()];
            })->values()->all();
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
            'formulas' => 'nullable|array|max:30',
            'formulas.*.rule_id' => 'required|integer|min:1',
            'formulas.*.choices' => 'nullable|array|max:20',
            'formulas.*.choices.*' => 'array|max:20',
            'formulas.*.choices.*.*' => 'integer|min:1',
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
        // Each composed formula is one line of its own, checked and priced by DynamicMenuService when the order is placed.
        $menus = app(DynamicMenuService::class);
        foreach ($data['formulas'] ?? [] as $formula) {
            $rule = MenuRule::query()->find((int) $formula['rule_id']);
            if (! $rule) {
                throw ValidationException::withMessages(['formulas' => 'Une formule de la commande n’existe plus.']);
            }
            $choices = array_map(fn (array $ids) => array_values(array_map('intval', $ids)), (array) ($formula['choices'] ?? []));
            if ($rule->uses_steps) {
                $steps = [];
                foreach ($choices as $stepId => $ids) {
                    $steps[(int) $stepId] = $ids;
                }
                $key = $menus->stepKey($rule->id, $steps);
            } else {
                $selections = [];
                foreach ($choices as $code => $ids) {
                    if (in_array($code, ['starter', 'main', 'chef_main', 'side', 'dessert', 'drink'], true) && $ids !== []) {
                        $selections[$code] = $ids[0];
                    }
                }
                $key = $menus->key($selections, $rule->id);
            }
            $cart[$key] = 1;
        }
        if ($cart === []) {
            throw ValidationException::withMessages(['items' => 'Ajoutez au moins un article ou une formule à la commande.']);
        }
        $order = $orders->placeForStaff($actor, (int) $data['slot_id'], null, $data['idempotency_key'], $cart,
            $data['customer_name'], 'phone', null, $data['customer_message'] ?? null);

        return redirect()->route('admin.orders.show', $order)->with('success', 'Commande téléphone enregistrée et acceptée : elle part directement en cuisine. Paiement sur place au retrait.');
    }
}
