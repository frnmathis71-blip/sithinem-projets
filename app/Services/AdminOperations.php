<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\MenuCategory;
use App\Models\MenuRule;
use App\Models\MenuType;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\RestaurantSetting;
use App\Models\TimeSlot;
use App\Support\CatalogTabs;
use App\Support\CategoryCodes;
use App\Support\DisplayOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Administration actions shared by the web back office and the Windows application,
 * so both apply the same validation, locks and business rules.
 */
class AdminOperations
{
    /** @return array{query: Builder<Order>, date: string, scope: string} */
    public function boardQuery(Request $request): array
    {
        $request->validate(['date' => 'nullable|date_format:Y-m-d', 'view' => 'nullable|in:active,history,all', 'slot' => 'nullable|integer']);
        $timezone = RestaurantSetting::query()->findOrFail(1)->timezone;
        $date = $request->filled('date') ? $request->string('date')->toString() : CarbonImmutable::now($timezone)->format('Y-m-d');
        $scope = $request->string('view', 'active')->toString() ?: 'active';
        $query = Order::query()->with(['slot', 'items'])->whereHas('slot', fn (Builder $q) => $q->whereDate('date', $date));
        if ($scope === 'active') {
            $query->whereIn('status', Order::ACTIVE);
        } elseif ($scope === 'history') {
            $query->whereIn('status', ['completed', 'cancelled']);
        }
        if ($request->filled('slot')) {
            $query->where('time_slot_id', $request->integer('slot'));
        }
        $query->orderBy(TimeSlot::query()->select('starts_at')->whereColumn('time_slots.id', 'orders.time_slot_id'))->orderBy('id');

        return ['query' => $query, 'date' => $date, 'scope' => $scope];
    }

    /**
     * Orders to announce in "mode commande": picked up today (restaurant time zone) and not accepted yet.
     *
     * @return Collection<int, Order>
     */
    public function incomingOrders(): Collection
    {
        $today = CarbonImmutable::now(RestaurantSetting::query()->findOrFail(1)->timezone)->format('Y-m-d');

        return Order::query()->with(['slot', 'items'])->where('status', 'received')
            ->whereHas('slot', fn (Builder $q) => $q->whereDate('date', $today))
            ->orderBy('id')->limit(50)->get();
    }

