<?php

namespace App\Services;

use App\Models\MenuRule;
use App\Models\MenuRuleStep;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DynamicMenuService
{
    public const CATEGORIES = ['starter', 'main', 'chef_main', 'dessert', 'drink'];

    /** @param array<int, string> $categories */
    public function categoryKey(array $categories): string
    {
        return implode(',', array_values(array_intersect(self::CATEGORIES, $categories)));
    }

    /** @param array<int, string> $categories */
    public function validCategories(array $categories): bool
    {
        return $categories !== [] && count($categories) === count(array_unique($categories))
            && array_diff($categories, self::CATEGORIES) === []
            && ! (in_array('main', $categories, true) && in_array('chef_main', $categories, true));
    }

    /** @param array<string, int> $selections */
    public function key(array $selections, ?int $ruleId = null): string
    {
        ksort($selections);

        return 'composed:'.rtrim(strtr(base64_encode(json_encode(['selections' => $selections, 'rule_id' => $ruleId, 'uuid' => (string) Str::uuid()], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * Steps proposed for a menu category's own product categories, in their order: one choice each, mandatory,
     * a side following the dish chosen at the closest step before it.
     *
     * @param  array<int, array{id: int, code: string|null, name: string}>  $categories
     * @return list<array{category_id: int, label: string, required: bool, min_choices: int, max_choices: int, depends_on: int|string}>
     */
    public static function defaultSteps(array $categories): array
    {
        $steps = [];
        $dish = null;
        foreach (array_values($categories) as $index => $category) {
            $steps[] = ['category_id' => $category['id'], 'label' => '', 'required' => true, 'min_choices' => 1, 'max_choices' => 1, 'depends_on' => $category['code'] === 'side' && $dish !== null ? $dish : ''];
            if (in_array($category['code'], ['main', 'chef_main'], true)) {
                $dish = $index + 1;
            }
        }

        return $steps;
    }

    /**
     * Cart key of a menu made of steps: the products chosen at each step (step id => product ids).
     *
     * @param  array<int, array<int, int>>  $steps
     */
    public function stepKey(int $ruleId, array $steps): string
    {
        $steps = array_filter(array_map(fn (array $ids) => array_values(array_map('intval', $ids)), $steps), fn (array $ids) => $ids !== []);
        ksort($steps);

        return 'composed:'.rtrim(strtr(base64_encode(json_encode(['steps' => (object) $steps, 'rule_id' => $ruleId, 'uuid' => (string) Str::uuid()], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /** @return array{selections: array<string, int>, steps: array<int, list<int>>|null, rule_id: int|null, uuid: string} */
    public function decode(string $key): array
    {
        $raw = base64_decode(strtr(substr($key, 9), '-_', '+/'), true);
        $data = $raw === false ? null : json_decode($raw, true);
        if (! is_array($data) || ! isset($data['uuid']) || ! is_string($data['uuid']) || ! Str::isUuid($data['uuid']) || (isset($data['rule_id']) && ! is_int($data['rule_id']))) {
            $this->invalid();
        }
        if (array_key_exists('steps', $data)) {
            // Menu made of steps: a formula is required, and each step holds a short list of product ids.
            if (! is_array($data['steps']) || ! isset($data['rule_id']) || count($data['steps']) > 20) {
                $this->invalid();
            }
            $steps = [];
            foreach ($data['steps'] as $stepId => $ids) {
                if (! is_int($stepId) || $stepId < 1 || ! is_array($ids) || ! array_is_list($ids) || count($ids) > 20) {
                    $this->invalid();
                }
                foreach ($ids as $id) {
                    if (! is_int($id) || $id < 1) {
                        $this->invalid();
                    }
                }
                $steps[$stepId] = $ids;
            }

            return ['selections' => [], 'steps' => $steps, 'rule_id' => $data['rule_id'], 'uuid' => $data['uuid']];
        }
        if (! isset($data['selections']) || ! is_array($data['selections'])) {
            $this->invalid();
        }
        foreach ($data['selections'] as $code => $id) {
            if (! in_array($code, ['starter', 'main', 'chef_main', 'side', 'dessert', 'drink'], true) || ! is_int($id) || $id < 1) {
                $this->invalid();
            }
        }

        return ['selections' => $data['selections'], 'steps' => null, 'rule_id' => $data['rule_id'] ?? null, 'uuid' => $data['uuid']];
    }

    /**
     * Every product of a composed cart line (classic formula, dish with its side or menu made of steps).
     *
     * @return list<int>
     */
    public function productIds(string $key): array
    {
        $data = $this->decode($key);

        return $data['steps'] !== null ? array_merge([], ...array_values($data['steps'])) : array_values($data['selections']);
    }

    /** @return array<string, mixed> */
    public function quote(string $key, int $quantity, ?CarbonImmutable $pickup = null): array
    {
        $data = $this->decode($key);
        if ($data['steps'] !== null) {
            return $this->quoteSteps($data['rule_id'] ?? 0, $data['steps'], $data['uuid'], $quantity, $pickup);
        }
        $selections = $data['selections'];
        if ($quantity < 1 || $quantity > 50 || $selections === [] || (isset($selections['side']) && ! isset($selections['main'])) || (isset($selections['main']) && isset($selections['chef_main']))) {
            $this->invalid();
        }
        $catalog = app(CatalogService::class);
        $products = [];
        $composition = [];
        $sum = 0;
        foreach (['starter', 'main', 'chef_main', 'side', 'dessert', 'drink'] as $code) {
            if (! isset($selections[$code])) {
                continue;
            }
            $product = Product::query()->find($selections[$code]);
            if (! $product || ! $catalog->productAvailable($product, false, $pickup) || $product->categoryCode() !== $code) {
                $this->invalid();
            }
            $products[$code] = $product;
            $sum += $product->price;
            $composition[] = ['name' => $product->displayName(), 'quantity' => 1, 'product_id' => $product->id, 'category' => $code, 'price' => $product->price, 'includes_side' => $product->includesSide()];
        }
        // A dish without any compatible side available (its starch already in the bowl, sides sold out) joins a formula alone.
        if (isset($products['main']) && (isset($products['side']) ? ! $products['main']->acceptsSide($products['side']) : ($data['rule_id'] === null || $this->sides($products['main']) !== []))) {
            $this->invalid();
        }
        $rule = null;
        if ($data['rule_id'] !== null) {
            $rule = MenuRule::query()->find($data['rule_id']);
            if (! $rule || ! $rule->available || $rule->category_key !== $this->categoryKey(array_keys($selections)) || ! $this->validCategories($rule->categories())) {
                $this->invalid();
            }
        } elseif (array_keys($products) !== ['main', 'side']) {
            $this->invalid();
        }

        $main = $products['main'] ?? null;
        if ($rule === null && $main === null) {
            $this->invalid();
        }

        return ['item_type' => $rule ? 'dynamic_menu' : 'paired_product', 'item_id' => $rule ? $rule->id : $main->id, 'instance_uuid' => $data['uuid'], 'name' => $rule ? $rule->label() : $main->displayName(), 'composition' => $composition, 'quantity' => $quantity, 'unit_price' => $rule ? $rule->price : $sum, 'pricing_snapshot' => ['rule_id' => $rule?->id, 'version' => $rule?->version, 'a_la_carte' => $sum, 'categories' => array_keys($products)]];
    }

    /**
     * Prices and checks a menu made of steps: each step holds between its minimum and maximum of products of its
     * category (or nothing when optional), all on sale inside a menu, and a step depending on a dish only holds what
     * that dish allows. The price is the formula's, plus the supplement of each product chosen.
     *
     * @param  array<int, list<int>>  $chosenSteps
     * @return array<string, mixed>
     */
    private function quoteSteps(int $ruleId, array $chosenSteps, string $uuid, int $quantity, ?CarbonImmutable $pickup): array
    {
        $rule = MenuRule::query()->with('menuSteps.category')->find($ruleId);
        if ($quantity < 1 || $quantity > 50 || ! $rule || ! $rule->available || ! $rule->uses_steps || $rule->menuSteps->isEmpty()
            || array_diff(array_keys($chosenSteps), $rule->menuSteps->modelKeys()) !== []) {
            $this->invalid();
        }
        $products = Product::query()->with('parent')->whereIn('id', array_merge([], ...array_values($chosenSteps)))->get()->keyBy('id');
        $chosen = [];
        $composition = [];
        $supplements = 0;
        $sum = 0;
        foreach ($rule->menuSteps->values() as $index => $step) {
            $dishes = $step->depends_on !== null ? ($chosen[$step->depends_on] ?? []) : null;
            if ($step->included) {
                // Included: every available article of the category (allowed by the dish) comes with the menu, no supplement.
                $included = $this->stepProducts($step)->filter(fn (Product $product) => $this->fitsStep($product, $step, $dishes, $pickup))->values();
                if ($included->isEmpty() && $step->required) {
                    throw ValidationException::withMessages(['cart' => '« '.$step->title().' » n’est plus disponible pour ce menu. Composez de nouveau votre menu.']);
                }
                foreach ($included as $product) {
                    $chosen[$index + 1][] = $product;
                    $sum += $product->price;
                    $composition[] = ['name' => $product->displayName(), 'quantity' => 1, 'product_id' => $product->id, 'category' => $product->categoryCode(), 'step' => $step->title(), 'price' => $product->price, 'supplement' => 0, 'included' => true];
                }

                continue;
            }
            $ids = $chosenSteps[$step->id] ?? [];
            if ($ids === [] ? $step->required : (count($ids) < $step->minimum() || count($ids) > $step->maximum())) {
                throw ValidationException::withMessages(['cart' => 'Étape « '.$step->title().' » : '.($step->minimum() === $step->maximum() ? 'choisissez '.$step->minimum() : 'choisissez entre '.$step->minimum().' et '.$step->maximum()).' produit'.($step->maximum() > 1 ? 's' : '').'.']);
            }
            if (count($ids) !== count(array_unique($ids))) {
                $this->invalid();
            }
            foreach ($ids as $id) {
                $product = $products->get($id);
                if (! $product || ! $this->fitsStep($product, $step, $dishes, $pickup)) {
                    throw ValidationException::withMessages(['cart' => 'Étape « '.$step->title().' » : ce choix n’est plus disponible. Composez de nouveau votre menu.']);
                }
                $chosen[$index + 1][] = $product;
                $supplements += $product->menu_supplement;
                $sum += $product->price;
                $composition[] = ['name' => $product->displayName(), 'quantity' => 1, 'product_id' => $product->id, 'category' => $product->categoryCode(), 'step' => $step->title(), 'price' => $product->price, 'supplement' => $product->menu_supplement];
            }
        }

        return ['item_type' => 'dynamic_menu', 'item_id' => $rule->id, 'instance_uuid' => $uuid, 'name' => $rule->label(), 'composition' => $composition, 'quantity' => $quantity, 'unit_price' => $rule->price + $supplements,
            'pricing_snapshot' => ['rule_id' => $rule->id, 'version' => $rule->version, 'a_la_carte' => $sum, 'supplements' => $supplements, 'steps' => $rule->menuSteps->modelKeys()]];
    }

    /**
     * Products of the step's category (the dishes themselves, or their variants), before any availability check.
     *
     * @return Collection<int, Product>
     */
    private function stepProducts(MenuRuleStep $step): Collection
    {
        if ($step->category_id === null) {
            return collect();
        }

        return Product::query()->with('parent')->where('has_variants', false)
            ->where(fn ($q) => $q->where('category_id', $step->category_id)->orWhereHas('parent', fn ($parent) => $parent->where('category_id', $step->category_id)))
            ->orderBy('name')->orderBy('variant_label')->get()->toBase();
    }

    /**
     * Can the product be chosen at this step? It belongs to the step's category, is on sale (inside a menu) and,
     * when the step follows a dish ($dishes: the products chosen at that earlier step), one of them allows it.
     *
     * @param  list<Product>|null  $dishes
     */
    public function fitsStep(Product $product, MenuRuleStep $step, ?array $dishes, ?CarbonImmutable $pickup = null): bool
    {
        $owner = $product->parent ?? $product;
        if ($step->category_id === null || (int) $owner->getAttribute('category_id') !== $step->category_id
            || ! app(CatalogService::class)->productAvailable($product, false, $pickup, true)) {
            return false;
        }

        return $dishes === null || collect($dishes)->contains(fn (Product $dish) => $dish->allowsCompanion($product));
    }

    /**
     * Choices offered at each step of a menu made of steps, as shown to the customer. A dish that leaves a mandatory
     * step depending on it without enough choices is left out; a step without any choice is left out when optional.
     * The menu is available when every mandatory step keeps enough choices.
     *
     * @return array{available: bool, steps: list<array{step: MenuRuleStep, rank: int, options: array<int, array<string, mixed>>}>}
     */
    public function stepChoices(MenuRule $rule, ?CarbonImmutable $pickup = null): array
    {
        $rule->loadMissing('menuSteps.category');
        $steps = $rule->menuSteps->values();
        $categoryIds = $steps->pluck('category_id')->filter()->unique()->all();
        $products = $categoryIds === [] ? collect() : Product::query()->with('parent')->where('has_variants', false)
            ->where(fn ($q) => $q->whereIn('category_id', $categoryIds)->orWhereHas('parent', fn ($parent) => $parent->whereIn('category_id', $categoryIds)))
            ->orderBy('name')->orderBy('variant_label')->get();
        $candidates = [];
        foreach ($steps as $index => $step) {
            $candidates[$index + 1] = $products->filter(fn (Product $product) => $this->fitsStep($product, $step, null, $pickup))->values();
        }
        // A dish must leave enough companions for every mandatory step that follows it.
        foreach ($steps as $index => $step) {
            if ($step->depends_on !== null && $step->required && isset($candidates[$step->depends_on]) && $step->depends_on < $index + 1) {
                $companions = $candidates[$index + 1];
                $candidates[$step->depends_on] = $candidates[$step->depends_on]->filter(fn (Product $dish) => $companions->filter(fn (Product $companion) => $dish->allowsCompanion($companion))->count() >= $step->minimum())->values();
            }
        }
        $available = $rule->available && $steps->isNotEmpty();
        $result = [];
        foreach ($steps as $index => $step) {
            $rank = $index + 1;
            $options = $candidates[$rank];
            $dependents = $steps->filter(fn (MenuRuleStep $other) => $other->depends_on === $rank);
            if ($step->required && $options->count() < $step->minimum()) {
                $available = false;
            }
            if ($options->isEmpty() && ! $step->required) {
                continue;
            }
            $result[] = ['step' => $step, 'rank' => $rank, 'options' => $options->map(function (Product $product) use ($dependents, $candidates) {
                $image = $product->image ?: $product->parent?->image;
                $description = trim((string) ($product->parent?->description ?: $product->description));
                // Ids of the products this dish allows in the steps that follow it.
                $allows = [];
                foreach ($dependents->keys() as $otherIndex) {
                    foreach ($candidates[$otherIndex + 1] as $companion) {
                        if ($product->allowsCompanion($companion)) {
                            $allows[] = $companion->id;
                        }
                    }
                }

                return ['id' => $product->id, 'name' => $product->displayName(), 'description' => $description !== '' && $description !== trim($product->displayName()) ? $description : null, 'supplement' => $product->menu_supplement, 'image_url' => $image ? Storage::disk('public')->url($image) : asset('images/product-placeholder.svg'), 'has_photo' => (bool) $image, 'veggie_logo' => $product->veggie || $product->parent?->veggie ? asset('images/veggie.svg') : null, 'allows' => $allows];
            })->values()->all()];
        }

        return ['available' => $available, 'steps' => $result];
    }

    /** @return array<int, array<string, mixed>> */
    public function options(): array
    {
        return Product::query()->with('parent')->where('available', true)->where('has_variants', false)->get()
            ->filter(fn (Product $p) => app(CatalogService::class)->productAvailable($p))
            ->map(function (Product $p) {
                $image = $p->image ?: $p->parent?->image;
                $description = trim((string) ($p->parent?->description ?: $p->description));
                $groupName = $p->parent_id ? $p->parent->name : $p->name;

                return ['group_id' => $p->parent_id ?? $p->id, 'group_name' => $groupName, 'group_description' => $description !== '' && $description !== trim($groupName) ? $description : null, 'variant_name' => $p->variant_label, 'prix_supplement' => $p->parent ? max(0, $p->price - $p->parent->price) : 0, 'group_image' => ($p->parent?->image ?: $image) ? Storage::disk('public')->url($p->parent?->image ?: $image) : asset('images/product-placeholder.svg'), 'id' => $p->id, 'name' => $p->displayName(), 'code' => $p->categoryCode(), 'price' => $p->price, 'sale_price' => app(PromotionService::class)->unitPrice($p)['price'], 'image_url' => $image ? Storage::disk('public')->url($image) : asset('images/product-placeholder.svg'), 'has_photo' => (bool) $image, 'veggie_logo' => $p->veggie || $p->parent?->veggie ? asset('images/veggie.svg') : null, 'side_ids' => $this->sides($p)];
            })->values()->all();
    }

    /** @return array<int, int> */
    public function sides(Product $product): array
    {
        if (! $product->requiresSide()) {
            return [];
        }

        return Product::query()->with('parent')->where('available', true)->where('has_variants', false)->get()->filter(fn (Product $side) => $product->acceptsSide($side) && app(CatalogService::class)->productAvailable($side))->pluck('id')->all();
    }

    /** @param array<string, int> $cart
     * @param  array<int, string>  $refused
     * @return array<string, mixed>|null
     */
    public function suggestion(array $cart, array $refused = []): ?array
    {
        // À la carte prices already lowered by a promotion: a formula is only proposed when it saves more.
        $promotions = app(PromotionService::class);
        $candidates = [];
        $mains = [];
        $sides = [];
        foreach ($cart as $key => $quantity) {
            try {
                if (str_starts_with($key, 'composed:')) {
                    $data = $this->decode($key);
                    if ($data['rule_id'] !== null) {
                        continue;
                    }
                    $line = $this->quote($key, $quantity);
                    $candidates['main'][] = ['key' => $key, 'keys' => [$key], 'selections' => $data['selections'], 'price' => $line['unit_price']];
                } elseif (str_starts_with($key, 'product:') && $quantity > 0) {
                    $product = Product::query()->find(substr($key, 8));
                    if ($product && app(CatalogService::class)->productAvailable($product)) {
                        if ($product->categoryCode() === 'main') {
                            $mains[$key] = $product;
                            if ($this->sides($product) === []) {
                                // No side to pair it with: the dish alone fills the "plat" of a formula.
                                $candidates['main'][] = ['key' => $key, 'keys' => [$key], 'selections' => ['main' => $product->id], 'price' => $promotions->unitPrice($product)['price']];
                            }
                        }
                        if ($product->categoryCode() === 'side') {
                            $sides[$key] = $product;
                        }
                    }
                    if ($product && app(CatalogService::class)->productAvailable($product) && in_array($product->categoryCode(), ['starter', 'chef_main', 'dessert', 'drink'], true)) {
                        $candidates[$product->categoryCode()][] = ['key' => $key, 'keys' => [$key], 'selections' => [$product->categoryCode() => $product->id], 'price' => $promotions->unitPrice($product)['price']];
                    }
                }
            } catch (ValidationException) {
                continue;
            }
        }
        foreach ($mains as $mainKey => $main) {
            foreach ($sides as $sideKey => $side) {
                if ($main->acceptsSide($side)) {
                    $candidates['main'][] = ['key' => $mainKey.'|'.$sideKey, 'keys' => [$mainKey, $sideKey], 'selections' => ['main' => $main->id, 'side' => $side->id], 'price' => $promotions->unitPrice($main)['price'] + $promotions->unitPrice($side)['price']];
                }
            }
        }
        $best = null;
        foreach (MenuRule::query()->where('available', true)->orderBy('id')->get() as $rule) {
            if (! $this->validCategories($rule->categories())) {
                continue;
            }
            $groups = [];
            foreach (explode(',', $rule->category_key) as $code) {
                if (empty($candidates[$code])) {
                    continue 2;
                }
                $group = $candidates[$code];
                usort($group, fn ($a, $b) => $b['price'] <=> $a['price'] ?: strcmp($a['key'], $b['key']));
                $groups[] = $group;
            }
            // Best-first search: at most one more candidate than remembered refusals.
            $queue = new \SplPriorityQueue;
            $start = array_fill(0, count($groups), 0);
            $priority = fn ($indices) => array_sum(array_map(fn ($group, $index) => $group[$index]['price'], $groups, $indices));
            $queue->insert($start, $priority($start));
            $seen = [implode(',', $start) => true];
            while (! $queue->isEmpty()) {
                $indices = $queue->extract();
                $selected = array_map(fn ($group, $index) => $group[$index], $groups, $indices);
                $sum = array_sum(array_column($selected, 'price'));
                if ($sum <= $rule->price) {
                    break;
                }
                $keys = array_merge(...array_column($selected, 'keys'));
                $signature = hash('sha256', json_encode([$keys, $rule->id, $rule->version, $sum, $rule->price], JSON_THROW_ON_ERROR));
                if (! in_array($signature, $refused, true)) {
                    $selections = array_merge(...array_column($selected, 'selections'));
                    $key = $this->key($selections, $rule->id);
                    $proposal = ['signature' => $signature, 'keys' => $keys, 'key' => $key, 'before' => $sum, 'after' => $rule->price, 'saving' => $sum - $rule->price, 'line' => $this->quote($key, 1)];
                    // Same saving: the formula that groups the most articles wins (Entrée + Plat + Dessert over Entrée + Plat).
                    if ($best === null || $proposal['saving'] > $best['saving'] || ($proposal['saving'] === $best['saving'] && count($keys) > count($best['keys']))) {
                        $best = $proposal;
                    }
                    break;
                }
                foreach ($indices as $axis => $index) {
                    $next = $indices;
                    $next[$axis]++;
                    $identity = implode(',', $next);
                    if (isset($groups[$axis][$index + 1]) && ! isset($seen[$identity])) {
                        $seen[$identity] = true;
                        $queue->insert($next, $priority($next));
                    }
                }
            }
        }

        return $best;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['cart' => 'Composition indisponible ou incomplète. Vérifiez les catégories et l’accompagnement obligatoire.']);
    }
}
