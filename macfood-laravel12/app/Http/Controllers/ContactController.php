<?php

namespace App\Http\Controllers;

use App\Models\ContactMessage;
use App\Support\Contact\ContactNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ContactController extends Controller
{
    public function show(): View
    {
        return view('pages.contact', ['contactEmail' => config('macfood.contact_email')]);
    }

    public function store(Request $request, ContactNotifier $notifier): RedirectResponse
    {
        // Honeypot: real visitors never fill this hidden field.
        if ($request->filled('website')) {
            return redirect()->route('contact')->with('status', 'Thank you! Your message has been sent.');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        // Stored first, so a mail failure never loses the message.
        $notifier->send(ContactMessage::create($data));

        return redirect()->route('contact')->with('status', 'Thank you! Your message has been sent.');
    }
}
