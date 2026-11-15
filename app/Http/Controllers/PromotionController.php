<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Services\AdminOperations;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Back-office: the "Offres promotionnelles" tab next to the grouped offers. */
class PromotionController extends Controller
{
    public function edit(?int $promotion = null): View
    {
        return view('restaurant.admin.promotion', [
            'promotion' => $promotion ? Promotion::query()->findOrFail($promotion) : new Promotion,
            'categories' => Category::query()->orderBy('position')->orderBy('id')->get(),
            'products' => Product::query()->whereNull('parent_id')->where('offer_only', false)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function save(Request $request, ?int $promotion = null): RedirectResponse
    {
        app(AdminOperations::class)->savePromotion($request, $promotion);

        return redirect()->to(route('admin.card', ['offres' => 'promotions']).'#offres')->with('success', 'Offre promotionnelle enregistrée.');
    }

    public function delete(int $promotion): RedirectResponse
    {
        app(AdminOperations::class)->deletePromotion($promotion);

        return redirect()->to(route('admin.card', ['offres' => 'promotions']).'#offres')->with('success', 'Offre promotionnelle supprimée. Les commandes passées gardent leur remise.');
    }
}
