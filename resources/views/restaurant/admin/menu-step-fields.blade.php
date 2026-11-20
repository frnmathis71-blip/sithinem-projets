{{-- One step of a menu made of steps. $index is the field index ("__INDEX__" in the template), $step its values. --}}
@php($allCategories = $allCategories ?? \App\Models\Category::query()->orderBy('position')->orderBy('id')->get())
<fieldset class="variant-fields" data-step-row>
    <legend>Étape <span data-step-number>{{ is_int($index) ? $index + 1 : '' }}</span></legend>
    <input type="hidden" name="steps[{{ $index }}][id]" value="{{ $step['id'] ?? '' }}">
    <div class="two-fields">
        <label>Catégorie de produits<select name="steps[{{ $index }}][category_id]" data-step-input required><option value="">Choisir…</option>@if($allCategories->where('menu_only', true)->isNotEmpty())<optgroup label="Réservées aux menus">@foreach($allCategories->where('menu_only', true) as $category)<option value="{{ $category->id }}" @selected((string) ($step['category_id'] ?? '') === (string) $category->id)>{{ $category->name }}</option>@endforeach</optgroup>@endif<optgroup label="Catégories de la carte">@foreach($allCategories->where('menu_only', false) as $category)<option value="{{ $category->id }}" @selected((string) ($step['category_id'] ?? '') === (string) $category->id)>{{ $category->name }}</option>@endforeach</optgroup></select></label>
        <label>Titre affiché (facultatif)<input name="steps[{{ $index }}][label]" value="{{ $step['label'] ?? '' }}" maxlength="100" placeholder="Choisissez votre plat" data-step-input></label>
    </div>
    <div class="two-fields">
        <label>Étape<select name="steps[{{ $index }}][required]" data-step-input><option value="1" @selected($step['required'] ?? true)>Obligatoire</option><option value="0" @selected(!($step['required'] ?? true))>Facultative</option></select></label>
        <label>Choix<select name="steps[{{ $index }}][included]" data-step-input><option value="0">Au choix</option><option value="1" @selected(!empty($step['included']))>Inclus : tous les articles, sans choix</option></select></label>
        <label>Selon le plat choisi<select name="steps[{{ $index }}][depends_on]" data-step-input><option value="">Tous les produits de la catégorie</option>@foreach(range(1, 9) as $rank)<option value="{{ $rank }}" @selected((string) ($step['depends_on'] ?? '') === (string) $rank)>Seulement ceux autorisés par le plat de l’étape {{ $rank }}</option>@endforeach</select></label>
    </div>
    <div class="two-fields">
        <label>Nombre de choix minimum<input type="number" name="steps[{{ $index }}][min_choices]" min="1" max="10" value="{{ $step['min_choices'] ?? 1 }}" required data-step-input></label>
        <label>Nombre de choix maximum<input type="number" name="steps[{{ $index }}][max_choices]" min="1" max="10" value="{{ $step['max_choices'] ?? 1 }}" required data-step-input></label>
    </div>
    <div class="inline-form"><button type="button" class="button small secondary" data-step-up>↑ Monter</button><button type="button" class="text-button" data-remove-step>Retirer cette étape</button></div>
</fieldset>
