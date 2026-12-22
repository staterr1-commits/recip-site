<form action="{{ $action ?? route('search') }}" method="GET" role="search" class="mf-searchbar">
    <label for="{{ $id ?? 'q' }}" class="sr-only">Search recipes</label>
    <svg class="mf-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
    <input id="{{ $id ?? 'q' }}" name="q" type="search" value="{{ $q ?? '' }}" maxlength="100" placeholder="{{ $placeholder ?? 'Search by dish or ingredient…' }}">
    @foreach (($keep ?? []) as $name => $value)
        @if ($value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endif
    @endforeach
    <button type="submit" class="mf-btn">Search</button>
</form>
