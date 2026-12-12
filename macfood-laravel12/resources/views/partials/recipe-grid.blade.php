@if ($recipes->isEmpty())
    <p class="rounded-lg border border-dashed border-stone-300 bg-white p-8 text-center text-stone-500">No recipes found.</p>
@else
    <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        @foreach ($recipes as $recipe)
            <x-recipe-card :recipe="$recipe" />
        @endforeach
    </div>
    <div class="mt-10">
        {{ $recipes->onEachSide(1)->links() }}
    </div>
@endif
