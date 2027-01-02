<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;

/**
 * Personal e-mail preferences. Like the rest of the profile, they are the person's own setting, not project
 * data, so they are not audited.
 */
class NotificationController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        // Each toggle sends only its own field, so saving one never touches the other.
        $data = $request->validate([
            'review_digest' => ['required_without:mention_emails', 'boolean'],
            'mention_emails' => ['required_without:review_digest', 'boolean'],
        ]);
        // Stored as real booleans: "missing means yes" only treats `false` as off.
        $request->user()->forceFill(array_map(fn ($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN), $data))->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('E-mail preferences saved.')]);

        return back();
    }

    /**
     * The one-click link in the digest e-mail (signed, no sign-in needed).
     */
    public function unsubscribe(User $user): View
    {
        $user->forceFill(['review_digest' => false])->save();

        return view('unsubscribed', ['message' => __('You will no longer get the daily review e-mail.')]);
    }

    /**
     * The one-click link in a mention e-mail. The signature covers the path, so it only ever turns off this
     * person's mention e-mails; opening it again changes nothing more. Mentions still show in the app.
     */
    public function unsubscribeMentions(User $user): View
    {
        $user->forceFill(['mention_emails' => false])->save();

        return view('unsubscribed', ['message' => __('You will no longer get e-mails when someone mentions you.')]);
    }
}
