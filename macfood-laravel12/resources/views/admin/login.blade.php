@extends('layouts.admin')
@section('title', 'Sign in')
@section('content')
    <h1>Sign in</h1>
    <form method="post" action="{{ route('admin.login.attempt') }}" class="box" style="max-width:360px">
        @csrf
        <p><label>Email<br><input type="email" name="email" value="{{ old('email') }}" required autocomplete="username"></label></p>
        <p><label>Password<br><input type="password" name="password" required autocomplete="current-password"></label></p>
        <button>Sign in</button>
    </form>
@endsection
