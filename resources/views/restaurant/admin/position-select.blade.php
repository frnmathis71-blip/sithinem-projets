{{-- Ranks shown as "1re position", "2e position"…: the others shift automatically on save. --}}
<label>{{ $positionLabel ?? 'Position' }}<select name="position">@for($rank = 0; $rank < $count; $rank++)<option value="{{ $rank }}" @selected($rank === $selected)>{{ \App\Support\DisplayOrder::label($rank, $count) }}</option>@endfor</select></label>
