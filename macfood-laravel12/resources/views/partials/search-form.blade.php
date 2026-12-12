<form action="{{ $action ?? route('search') }}" method="GET" role="search" class="flex w-full max-w-xl gap-2">
    <label for="q" class="sr-only">Search recipes</label>
    <input id="q" name="q" type="search" value="{{ $q ?? '' }}" maxlength="100"
           placeholder="Search by dish or ingredient…"
           class="flex-1 rounded-lg border border-stone-300 bg-white px-4 py-2.5 text-stone-900 placeholder-stone-400 focus:border-orange-500 focus:outline-none focus:ring-2 focus:ring-orange-200">
    @foreach (($keep ?? []) as $name => $value)
        @if ($value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endif
    @endforeach
    <button type="submit" class="rounded-lg bg-orange-600 px-5 py-2.5 font-semibold text-white hover:bg-orange-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-orange-300">Search</button>
</form>
