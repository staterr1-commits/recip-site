@extends('layouts.admin')
@section('title', 'Themes')
@section('content')
    <h1>Themed collections</h1>
    <p>A theme is a list of recipes. Publishing a theme publishes no recipe: on the site a theme is shown only while at least one of its recipes passes the publication gate.</p>
    <table tabindex="0">
        <thead><tr><th>Title</th><th>Slug</th><th>Status</th><th>Recipes</th><th>Position</th></tr></thead>
        <tbody>
            @forelse ($themes as $theme)
                <tr>
                    <td><a href="{{ route('admin.themes.show', $theme->id) }}">{{ $theme->title }}</a></td>
                    <td>{{ $theme->slug }}</td>
                    <td><span class="tag">{{ $theme->status }}</span></td>
                    <td>{{ number_format($theme->recipes_count) }}</td>
                    <td>{{ $theme->position }}</td>
                </tr>
            @empty
                <tr><td colspan="5">No themes yet.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>New theme</h2>
    <form method="post" action="{{ route('admin.themes.store') }}" class="box">
        @csrf
        @include('admin.themes.fields', ['theme' => null])
        <p><button>Create draft</button></p>
    </form>
@endsection
