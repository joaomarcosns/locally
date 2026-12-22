<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A note on a key, for questions between translators and developers. See docs/architecture/data-model.md#comments.
 *
 * @property string $id
 * @property string $project_id
 * @property string $key_id
 * @property string $author_id
 * @property string $body
 * @property list<string> $mentions ids of the team members mentioned with @Name
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'key_id', 'author_id', 'body', 'mentions'])]
class KeyComment extends Model
{
    public const MAX_LENGTH = 2000;
}
