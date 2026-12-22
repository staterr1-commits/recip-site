@if ($recipes->isEmpty())
    <div class="mf-empty"><b>No recipes found.</b>Try another word or clear the filters.</div>
@else
    <ul class="mf-grid">
        @foreach ($recipes as $recipe)
            <li><x-recipe-card :recipe="$recipe" /></li>
        @endforeach
    </ul>
    {{ $recipes->onEachSide(1)->links() }}
@endif