    public function changeStatus(Request $request, Order $order): string
    {
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(Order::STATUSES))], 'from_status' => ['nullable', Rule::in(array_keys(Order::STATUSES))]]);
        $actor = $request->user();
        abort_unless($actor !== null, 401);
        app(OrderService::class)->changeStatus($order, $actor, $data['status'], $data['from_status'] ?? null);

        return $data['status'];
    }

    public function saveSlot(Request $request, TimeSlot $slot): void
    {
        $data = $request->validate(['amount_capacity_override' => ['nullable', 'numeric', 'min:0', 'max:200000', 'regex:/^\d+(?:[.]\d{1,2})?$/D'], 'manually_closed' => 'required|boolean']);
        $data['amount_capacity_override'] = isset($data['amount_capacity_override']) ? app(CatalogManagementService::class)->cents((string) $data['amount_capacity_override']) : null;
        app(RestaurantLock::class)->run(fn () => $slot->update($data));
    }

    /**
     * Slots of the day that have not ended yet (restaurant time zone): the ones "Fermer le service" closes or reopens.
     *
     * @return Collection<int, TimeSlot>
     */
    public function remainingSlots(string $date): Collection
    {
        app(SlotService::class)->forDate($date); // creates the day's slots if nobody looked at them yet
        $timezone = RestaurantSetting::query()->findOrFail(1)->timezone;
        $now = CarbonImmutable::now($timezone);

        return TimeSlot::query()->whereDate('date', $date)->orderBy('starts_at')->get()
            ->filter(fn (TimeSlot $slot) => CarbonImmutable::parse($date.' '.$slot->ends_at, $timezone)->gt($now))->values();
    }

    /** "Fermer le service" / "Rouvrir le service": closes (or reopens) every slot of the day not ended yet. Orders are kept. */
    public function setServiceClosed(Request $request): int
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'closed' => 'required|boolean']);
        $ids = $this->remainingSlots($data['date'])->pluck('id');
        if ($ids->isEmpty()) {
            throw ValidationException::withMessages(['date' => 'Le service de cette journée est déjà terminé : aucun créneau à modifier.']);
        }
        app(RestaurantLock::class)->run(fn () => TimeSlot::query()->whereKey($ids)->update(['manually_closed' => (bool) $data['closed'], 'updated_at' => now()]));

        return $ids->count();
    }

    /**
     * Orders of the day still in progress (received, accepted or ready, never collected), first pickup first: shown
     * to the admin when the service is closed, who cancels or completes them by hand. Nothing is done automatically.
     *
     * @return Collection<int, Order>
     */
    public function openOrders(string $date): Collection
    {
        return Order::query()->with('slot')->whereIn('status', Order::ACTIVE)
            ->whereHas('slot', fn (Builder $q) => $q->whereDate('date', $date))
            ->orderBy(TimeSlot::query()->select('starts_at')->whereColumn('time_slots.id', 'orders.time_slot_id'))->orderBy('id')->get();
    }

    public function saveCapacity(Request $request): void
    {
        $data = $request->validate(['default_amount_capacity' => ['required', 'numeric', 'min:0', 'max:200000', 'regex:/^\d+(?:[.]\d{1,2})?$/D'], 'print_lead_minutes' => 'sometimes|required|integer|min:0|max:240', 'lao_ticket_button' => 'sometimes|boolean'],
            ['print_lead_minutes.*' => 'Indiquez un délai d’impression entre 0 et 240 minutes.']);
        $data['default_amount_capacity'] = app(CatalogManagementService::class)->cents((string) $data['default_amount_capacity']);
        app(RestaurantLock::class)->run(fn (RestaurantSetting $settings) => $settings->update($data));
    }

    /** @return array{month: CarbonImmutable, days: array<int, array<string, mixed>>} */
    public function calendar(Request $request): array
    {
        $request->validate(['month' => 'sometimes|required|date_format:Y-m']);
        $month = CarbonImmutable::parse($request->string('month', now('Europe/Paris')->format('Y-m'))->toString().'-01');
        $slots = app(SlotService::class);
        $days = [];
        for ($day = $month->startOfWeek(); $day->lte($month->endOfMonth()->endOfWeek()); $day = $day->addDay()) {
            $days[] = ['date' => $day->format('Y-m-d'), 'number' => $day->day, 'in_month' => $day->month === $month->month, 'hours' => $slots->hours($day->format('Y-m-d'))];
        }

        return ['month' => $month, 'days' => $days];
    }

    /** The whole week at once (days[weekday][is_open|starts_at|ends_at]), or one day (weekday, is_open…) as before. */
    public function saveHours(Request $request): void
    {
        if ($request->has('days')) {
            $data = $request->validate([
                'days' => 'required|array|min:1|max:7', 'days.*' => 'array', 'days.*.is_open' => 'required|boolean',
                'days.*.starts_at' => 'required|date_format:H:i', 'days.*.ends_at' => 'required|date_format:H:i|after:days.*.starts_at',
            ], ['days.*.ends_at.after' => 'La fermeture doit être après l’ouverture.']);
            $days = array_filter($data['days'], fn ($day, $weekday) => is_int($weekday) && $weekday >= 1 && $weekday <= 7, ARRAY_FILTER_USE_BOTH);
            app(RestaurantLock::class)->run(function () use ($days) {
                foreach ($days as $weekday => $day) {
                    DB::table('opening_hours')->where('weekday', $weekday)->update(['is_open' => (bool) $day['is_open'], 'starts_at' => $day['starts_at'], 'ends_at' => $day['ends_at'], 'updated_at' => now()]);
                }
            });

            return;
        }
        $data = $request->validate(['weekday' => 'required|integer|between:1,7', 'is_open' => 'required|boolean', 'starts_at' => 'required|date_format:H:i', 'ends_at' => 'required|date_format:H:i|after:starts_at']);
        app(RestaurantLock::class)->run(fn () => DB::table('opening_hours')->where('weekday', $data['weekday'])->update([...$data, 'updated_at' => now()]));
    }

    public function saveException(Request $request): void
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'is_open' => 'required|boolean', 'starts_at' => 'required|date_format:H:i', 'ends_at' => 'required|date_format:H:i|after:starts_at', 'reason' => 'nullable|string|max:255']);
        app(RestaurantLock::class)->run(fn () => DB::table('opening_exceptions')->updateOrInsert(['date' => $data['date']], [...$data, 'created_at' => now(), 'updated_at' => now()]));
    }

    /**
     * One click on a day of the month: an open day is closed, a closed day is opened (with the usual hours of that weekday).
     * Going back to the usual state removes the exception instead of adding one. Existing orders are kept.
     *
     * @return bool whether the day is now open
     */
    public function toggleDay(string $date): bool
    {
        return app(RestaurantLock::class)->run(function () use ($date) {
            $target = ! app(SlotService::class)->hours($date)['open'];
            $usual = DB::table('opening_hours')->where('weekday', CarbonImmutable::parse($date)->isoWeekday())->first();
            if ((bool) ($usual->is_open ?? false) === $target) {
                DB::table('opening_exceptions')->where('date', $date)->delete();
            } else {
                DB::table('opening_exceptions')->updateOrInsert(['date' => $date], ['is_open' => $target, 'starts_at' => substr($usual->starts_at ?? '18:00', 0, 5), 'ends_at' => substr($usual->ends_at ?? '23:00', 0, 5),
                    'reason' => $target ? 'Ouverture exceptionnelle' : 'Fermeture exceptionnelle', 'created_at' => now(), 'updated_at' => now()]);
            }

            return $target;
        });
    }

    public function deleteException(int $exception): void
    {
        app(RestaurantLock::class)->run(fn () => DB::table('opening_exceptions')->where('id', $exception)->delete());
    }

    /**
     * Products that can be placed in the composition of a menu or an offer.
     *
     * @return Builder<Product>
     */
    public function compositionProducts(string $kind): Builder
    {
        $products = Product::query()->with('parent')->where('has_variants', false)->where(fn (Builder $q) => $q->whereNull('parent_id')->orWhereHas('parent', fn (Builder $parent) => $parent->whereNull('deleted_at')->where('has_variants', true)));
        // Products reserved for menus are only picked in the steps of a formula, never in a fixed composition.
        // (The dish form also lists them: the sides allowed for a kids' dish are reserved for menus.)
        $menuOnly = app(CategoryCodes::class)->menuOnlyIds();
        if ($kind !== 'product' && $menuOnly !== []) {
            $products->where(fn (Builder $q) => $q->whereNull('category_id')->orWhereNotIn('category_id', $menuOnly));
        }
        if ($kind !== 'offer') {
            $products->where('offer_only', false)->where(fn (Builder $q) => $q->whereNull('parent_id')->orWhereHas('parent', fn (Builder $parent) => $parent->where('offer_only', false)));
        }

        return $products->orderBy('name');
    }

    /** @return array<int, int> */
    public function composition(string $kind, ?int $item): array
    {
        return $item && $kind !== 'product' ? DB::table($kind.'_items')->where($kind.'_id', $item)->pluck('quantity', 'product_id')->all() : [];
    }

    public function saveItem(Request $request, string $kind, ?int $item = null, bool $restore = false): CatalogItem
    {
        $catalog = app(CatalogManagementService::class);
        $money = 'regex:/^\d{1,5}([.,]\d{1,2})?$/';
        $rules = ['name' => 'required|string|max:255', 'name_lo' => 'nullable|string|max:255', 'description' => 'nullable|string|max:5000', 'price' => ['required', $money], 'available' => 'required|boolean', 'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:20480', 'remove_image' => 'sometimes|boolean'];
        if ($kind === 'product') {
            $rules['restricted_sides'] = 'sometimes|boolean';
            $rules['compatible_side_ids'] = 'nullable|array|max:100';
            $rules['compatible_side_ids.*'] = 'required|integer|distinct|exists:products,id';
            $rules['category_id'] = ['nullable', function ($attribute, $value, $fail) {
                if (! is_scalar($value) || (! in_array($value, array_map(fn ($code) => 'type:'.$code, array_keys(Category::LABELS)), true) && (! ctype_digit((string) $value) || ! Category::query()->whereKey($value)->exists()))) {
                    $fail('Choisissez une catégorie valide.');
                }
            }];
            $rules['display_category_id'] = 'nullable|integer|exists:categories,id';
            $rules['veggie'] = 'sometimes|boolean';
            $rules['allergens_known'] = 'sometimes|boolean';
            $rules['allergens'] = 'nullable|array|max:14';
            $rules['allergens.*'] = 'string|distinct|in:'.implode(',', array_keys(Product::ALLERGENS));
            $rules['has_variants'] = 'sometimes|boolean';
            $rules['offer_only'] = 'sometimes|boolean';
            $rules['menu_supplement'] = ['nullable', $money];
            $rules['price'] = ['exclude_if:has_variants,1', 'required', $money];
            $rules['variants'] = 'exclude_unless:has_variants,1|required|array|min:1|max:50';
            $rules['variants.*.id'] = 'nullable|integer|distinct';
            $rules['variants.*.label'] = 'required|string|max:100|distinct:ignore_case';
            $rules['variants.*.price'] = ['required', $money];
            $rules['variants.*.image'] = 'nullable|image|mimes:jpg,jpeg,png,webp|max:20480';
            $rules['variants.*.remove_image'] = 'sometimes|boolean';
            $rules['variants.*.available'] = 'required|boolean';
            $rules['variants.*.veggie'] = 'sometimes|boolean';
        } else {
            $rules['composition'] = 'nullable|array';
            $rules['composition.*'] = 'nullable|integer|min:0|max:50';
        }
        if ($kind === 'offer') {
            $rules['starts_at'] = 'required|date_format:Y-m-d\TH:i';
            $rules['no_end_date'] = 'sometimes|boolean';
            $rules['ends_at'] = 'exclude_if:no_end_date,1|required|date_format:Y-m-d\TH:i|after:starts_at';
            $rules['create_offer_product'] = 'sometimes|boolean';
            $rules['offer_product'] = 'exclude_unless:create_offer_product,1|required|array';
            $rules['offer_product.name'] = 'required|string|max:255';
            $rules['offer_product.description'] = 'nullable|string|max:5000';
            $rules['offer_product.price'] = ['required', $money];
            $rules['offer_product.quantity'] = 'required|integer|min:1|max:50';
        }
        $rules['limit_weekdays'] = 'sometimes|boolean';
        $rules['available_weekdays'] = 'exclude_unless:limit_weekdays,1|required|array|min:1|max:7';
        $rules['available_weekdays.*'] = 'integer|distinct|between:1,7';
        $data = $request->validate($rules, ['available_weekdays.required' => 'Cochez au moins un jour, ou désactivez la limitation par jour.']);
        // Optional and off by default: without it the item is sold every day.
        $days = $request->boolean('limit_weekdays') ? array_map('intval', $data['available_weekdays'] ?? []) : [];
        sort($days);
        unset($data['limit_weekdays'], $data['available_weekdays']);
        if ($kind === 'product') {
            // Not ticked as filled in: unknown, so the dish is hidden by the allergen filters of the menu card.
            $data['allergens'] = $request->boolean('allergens_known') ? array_values($data['allergens'] ?? []) : null;
            unset($data['allergens_known']);
        }
        if (in_array($kind, ['product', 'offer'], true)) {
            $data['available_weekdays'] = $days === [] ? null : $days;
        }
        if (isset($data['price'])) {
            $data['price'] = $catalog->cents($data['price']);
        }
        if ($kind === 'product') {
            $data['has_variants'] = $request->boolean('has_variants');
            $data['offer_only'] = $request->boolean('offer_only');
            if (array_key_exists('menu_supplement', $data)) {
                $data['menu_supplement'] = filled($data['menu_supplement']) ? $catalog->cents((string) $data['menu_supplement']) : 0;
            }
            $data['variants'] = $data['variants'] ?? [];
            foreach ($data['variants'] as &$variant) {
                $variant['price'] = $catalog->cents($variant['price']);
                if (isset($variant['image'])) {
                    $variant['image'] = app(CatalogImageService::class)->store($variant['image']);
                } elseif ($variant['remove_image'] ?? false) {
                    $variant['image'] = null;
                }
            }
            unset($variant);
        }
        if ($kind === 'offer') {
            $tz = RestaurantSetting::query()->findOrFail(1)->timezone;
            $data['starts_at'] = CarbonImmutable::parse($data['starts_at'], $tz)->utc();
            $data['ends_at'] = $request->boolean('no_end_date') ? null : CarbonImmutable::parse($data['ends_at'], $tz)->utc();
            if (isset($data['offer_product'])) {
                $data['offer_product']['price'] = $catalog->cents($data['offer_product']['price']);
            }
        }
        unset($data['image'], $data['remove_image']);
        if ($request->boolean('remove_image')) {
            $data['image'] = null;
        }
        if ($request->hasFile('image')) {
            $data['image'] = app(CatalogImageService::class)->store($request->file('image'));
        }

        return $catalog->save($kind, $item, $data, $restore);
    }

    public function archiveItem(string $kind, int $item): void
    {
        app(RestaurantLock::class)->run(fn () => app(CatalogService::class)->model($kind)::query()->findOrFail($item)->delete());
    }

    /**
     * With $withTabs, the position is the rank among all the menu tabs (categories, "Offres" and "Menus"),
     * as chosen in the back-office; otherwise (Windows application) it is the rank among the categories only.
     */
    public function saveCategory(Request $request, bool $withTabs = false): Category
    {
        $data = $request->validate(['id' => 'nullable|exists:categories,id', 'code' => ['nullable', Rule::in(array_keys(Category::LABELS))], 'name' => ['required', 'string', 'max:255', Rule::unique('categories')->ignore($request->integer('id'))], 'position' => 'required|integer|min:0|max:999', 'menu_only' => 'sometimes|boolean', 'menu_type_id' => 'sometimes|nullable|integer|exists:menu_types,id']);
        // A category of a menu type (Menu enfant…) is always reserved for menus.
        if (! empty($data['menu_type_id'])) {
            $data['menu_only'] = true;
        } elseif (array_key_exists('menu_only', $data) && ! $data['menu_only']) {
            $data['menu_type_id'] = null;
        }

        return app(RestaurantLock::class)->run(function () use ($data, $withTabs) {
            $category = Category::query()->updateOrCreate(['id' => $data['id'] ?? null], $data);
            // The submitted position is a rank: the other entries shift to make room.
            if ($withTabs) {
                CatalogTabs::place((string) $category->id, $data['position']);
            } else {
                DisplayOrder::place(Category::query(), $category, $data['position']);
            }

            return $category->refresh();
        });
    }

    /** Moves a menu tab ("offers", "menus" or a category id) one rank up (-1) or down (+1). */
    public function moveTab(string $key, int $offset): void
    {
        app(RestaurantLock::class)->run(fn () => CatalogTabs::move($key, $offset));
    }

    /** Places the "Offres" or "Menus" tab at a 0-based rank among the menu tabs. */
    public function placeTab(string $key, int $rank): void
    {
        abort_unless(isset(CatalogTabs::LABELS[$key]), 404);
        app(RestaurantLock::class)->run(fn () => CatalogTabs::place($key, $rank));
    }

    public function deleteCategory(int $category): void
    {
        app(RestaurantLock::class)->run(function () use ($category) {
            $category = Category::query()->findOrFail($category);
            // Unclassified main courses must not become orderable without their side.
            $productIds = Product::withTrashed()->where('category_id', $category->id)->pluck('id');
            Product::withTrashed()->where(fn (Builder $query) => $query->where('category_id', $category->id)->orWhereIn('parent_id', $productIds))->update(['category_id' => null, 'available' => false]);
            // Dishes only listed under this category go back under their own type's category.
            Product::withTrashed()->where('display_category_id', $category->id)->update(['display_category_id' => null]);
            $category->delete();
            DisplayOrder::normalize(Category::query());
        });
    }

    /** Creates or updates a promotional offer from the back-office form. */
    public function savePromotion(Request $request, ?int $promotion = null): Promotion
    {
        $targets = ['all', 'category', 'product'];
        $data = $request->validate([
            'name' => 'required|string|max:255', 'description' => 'nullable|string|max:2000',
            'type' => ['required', Rule::in(array_keys(Promotion::TYPES))],
            'target_type' => ['required_unless:type,order', 'nullable', Rule::in($targets)],
            'target_category_id' => 'nullable|required_if:target_type,category|exists:categories,id',
            'target_product_id' => 'nullable|required_if:target_type,product|exists:products,id',
            'reward_target_type' => ['nullable', Rule::in(['same', ...$targets])],
            'reward_category_id' => 'nullable|required_if:reward_target_type,category|exists:categories,id',
            'reward_product_id' => 'nullable|required_if:reward_target_type,product|exists:products,id',
            'buy_quantity' => 'nullable|integer|min:1|max:20', 'reward_quantity' => 'nullable|integer|min:1|max:20',
            'value_type' => 'required|in:percent,amount',
            'value' => ['required', 'regex:/^\d{1,5}([.,]\d{1,2})?$/'],
            'min_total' => ['nullable', 'regex:/^\d{1,5}([.,]\d{1,2})?$/'],
            'max_per_order' => 'nullable|integer|min:1|max:50',
            'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
            'limit_weekdays' => 'nullable|boolean', 'available_weekdays' => 'nullable|array', 'available_weekdays.*' => 'integer|between:1,7',
            'active' => 'required|boolean',
        ], [
            'ends_on.after_or_equal' => 'La date de fin doit suivre la date de début.',
            'value.regex' => 'Indiquez une valeur comme 5, 10 ou 2,50.',
            'min_total.regex' => 'Indiquez un montant minimum comme 25 ou 25,50.',
        ]);
        $catalog = app(CatalogManagementService::class);
        $type = $data['type'];
        $value = $data['value_type'] === 'percent' ? (int) round((float) str_replace(',', '.', $data['value'])) : $catalog->cents($data['value']);
        if ($value < 1 || ($data['value_type'] === 'percent' && $value > 100)) {
            throw ValidationException::withMessages(['value' => $data['value_type'] === 'percent' ? 'Le pourcentage doit être compris entre 1 et 100 (100 % = offert).' : 'Le montant de la remise doit être positif.']);
        }
        $target = fn (?string $kind, string $prefix) => match ($kind) {
            'category' => (int) $data[$prefix.'_category_id'],
            'product' => (int) $data[$prefix.'_product_id'],
            default => null,
        };
        $targetType = $type === 'order' ? 'all' : ($data['target_type'] ?? 'all');
        $rewardType = $type === 'buy_get' && ($data['reward_target_type'] ?? 'same') !== 'same' ? $data['reward_target_type'] : null;
        $days = $request->boolean('limit_weekdays') ? array_values(array_unique(array_map('intval', $data['available_weekdays'] ?? []))) : [];
        if ($request->boolean('limit_weekdays') && $days === []) {
            throw ValidationException::withMessages(['available_weekdays' => 'Choisissez au moins un jour, ou décochez « Valable uniquement certains jours ».']);
        }

        return app(RestaurantLock::class)->run(function () use ($promotion, $data, $type, $value, $target, $targetType, $rewardType, $days, $catalog) {
            $entry = $promotion ? Promotion::query()->findOrFail($promotion) : new Promotion;
            $entry->fill([
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'type' => $type,
                'target_type' => $targetType, 'target_id' => $type === 'order' ? null : $target($targetType, 'target'),
                'reward_target_type' => $rewardType, 'reward_target_id' => $rewardType ? $target($rewardType, 'reward') : null,
                'buy_quantity' => $type === 'buy_get' ? (int) ($data['buy_quantity'] ?? 1) : 1,
                'reward_quantity' => $type === 'buy_get' ? (int) ($data['reward_quantity'] ?? 1) : 1,
                'value_type' => $data['value_type'], 'value' => $value,
                'min_total' => filled($data['min_total'] ?? null) ? $catalog->cents($data['min_total']) : null,
                'max_per_order' => $type === 'buy_get' && filled($data['max_per_order'] ?? null) ? (int) $data['max_per_order'] : null,
                'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null,
                'available_weekdays' => $days === [] ? null : $days, 'active' => (bool) $data['active'],
            ])->save();

            return $entry;
        });
    }

    /** Past orders keep the saving and the promotion's name they were placed with. */
    public function deletePromotion(int $promotion): void
    {
        app(RestaurantLock::class)->run(fn () => Promotion::query()->findOrFail($promotion)->delete());
    }

    public function saveRule(Request $request, ?int $rule = null, bool $restore = false): MenuRule
    {
        $menus = app(DynamicMenuService::class);
        // Two kinds of formulas: by dish types (classic) or made of steps, each one drawing from a category.
        // Without the "mode" field (Windows application), a menu made of steps stays one and keeps its steps when none are sent.
        $existing = $rule ? MenuRule::withTrashed()->find($rule) : null;
        // Menu category: an existing one, none (shown directly in the Menus tab), or "new", created on the spot with the formula.
        // Without the field (older forms), the formula keeps its category.
        $choice = $request->has('menu_category') ? (string) $request->input('menu_category') : null;
        // Kind of formula: by dish types ("categories"), custom steps ("steps") or a menu type ("type:ID": Menu enfant…),
        // which offers one article of each of its categories, in order. Nothing else to set up for a menu type.
        $mode = $request->has('mode') ? (string) $request->input('mode') : null;
        $menuType = null;
        if ($mode !== null && str_starts_with($mode, 'type:')) {
            $menuType = MenuType::query()->with('categories')->find((int) substr($mode, 5));
            if (! $menuType || $menuType->categories->isEmpty()) {
                throw ValidationException::withMessages(['mode' => 'Ce type de menu n’existe plus ou n’a aucune catégorie : choisissez-en un autre.']);
            }
        } elseif ($mode === null && $existing?->menu_type_id) {
            // Older forms (Windows application): a formula of a type stays one.
            $menuType = MenuType::query()->with('categories')->find($existing->menu_type_id);
        }
        $simple = $menuType !== null && $menuType->categories->isNotEmpty();
        $withSteps = $simple || ($mode !== null ? $mode === 'steps' : (bool) $existing?->uses_steps);
        $keepSteps = ! $simple && $withSteps && ! $request->has('steps') && $existing?->uses_steps;
        $rules = ['name' => 'required|string|max:255', 'name_lo' => 'nullable|string|max:255', 'description' => 'nullable|string|max:5000', 'mode' => ['sometimes', 'string', 'regex:/^(categories|steps|type:\d+)$/'],
            'price' => ['required', 'regex:/^\d{1,5}([.,]\d{1,2})?$/'], 'available' => 'required|boolean', 'visible' => 'required|boolean', 'position' => 'required|integer|min:0|max:999'];
        if (! $withSteps) {
            $rules += ['categories' => 'required|array|min:1|max:5', 'categories.*' => ['required', 'string', 'distinct', Rule::in(DynamicMenuService::CATEGORIES)]];
        } elseif (! $keepSteps && ! $simple) {
            $rules += ['steps' => 'required|array|min:1|max:10', 'steps.*.id' => 'nullable|integer',
                'steps.*.category_id' => 'required|integer|exists:categories,id', 'steps.*.label' => 'nullable|string|max:100',
                // Simple form: what the customer does ("choice") and how many articles; older forms send the details.
                'steps.*.choice' => 'sometimes|in:required,optional,included',
                'steps.*.required' => 'exclude_with:steps.*.choice|required|boolean', 'steps.*.min_choices' => 'exclude_with:steps.*.choice|required|integer|min:1|max:10', 'steps.*.max_choices' => 'required|integer|min:1|max:10',
                'steps.*.depends_on' => 'nullable|integer|min:1|max:10', 'steps.*.included' => 'sometimes|boolean'];
        }
        $rules += ['type_included' => 'sometimes|array', 'type_included.*' => 'boolean', 'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:20480', 'remove_image' => 'sometimes|boolean'];
        $data = $request->validate($rules, ['steps.required' => 'Ajoutez au moins une étape au menu.', 'steps.*.category_id.required' => 'Choisissez la catégorie de chaque étape.']);
        if (! $withSteps && ! $menus->validCategories($data['categories'])) {
            throw ValidationException::withMessages(['categories' => 'Une formule propose soit un plat classique, soit un plat du chef, jamais les deux.']);
        }
        $steps = [];
        $codes = Category::query()->whereIn('id', array_column($data['steps'] ?? [], 'category_id'))->pluck('code', 'id');
        $dish = null;
        foreach (array_values($data['steps'] ?? []) as $index => $step) {
            $rank = $index + 1;
            $code = $codes[(int) $step['category_id']] ?? null;
            if (isset($step['choice'])) {
                // A side placed after a dish follows the sides allowed for that dish.
                $step = ['id' => $step['id'] ?? null, 'category_id' => $step['category_id'], 'label' => $step['label'] ?? null,
                    'required' => $step['choice'] !== 'optional', 'included' => $step['choice'] === 'included',
                    'min_choices' => 1, 'max_choices' => $step['choice'] === 'included' ? 1 : $step['max_choices'], 'depends_on' => $code === 'side' ? $dish : null];
            }
            if (in_array($code, ['main', 'chef_main'], true)) {
                $dish = $rank;
            }
            if ((int) $step['max_choices'] < (int) $step['min_choices']) {
                throw ValidationException::withMessages(['steps' => 'Étape '.$rank.' : le nombre maximum de choix doit être au moins égal au minimum.']);
            }
            $dependsOn = isset($step['depends_on']) ? (int) $step['depends_on'] : null;
            if ($dependsOn !== null && $dependsOn >= $rank) {
                throw ValidationException::withMessages(['steps' => 'Étape '.$rank.' : elle ne peut dépendre que d’une étape précédente.']);
            }
            $steps[] = ['id' => isset($step['id']) ? (int) $step['id'] : null, 'category_id' => (int) $step['category_id'], 'label' => filled($step['label'] ?? null) ? trim($step['label']) : null, 'position' => $index, 'required' => (bool) $step['required'], 'min_choices' => (int) $step['min_choices'], 'max_choices' => (int) $step['max_choices'], 'depends_on' => $dependsOn, 'included' => (bool) ($step['included'] ?? false)];
        }
        if ($simple) {
            // One step per category, the existing steps reused in order so that menus already in a cart stay valid.
            $existingIds = $existing ? $existing->menuSteps()->pluck('id')->all() : [];
            $steps = [];
            foreach (DynamicMenuService::defaultSteps($menuType->categories->map(fn (Category $category) => ['id' => $category->id, 'code' => $category->code, 'name' => $category->name])->all()) as $index => $step) {
                // Included (every article, no choice) or a choice, as set for each category; kept when the form does not say.
                $included = array_key_exists('type_included', $data) ? (bool) ($data['type_included'][$step['category_id']] ?? false)
                    : (bool) $existing?->menuSteps()->where('category_id', $step['category_id'])->value('included');
                $steps[] = [...$step, 'id' => $existingIds[$index] ?? null, 'label' => null, 'position' => $index, 'depends_on' => $step['depends_on'] === '' ? null : (int) $step['depends_on'], 'included' => $included];
            }
        }
        $groups = app(MenuCategoryService::class);
        if ($choice !== null && $choice !== '' && $choice !== 'new' && ! MenuCategory::query()->whereKey(ctype_digit($choice) ? (int) $choice : 0)->exists()) {
            throw ValidationException::withMessages(['menu_category' => 'Cette catégorie de menus n’existe plus : choisissez-en une autre.']);
        }
        $newCategory = $choice === 'new' ? $groups->validateNew($request) : null;
        // Optional photo of the formula (its tile in the Menus tab): a new one, removed, or kept.
        $image = $request->hasFile('image') ? app(CatalogImageService::class)->store($request->file('image')) : ($request->boolean('remove_image') ? false : null);

        return app(RestaurantLock::class)->run(function () use ($data, $menus, $rule, $restore, $choice, $groups, $newCategory, $withSteps, $keepSteps, $steps, $menuType, $image) {
            $entry = $rule ? ($restore ? MenuRule::withTrashed() : MenuRule::query())->findOrFail($rule) : new MenuRule;
            if ($restore && $entry->trashed()) {
                $entry->deleted_at = null;
            }
            $categoryId = match (true) {
                $newCategory !== null => $groups->write(null, $newCategory['name'], $newCategory['image'])->id,
                $choice === null => $entry->menu_category_id,
                $choice === '' => null,
                default => (int) $choice,
            };
            if ($image !== null) {
                $entry->image = $image === false ? null : $image;
            }
            $entry->fill(['name' => $data['name'], 'description' => $data['description'] ?? null, 'uses_steps' => $withSteps, 'menu_type_id' => $menuType?->id, 'category_key' => $withSteps ? '' : $menus->categoryKey($data['categories'] ?? []), 'price' => app(CatalogManagementService::class)->cents($data['price']), 'available' => $data['available'], 'visible' => $data['visible'], 'position' => $data['position'], 'menu_category_id' => $categoryId, 'version' => $entry->exists ? $entry->version + 1 : 1])->save();
            // The position is a rank within the formula's category.
            DisplayOrder::place(MenuRule::query()->where('menu_category_id', $categoryId), $entry, $data['position']);
            // Steps are updated in place, so the menus already in a cart keep pointing at the same steps.
            $kept = [];
            if (! $keepSteps) {
                foreach ($withSteps ? $steps : [] as $step) {
                    $row = $step['id'] ? $entry->menuSteps()->whereKey($step['id'])->first() : null;
                    unset($step['id']);
                    $row = $row ? tap($row)->update($step) : $entry->menuSteps()->create($step);
                    $kept[] = $row->id;
                }
                $entry->menuSteps()->whereNotIn('id', $kept)->delete();
            }

            return $entry;
        });
    }

    public function archiveRule(int $rule): void
    {
        app(RestaurantLock::class)->run(fn () => MenuRule::query()->findOrFail($rule)->delete());
    }

    /**
     * Archived products, offers and formulas, most recently archived first,
     * with the number of orders that contained each of them.
     *
     * @return array{products: Collection<int, Product>, offers: Collection<int, Offer>, formulas: Collection<int, MenuRule>, orders: array<string, array<int, int>>}
     */
    public function archive(): array
    {
        $products = Product::onlyTrashed()->whereNull('parent_id')->orderByDesc('deleted_at')->orderByDesc('id')->get();
        $offers = Offer::onlyTrashed()->orderByDesc('deleted_at')->orderByDesc('id')->get();
        $formulas = MenuRule::onlyTrashed()->orderByDesc('deleted_at')->orderByDesc('id')->get();

        // A product sold through its variants counts the orders of every variant.
        $owners = Product::withTrashed()->whereIn('parent_id', $products->modelKeys())->pluck('parent_id', 'id')->map(fn ($id) => (int) $id)->all();
        foreach ($products->modelKeys() as $id) {
            $owners[$id] = $id;
        }
        $orders = ['product' => [], 'offer' => [], 'formula' => []];
        foreach ([['product', 'product', array_keys($owners)], ['offer', 'offer', $offers->modelKeys()], ['formula', 'dynamic_menu', $formulas->modelKeys()]] as [$kind, $type, $ids]) {
            if ($ids === []) {
                continue;
            }
            $rows = DB::table('order_items')->where('item_type', $type)->whereIn('item_id', $ids)->select('item_id', 'order_id')->distinct()->get();
            foreach ($rows->groupBy(fn ($row) => $kind === 'product' ? $owners[(int) $row->item_id] : (int) $row->item_id) as $id => $lines) {
                $orders[$kind][(int) $id] = $lines->pluck('order_id')->unique()->count();
            }
        }

        return ['products' => $products, 'offers' => $offers, 'formulas' => $formulas, 'orders' => $orders];
    }
}
