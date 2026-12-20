<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Models\TeamInvitation;
use App\Support\ProjectProgress;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use MongoDB\BSON\Regex;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $email = strtolower($request->user()->email);

        $pendingInvitations = TeamInvitation::query()
            ->with(['inviter', 'team'])
            ->where('email', new Regex('^'.preg_quote($email).'$', 'i'))
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->latest()
            ->get()
            ->map(fn (TeamInvitation $invitation) => [
                'code' => $invitation->code,
                'inviterName' => $invitation->inviter->name,
                'team' => [
                    'name' => $invitation->team->name,
                    'slug' => $invitation->team->slug,
                ],
            ]);

        $team = $request->user()->currentTeam;
        $projects = $team ? $team->projects()->orderBy('updated_at', 'desc')->limit(6)->get() : collect();

        return Inertia::render('dashboard', [
            'pendingInvitations' => $pendingInvitations,
            'projects' => ProjectResource::collection($projects)->resolve(),
            'progress' => (object) ProjectProgress::for($projects),
            'canCreateProject' => $team && $request->user()->can('create', [Project::class, $team]),
        ]);
    }
}
