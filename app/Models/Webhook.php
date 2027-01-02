<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * An HTTPS endpoint told about a project's audit events, or a Slack channel (`type` = slack). See
 * docs/architecture/backend.md#webhooks.
 *
 * @property string $id
 * @property string $project_id
 * @property string|null $type null for a generic webhook, `slack` for a Slack channel
 * @property string|null $url the generic webhook's address; null for Slack
 * @property string|null $channel the Slack channel's name, for display
 * @property string $secret encrypted at rest; the signing key, or the Slack incoming webhook address
 * @property list<string> $events action prefixes: translation, key, import, project
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'type', 'url', 'channel', 'secret', 'events'])]
#[Hidden(['secret'])]
class Webhook extends Model
{
    public const EVENTS = ['translation', 'key', 'import', 'project'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted'];
    }

    public function isSlack(): bool
    {
        return $this->type === 'slack';
    }

    /** What people and the audit log see: never the Slack address, which is a credential. */
    public function label(): string
    {
        return $this->isSlack() ? "Slack {$this->channel}" : (string) $this->url;
    }

    public function wants(string $action): bool
    {
        return in_array(strstr($action, '.', true) ?: $action, $this->events, true);
    }
}
