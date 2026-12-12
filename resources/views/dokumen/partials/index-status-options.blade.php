<option value="">Semua status</option>
@foreach($statusOptions as $value => [$label, $count])
    <option value="{{ $value }}" @selected($status === $value)>{{ $label }} ({{ $count }})</option>
@endforeach
