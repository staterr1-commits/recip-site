@extends('layouts.admin')
@section('title', 'Theme: '.$theme->title)
@section('content')
    <p><a href="{{ route('admin.themes.index') }}">&larr; Themes</a></p>
    <h1>{{ $theme->title }} <span class="tag">{{ $theme->status }}</span></h1>
    <p>{{ number_format($items->count()) }} recipe(s) in the theme · {{ number_format($visible) }} visible on the site now (publication gate).
        @if ($theme->isPublished() && $visible > 0) <a href="{{ $theme->url() }}">Open on the site</a>@endif</p>

    <div class="actions">
        <form method="post" action="{{ route('admin.themes.status', $theme->id) }}">@csrf
            @if ($theme->isPublished())
                <input type="hidden" name="status" value="draft"><button>Return to draft</button>
            @else
                <input type="hidden" name="status" value="published"><button>Publish theme</button>
            @endif
        </form>
        <form method="post" action="{{ route('admin.themes.destroy', $theme->id) }}">@csrf @method('DELETE')<button>Delete theme</button></form>
    </div>
    <p><small>Publishing the theme does not publish its recipes; draft recipes stay hidden.</small></p>

    <h2>Details</h2>
    <form method="post" action="{{ route('admin.themes.update', $theme->id) }}" class="box">
        @csrf @method('PUT')
        @include('admin.themes.fields', ['theme' => $theme])
        <p><button>Save</button></p>
    </form>

    <h2>Add recipes</h2>
    <form method="post" action="{{ route('admin.themes.recipes.add', $theme->id) }}" class="box">
        @csrf
        <label class="blk" for="t-ids">Catalog IDs (from the Catalog page), separated by spaces, commas or new lines</label>
        <textarea id="t-ids" name="ids" rows="3" required></textarea>
        <p><button>Add</button></p>
    </form>

    <h2>Recipes</h2>
    <table tabindex="0">
        <thead><tr><th>ID</th><th>Title</th><th>Collection</th><th>Status</th><th></th></tr></thead>
        <tbody>
            @forelse ($items as $r)
                <tr>
                    <td><a href="{{ route('admin.catalog.show', $r->id) }}">{{ $r->id }}</a></td>
                    <td>{{ $r->title }}</td>
                    <td>{{ $r->collection }}</td>
                    <td><span class="tag">{{ $r->status }}</span></td>
                    <td><form method="post" action="{{ route('admin.themes.recipes.remove', [$theme->id, $r->id]) }}">@csrf @method('DELETE')<button>Remove</button></form></td>
                </tr>
            @empty
                <tr><td colspan="5">No recipes yet.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
