<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\MenuCategory;
use App\Models\MenuRule;
use App\Models\MenuType;
use App\Models\Product;
use App\Services\AdminOperations;
use App\Services\CatalogService;
use App\Services\DynamicMenuService;
use App\Services\MenuCategoryService;
use App\Services\MenuTypeService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DynamicMenuController extends Controller
{
    /**
     * The "Menus" tab: one large tile per menu category, then the formulas of the chosen one (?categorie=…).
     * Formulas without a category appear directly in the tab, next to the tiles.
     * When no formula has a category yet, the formulas are listed directly, as before.
     */
    public function index(Request $request): View|RedirectResponse
    {
        $menuCategories = app(MenuCategoryService::class);
        $rules = MenuRule::query()->with('menuSteps.category')->where('available', true)->where('visible', true)->orderBy('position')->orderBy('id')->get();
        $groups = $menuCategories->groups($rules);
        // Tiles only make sense once the manager has sorted formulas into categories.
        $tiles = $groups->contains(fn (array $group) => $group['category'] !== null);
        $chosen = $request->query('categorie');
        $group = $tiles && is_string($chosen) && $chosen !== MenuCategory::OTHERS_KEY ? $groups->firstWhere('key', $chosen) : null;
        if ($tiles && $chosen !== null && $group === null) {
            // Emptied or deleted category (old link): back to the tiles.
            return redirect()->route('menus.index');
        }

        // Menus made of steps whose mandatory steps ran out of choices stay listed, but cannot be opened.
        $menus = app(DynamicMenuService::class);
        $unavailable = $rules->filter(fn (MenuRule $rule) => $rule->uses_steps && ! $menus->stepChoices($rule)['available'])->modelKeys();

        return view('restaurant.formulas', [
            'unavailable' => $unavailable,
            'rules' => $group ? $group['rules'] : $rules,
            'groups' => $tiles && ! $group ? $groups->filter(fn (array $entry) => $entry['category'] !== null)->values() : collect(),
            // Formulas without a category, shown as tiles of their own next to the categories.
            'direct' => $tiles && ! $group ? ($groups->firstWhere('key', MenuCategory::OTHERS_KEY)['rules'] ?? collect()) : collect(),
            'group' => $group,
            'categories' => Category::query()->orderBy('position')->get(),
        ]);
    }

    public function show(MenuRule $rule, DynamicMenuService $menus): View|RedirectResponse
    {
        if ($rule->uses_steps) {
            abort_unless($rule->available, 404);
            $choices = $menus->stepChoices($rule);
            if (! $choices['available']) {
                return redirect()->route('menus.index')->withErrors(['cart' => '« '.$rule->label().' » est momentanément indisponible : un de ses choix obligatoires n’est plus proposé.']);
            }

            return view('restaurant.step-menu', ['rule' => $rule, 'steps' => $choices['steps'], 'categories' => Category::query()->orderBy('position')->get()]);
        }
        abort_unless($rule->available && $menus->validCategories($rule->categories()), 404);

        return $this->selectionPage($menus, $rule);
    }

    public function builder(Request $request, DynamicMenuService $menus): View|RedirectResponse
    {
        $request->validate(['product' => 'nullable|integer|exists:products,id']);
        if (! $request->filled('product')) {
            return redirect()->route('menus.index');
        }
        $product = Product::query()->findOrFail($request->integer('product'));
        abort_unless($product->requiresSide() && app(CatalogService::class)->productAvailable($product), 404);

        return $this->selectionPage($menus, null, $product);
    }

    private function selectionPage(DynamicMenuService $menus, ?MenuRule $rule, ?Product $product = null): View
    {
        $steps = $rule ? $rule->steps() : ['side'];
        $options = array_values(array_filter($menus->options(), fn ($option) => in_array($option['code'], $steps, true) && (! $product || in_array($option['id'], $menus->sides($product), true))));

        return view('restaurant.builder', ['options' => $options, 'rule' => $rule, 'product' => $product, 'steps' => $steps, 'categories' => Category::query()->orderBy('position')->get()]);
    }

    public function add(Request $request, DynamicMenuService $menus): RedirectResponse
    {
        if ($request->boolean('menu_steps')) {
            // Menu made of steps: the products chosen at each step, checked and priced by the service.
            $data = $request->validate(['rule_id' => 'required|integer|min:1', 'steps' => 'nullable|array|max:20', 'steps.*' => 'array|max:20', 'steps.*.*' => 'integer|min:1']);
            $steps = [];
            foreach ($data['steps'] ?? [] as $stepId => $ids) {
                $steps[(int) $stepId] = array_map('intval', $ids);
            }
            $key = $menus->stepKey((int) $data['rule_id'], $steps);
        } else {
            $data = $request->validate(['rule_id' => 'nullable|integer|min:1', 'selections' => 'required|array:starter,main,chef_main,side,dessert,drink', 'selections.*' => 'nullable|integer|min:1']);
            $key = $menus->key(array_map('intval', array_filter($data['selections'], fn ($id) => $id !== null)), isset($data['rule_id']) ? (int) $data['rule_id'] : null);
        }
        $menus->quote($key, 1);
        $cart = $request->session()->get('cart', []);
        abort_if(count($cart) >= 50, 422, 'Le panier contient trop de références.');
        $cart[$key] = 1;
        $this->saveCart($request, $cart);

        return redirect()->route('cart')->with('success', 'Votre composition a été ajoutée.');
    }

    public function proposal(Request $request, DynamicMenuService $menus): RedirectResponse
    {
        $data = $request->validate(['signature' => 'required|string|size:64', 'revision' => 'required|string|size:64', 'action' => 'required|in:accept,decline']);
        $cart = $request->session()->get('cart', []);
        $refused = $request->session()->get('menu_refused', []);
        if ($data['action'] === 'decline') {
            $request->session()->put('menu_refused', array_slice(array_unique([...$refused, $data['signature']]), -100));

            return back();
        }
        $proposal = $menus->suggestion($cart, $refused);
        if ($data['revision'] !== self::revision($cart) || ! $proposal || $proposal['signature'] !== $data['signature']) {
            return back()->withErrors(['cart' => 'Le panier ou le tarif a changé. Vérifiez la nouvelle proposition.']);
        }
        foreach ($proposal['keys'] as $key) {
            if (--$cart[$key] === 0) {
                unset($cart[$key]);
            }
        }
        $cart[$proposal['key']] = 1;
        $this->saveCart($request, $cart);

        return back()->with('success', 'Vos produits ont été regroupés en menu.');
    }

    /** @param array<string, int> $cart */
    public static function revision(array $cart): string
    {
        return hash('sha256', json_encode($cart, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, int> $cart */
    private function saveCart(Request $request, array $cart): void
    {
        $request->session()->put('cart', $cart);
        $request->session()->put('checkout_key', (string) Str::uuid());
    }

    public function admin(MenuCategoryService $menuCategories): View
    {
        $rules = MenuRule::query()->orderBy('position')->orderBy('id')->get();
        $byCategory = $rules->groupBy(fn (MenuRule $rule) => (int) $rule->menu_category_id);

        return view('restaurant.admin.menu-rules', ['rules' => $rules, 'menuCategories' => $menuCategories->ordered(), 'byCategory' => $byCategory, 'menuTypes' => app(MenuTypeService::class)->ordered()]);
    }

    /** Creates a menu type with its categories ("Menu étudiant" → Plat étudiant…), or renames one. */
    public function saveType(Request $request, MenuTypeService $types, ?int $type = null): RedirectResponse
    {
        $entry = $types->save($request, $type);

        return redirect()->to(route('admin.menu-rules').'#types-de-menus')->with('success', $type ? 'Type de menu « '.$entry->name.' » renommé.' : 'Type de menu « '.$entry->name.' » créé avec ses catégories. Ajoutez-y vos articles depuis la carte, puis créez sa formule.');
    }

    public function deleteType(MenuTypeService $types, int $type): RedirectResponse
    {
        $name = MenuType::query()->findOrFail($type)->name;
        $types->delete($type);

        return redirect()->to(route('admin.menu-rules').'#types-de-menus')->with('success', 'Type de menu « '.$name.' » supprimé. Ses catégories et ses formules sont conservées.');
    }

    /** "?categorie=ID" preselects a category (link "Ajouter une formule" of a category on the formulas page). */
    public function editRule(Request $request, ?int $rule = null): View
    {
        $entry = $rule ? MenuRule::query()->findOrFail($rule) : new MenuRule;
        if (! $entry->exists) {
            // A new formula goes in the requested category, or else in the first one.
            $entry->menu_category_id = MenuCategory::query()->whereKey($request->integer('categorie'))->value('id') ?? MenuCategory::query()->orderBy('position')->orderBy('id')->value('id');
        }

        return view('restaurant.admin.menu-rule', ['rule' => $entry]);
    }

    /** Name, photo, position and deletion of a menu category, on a page of its own. */
    public function editCategory(MenuCategoryService $menuCategories, int $category): View
    {
        $ordered = $menuCategories->ordered();
        $entry = $ordered->firstWhere('id', $category) ?? abort(404);

        return view('restaurant.admin.menu-category', [
            'menuCategory' => $entry,
            'rank' => (int) $ordered->search(fn (MenuCategory $item) => $item->is($entry)),
            'count' => $ordered->count(),
            'ruleCount' => MenuRule::query()->where('menu_category_id', $entry->id)->count(),
        ]);
    }

    public function saveCategory(Request $request, MenuCategoryService $menuCategories, int $category): RedirectResponse
    {
        $entry = $menuCategories->save($request, $category);

        return redirect()->to(route('admin.menu-rules').'#categorie-'.$entry->id)->with('success', 'Catégorie « '.$entry->name.' » enregistrée.');
    }

    public function moveCategory(Request $request, MenuCategoryService $menuCategories, int $category): RedirectResponse
    {
        $direction = $request->validate(['direction' => 'required|in:up,down'])['direction'];
        $menuCategories->move($category, $direction === 'up' ? -1 : 1);

        return redirect()->to(route('admin.menu-rules').'#categorie-'.$category)->with('success', 'Ordre des catégories mis à jour.');
    }

    public function deleteCategory(Request $request, MenuCategoryService $menuCategories, int $category): RedirectResponse
    {
        $name = MenuCategory::query()->findOrFail($category)->name;
        $moved = $menuCategories->delete($category, $request->boolean('confirmed'));

        return redirect()->route('admin.menu-rules')->with('success', 'Catégorie « '.$name.' » supprimée.'.($moved > 0 ? ' Ses formules apparaissent maintenant directement dans l’onglet Menus.' : ''));
    }

    public function saveRule(Request $request, ?int $rule = null): RedirectResponse
    {
        app(AdminOperations::class)->saveRule($request, $rule);

        return redirect()->route('admin.menu-rules')->with('success', 'Formule enregistrée.');
    }

    public function archiveRule(int $rule): RedirectResponse
    {
        app(AdminOperations::class)->archiveRule($rule);

        return redirect()->route('admin.menu-rules')->with('success', 'Formule archivée. Les anciennes commandes sont conservées ; vous pouvez la restaurer depuis les archives.');
    }
}
