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
        $data = $request->validate(['review_digest' => ['required', 'boolean']]);
        $request->user()->forceFill(['review_digest' => $data['review_digest']])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('E-mail preferences saved.')]);

        return back();
    }

    /**
     * The one-click link in the digest e-mail (signed, no sign-in needed).
     */
    public function unsubscribe(User $user): View
    {
        $user->forceFill(['review_digest' => false])->save();

        return view('unsubscribed');
    }
}
