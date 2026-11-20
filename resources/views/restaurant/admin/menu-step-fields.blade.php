{{-- One custom step: a category, what the customer does with it, how many articles. $index is the field index ("__INDEX__" in the template). --}}
@php($allCategories = $allCategories ?? \App\Models\Category::query()->orderBy('position')->orderBy('id')->get())
@php($choice = !empty($step['included']) ? 'included' : (($step['required'] ?? true) ? 'required' : 'optional'))
<div class="variant-fields" data-step-row>
    <input type="hidden" name="steps[{{ $index }}][id]" value="{{ $step['id'] ?? '' }}">
    <input type="hidden" name="steps[{{ $index }}][label]" value="{{ $step['label'] ?? '' }}">
    <strong>Étape <span data-step-number>{{ is_int($index) ? $index + 1 : '' }}</span></strong>
    <div class="two-fields">
        <label>Catégorie<select name="steps[{{ $index }}][category_id]" data-step-category required><option value="">Choisir…</option>@if($allCategories->where('menu_only', true)->isNotEmpty())<optgroup label="Réservées aux menus">@foreach($allCategories->where('menu_only', true) as $category)<option value="{{ $category->id }}" data-code="{{ $category->code }}" @selected((string) ($step['category_id'] ?? '') === (string) $category->id)>{{ $category->name }}</option>@endforeach</optgroup>@endif<optgroup label="Catégories de la carte">@foreach($allCategories->where('menu_only', false) as $category)<option value="{{ $category->id }}" data-code="{{ $category->code }}" @selected((string) ($step['category_id'] ?? '') === (string) $category->id)>{{ $category->name }}</option>@endforeach</optgroup></select></label>
        <label>Le client…<select name="steps[{{ $index }}][choice]" data-step-choice><option value="required" @selected($choice === 'required')>choisit (obligatoire)</option><option value="optional" @selected($choice === 'optional')>choisit s’il le souhaite</option><option value="included" @selected($choice === 'included')>reçoit tout, sans choisir</option></select></label>
    </div>
    <label data-step-count @if($choice === 'included') hidden @endif>Nombre d’articles à choisir<select name="steps[{{ $index }}][max_choices]">@foreach([1, 2, 3] as $count)<option value="{{ $count }}" @selected((int) ($step['max_choices'] ?? 1) === $count)>{{ $count === 1 ? '1 article' : 'jusqu’à '.$count.' articles' }}</option>@endforeach</select></label>
    <p class="muted" data-step-follows hidden></p>
    <div class="inline-form"><button type="button" class="button small secondary" data-step-up aria-label="Monter l’étape">↑</button><button type="button" class="button small secondary" data-step-down aria-label="Descendre l’étape">↓</button><button type="button" class="text-button" data-remove-step data-step-remove>Retirer</button></div>
</div>
