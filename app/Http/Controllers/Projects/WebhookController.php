<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Webhooks\ConnectSlack;
use App\Actions\Webhooks\CreateWebhook;
use App\Actions\Webhooks\DeleteWebhook;
use App\Audit\Actor;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\Team;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WebhookController extends Controller
{
    public function index(string $currentTeam, string $project): Response
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        return Inertia::render('projects/webhooks', [
            'project' => (new ProjectResource($project))->resolve(),
            'webhooks' => Webhook::where('project_id', $project->id)->orderByDesc('created_at')->get()
                ->map(fn (Webhook $webhook) => [
                    'id' => $webhook->id,
                    'type' => $webhook->isSlack() ? 'slack' : 'generic',
                    // The Slack address is a credential: only its channel name is shown.
                    'url' => $webhook->url,
                    'channel' => $webhook->channel,
                    'label' => $webhook->label(),
                    'events' => $webhook->events,
                    // shortcut: the newest 20 attempts per webhook; add paging if people need older ones (kept 30 days).
                    'deliveries' => WebhookDelivery::where('webhook_id', $webhook->id)->orderByDesc('attempted_at')->limit(20)->get()
                        ->map(fn (WebhookDelivery $delivery) => [
                            'id' => $delivery->id,
                            'action' => $delivery->action,
                            'attempt' => $delivery->attempt,
                            'succeeded' => $delivery->succeeded,
                            'response_status' => $delivery->response_status,
                            'error' => $delivery->error,
                            'duration_ms' => $delivery->duration_ms,
                            'attempted_at' => $delivery->attempted_at->toIso8601ZuluString(),
                        ]),
                ])
                ->values(),
            'events' => Webhook::EVENTS,
        ]);
    }

    public function store(Request $request, string $currentTeam, string $project, CreateWebhook $createWebhook, ConnectSlack $connectSlack): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        if ($request->input('type') === 'slack') {
            $data = $request->validate([
                'slack_url' => ['required', 'string', 'max:500', 'regex:'.ConnectSlack::URL_PATTERN],
                'channel' => ['required', 'string', 'max:80', 'regex:/^#?[\pL\pN._-]+$/u'],
                'events' => ['required', 'array', 'min:1'],
                'events.*' => [Rule::in(Webhook::EVENTS)],
            ], ['slack_url.regex' => __('Use a Slack incoming webhook address (https://hooks.slack.com/services/…).')]);

            $connectSlack->handle($project, $data['slack_url'], $data['channel'], array_values($data['events']), Actor::user($request->user()));

            Inertia::flash('toast', ['type' => 'success', 'message' => __('Slack channel connected.')]);

            return back();
        }

        $data = $request->validate([
            'url' => ['required', 'url:https,http', 'max:2000', $this->publicUrl(...)],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => [Rule::in(Webhook::EVENTS)],
        ]);

        [, $secret] = $createWebhook->handle($project, $data['url'], array_values($data['events']), Actor::user($request->user()));

        // Flashed for one response only, like a new API token.
        Inertia::flash('newSecret', $secret);

        return back();
    }

    public function destroy(Request $request, string $currentTeam, string $project, string $webhook, DeleteWebhook $deleteWebhook): RedirectResponse
    {
        $project = $this->project($currentTeam, $project);
        Gate::authorize('update', $project);

        $deleteWebhook->handle($project, Webhook::where('project_id', $project->id)->where('_id', $webhook)->firstOrFail(), Actor::user($request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Webhook deleted.')]);

        return back();
    }

    /**
     * Outside local development, only HTTPS to public addresses: the server must not be pointed at itself or
     * at the private network.
     */
    private function publicUrl(string $attribute, mixed $value, Closure $fail): void
    {
        if (app()->isLocal()) {
            return;
        }

        $host = (string) parse_url((string) $value, PHP_URL_HOST);
        // shortcut: checked when saved, not at each delivery, so DNS that changes later is not caught.
        $ips = gethostbynamel($host) ?: [];
        $public = $ips !== [] && collect($ips)->every(fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);

        if (parse_url((string) $value, PHP_URL_SCHEME) !== 'https' || ! $public) {
            $fail(__('Use an https:// address that is reachable from the internet.'));
        }
    }

    private function project(string $teamSlug, string $slug): Project
    {
        return Team::where('slug', $teamSlug)->firstOrFail()->projects()->where('slug', $slug)->firstOrFail();
    }
}
