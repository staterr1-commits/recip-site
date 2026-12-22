@extends('layouts.page')

@section('title', 'Contact')
@section('description', 'Contact '.config('app.name').' with questions, corrections or content concerns.')
@section('heading', 'Contact us')

@section('body')
    <p>Found an error in a recipe, have a question, or a concern about content on the Site? Send us a message and we will get back to you.</p>
    @if ($contactEmail)
        <p>You can also e-mail us at <a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a>.</p>
    @endif

    @if (session('status'))
        <div class="mf-alert" role="status">{{ session('status') }}</div>
    @endif

    <form action="{{ route('contact.store') }}" method="POST" class="mf-box mf-form" novalidate>
        @csrf
        <div hidden aria-hidden="true">
            <label for="website">Website</label>
            <input id="website" type="text" name="website" tabindex="-1" autocomplete="off">
        </div>

        @foreach ([
            ['name', 'Your name', 'text', 'name', true],
            ['email', 'E-mail address', 'email', 'email', true],
            ['subject', 'Subject (optional)', 'text', 'off', false],
        ] as [$field, $label, $type, $autocomplete, $required])
            <div>
                <label for="{{ $field }}" class="mf-label">{{ $label }}</label>
                <input id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" value="{{ old($field) }}" autocomplete="{{ $autocomplete }}" @if ($required) required @endif
                       @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror class="mf-input">
                @error($field)
                    <p id="{{ $field }}-error" class="mf-error">{{ $message }}</p>
                @enderror
            </div>
        @endforeach

        <div>
            <label for="message" class="mf-label">Message</label>
            <textarea id="message" name="message" rows="6" required
                      @error('message') aria-invalid="true" aria-describedby="message-error" @enderror class="mf-input">{{ old('message') }}</textarea>
            @error('message')
                <p id="message-error" class="mf-error">{{ $message }}</p>
            @enderror
        </div>

        <p class="mf-muted" style="font-size:14px">We use your details only to reply to you. See our <a href="{{ route('privacy') }}">Privacy Policy</a>.</p>

        <button type="submit" class="mf-btn">Send message</button>
    </form>
@endsection
