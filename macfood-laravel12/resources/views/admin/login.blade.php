@extends('layouts.admin')
@section('title', 'Sign in')
@section('content')
    <h1>Sign in</h1>
    @if (\App\Http\Controllers\Admin\GoogleAuthController::configured())
        <p><a class="button" href="{{ route('admin.google') }}">Sign in with Google</a></p>
        @error('google')<p role="alert">{{ $message }}</p>@enderror
        <p>Or with email and password:</p>
    @endif
    <form method="post" action="{{ route('admin.login.attempt') }}" class="box" style="max-width:360px">
        @csrf
        <p><label>Email<br><input type="email" name="email" value="{{ old('email') }}" required autocomplete="username"></label></p>
        <p><label>Password<br><input type="password" name="password" required autocomplete="current-password"></label></p>
        <button>Sign in</button>
    </form>
@endsection
