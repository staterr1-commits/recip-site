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
        <div class="rounded-lg border border-green-200 bg-green-50 p-4 text-green-800" role="status">{{ session('status') }}</div>
    @endif

    <form action="{{ route('contact.store') }}" method="POST" class="mt-6 space-y-5 rounded-xl border border-stone-200 bg-white p-6 shadow-sm" novalidate>
        @csrf
        <div class="hidden" aria-hidden="true">
            <label for="website">Website</label>
            <input id="website" type="text" name="website" tabindex="-1" autocomplete="off">
        </div>

        @foreach ([
            ['name', 'Your name', 'text', 'name', true],
            ['email', 'E-mail address', 'email', 'email', true],
            ['subject', 'Subject (optional)', 'text', 'off', false],
        ] as [$field, $label, $type, $autocomplete, $required])
            <div>
                <label for="{{ $field }}" class="block text-sm font-medium text-stone-800">{{ $label }}</label>
                <input id="{{ $field }}" name="{{ $field }}" type="{{ $type }}" value="{{ old($field) }}" autocomplete="{{ $autocomplete }}" @if ($required) required @endif
                       @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror
                       class="mt-1 block w-full rounded-lg border border-stone-300 px-3 py-2 focus:border-orange-500 focus:outline-none focus:ring-2 focus:ring-orange-200">
                @error($field)
                    <p id="{{ $field }}-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>
                @enderror
            </div>
        @endforeach

        <div>
            <label for="message" class="block text-sm font-medium text-stone-800">Message</label>
            <textarea id="message" name="message" rows="6" required
                      @error('message') aria-invalid="true" aria-describedby="message-error" @enderror
                      class="mt-1 block w-full rounded-lg border border-stone-300 px-3 py-2 focus:border-orange-500 focus:outline-none focus:ring-2 focus:ring-orange-200">{{ old('message') }}</textarea>
            @error('message')
                <p id="message-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>
            @enderror
        </div>

        <p class="text-sm text-stone-500">We use your details only to reply to you. See our <a href="{{ route('privacy') }}">Privacy Policy</a>.</p>

        <button type="submit" class="rounded-lg bg-orange-600 px-5 py-2.5 font-semibold text-white no-underline hover:bg-orange-700">Send message</button>
    </form>
@endsection
