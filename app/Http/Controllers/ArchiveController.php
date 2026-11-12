<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\MenuRule;
use App\Services\AdminOperations;
use App\Services\CatalogService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Archived products, offers and formulas: listed together, then reopened in their usual
 * edit form so the admin can adjust them before putting them back on sale.
 */
class ArchiveController extends Controller
{
    public function index(AdminOperations $operations): View
    {
        return view('restaurant.admin.archives', $operations->archive());
    }

    public function show(string $kind, int $item, AdminOperations $operations, CatalogService $catalog): View|RedirectResponse
    {
        if ($kind === 'formula') {
            $rule = MenuRule::withTrashed()->findOrFail($item);
            if (! $rule->trashed()) {
                return redirect()->route('admin.menu-rules.edit', $rule)->with('success', 'Cette formule n’est plus archivée.');
            }

            return view('restaurant.admin.menu-rule', ['rule' => $rule, 'archived' => true]);
        }
        $entry = $catalog->model($kind)::query()->withTrashed()->findOrFail($item);
        abort_if($entry->getAttribute('parent_id') !== null, 404);
        if (! $entry->trashed()) {
            return redirect()->route('admin.catalog.edit', [$kind, $entry->id])->with('success', 'Cet article n’est plus archivé.');
        }

        return view('restaurant.admin.item', ['kind' => $kind, 'item' => $entry, 'archived' => true, 'categories' => Category::query()->orderBy('position')->get(), 'products' => $operations->compositionProducts($kind)->get(), 'composition' => $operations->composition($kind, $item)]);
    }

    public function restore(Request $request, string $kind, int $item, AdminOperations $operations): RedirectResponse
    {
        if ($kind === 'formula') {
            $rule = $operations->saveRule($request, $item, restore: true);

            return redirect()->route('admin.menu-rules')->with('success', 'Formule « '.$rule->label().' » restaurée. Vérifiez qu’elle est active et visible si elle doit être proposée.');
        }
        $entry = $operations->saveItem($request, $kind, $item, restore: true);

        return redirect()->route('admin.card')->with('success', ($kind === 'offer' ? 'Offre « ' : 'Plat « ').$entry->name.' » restauré'.($kind === 'offer' ? 'e' : '').' et de retour sur la carte.');
    }
}
