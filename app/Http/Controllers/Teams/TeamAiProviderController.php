<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Ai\RemoveAiProvider;
use App\Actions\Ai\SaveAiProvider;
use App\Audit\Actor;
use App\Enums\AiProvider;
use App\Exceptions\VersionConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\SaveAiProviderRequest;
use App\Models\Team;
use App\Models\TeamAiProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * The team's AI providers, used to suggest translations. Owners and admins manage them.
 */
class TeamAiProviderController extends Controller
{
    public function update(SaveAiProviderRequest $request, Team $team, AiProvider $provider, SaveAiProvider $save): RedirectResponse
    {
        Gate::authorize('update', $team);
        abort_unless(in_array($provider, AiProvider::offered(), true), 404);

        try {
            $save->handle(
                $team,
                $provider,
                $request->validated('key'),
                $request->validated('base_url'),
                $request->validated('model'),
                $request->boolean('active'),
                $request->validated('version'),
                Actor::user($request->user()),
            );
        } catch (VersionConflict) {
            throw ValidationException::withMessages([
                'version' => __('Someone else changed this provider while you were editing. Reload to see their changes.'),
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$provider->usesKey() ? 'key' : 'base_url' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':provider saved.', ['provider' => $provider->label()])]);

        return back();
    }

    public function destroy(Request $request, Team $team, AiProvider $provider, RemoveAiProvider $remove): RedirectResponse
    {
        Gate::authorize('update', $team);
        $saved = TeamAiProvider::where('team_id', $team->id)->where('provider', $provider->value)->firstOrFail();

        $remove->handle($saved, Actor::user($request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':provider removed.', ['provider' => $provider->label()])]);

        return back();
    }
}
