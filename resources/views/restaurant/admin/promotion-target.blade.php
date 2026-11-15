{{-- Target picker: all dishes, one category or one dish ("same" = the dishes bought). --}}
<div class="promotion-target-pick" data-target-pick>
    <label>{{ $label }}<select name="{{ $prefix === 'target' ? 'target_type' : 'reward_target_type' }}" data-target-kind>
        @if($same)<option value="same" @selected($kind === 'same')>Les mêmes articles</option>@endif
        @foreach(\App\Models\Promotion::TARGETS as $value => $text)<option value="{{ $value }}" @selected($kind === $value)>{{ $text }}</option>@endforeach
    </select></label>
    <label data-target-for="category">Catégorie<select name="{{ $prefix }}_category_id"><option value="">Choisir…</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected((string) old($prefix.'_category_id', $kind === 'category' ? $id : null) === (string) $category->id)>{{ $category->name }}</option>@endforeach</select></label>
    <label data-target-for="product">Plat<select name="{{ $prefix }}_product_id"><option value="">Choisir…</option>@foreach($products as $product)<option value="{{ $product->id }}" @selected((string) old($prefix.'_product_id', $kind === 'product' ? $id : null) === (string) $product->id)>{{ $product->name }}</option>@endforeach</select></label>
</div>
