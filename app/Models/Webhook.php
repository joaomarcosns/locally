<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * An HTTPS endpoint told about a project's audit events. See docs/architecture/backend.md#webhooks.
 *
 * @property string $id
 * @property string $project_id
 * @property string $url
 * @property string $secret encrypted at rest; used to sign each delivery
 * @property list<string> $events action prefixes: translation, key, import, project
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'url', 'secret', 'events'])]
#[Hidden(['secret'])]
class Webhook extends Model
{
    public const EVENTS = ['translation', 'key', 'import', 'project'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted'];
    }

    public function wants(string $action): bool
    {
        return in_array(strstr($action, '.', true) ?: $action, $this->events, true);
    }
}
