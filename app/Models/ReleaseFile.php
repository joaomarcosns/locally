<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use MongoDB\Laravel\Eloquent\Model;

/**
 * One language of a release, stored as the exact JSON the delivery link returns.
 *
 * @property string $id
 * @property string $release_id
 * @property string $project_id
 * @property string $locale
 * @property string $body
 */
#[Fillable(['release_id', 'project_id', 'locale', 'body'])]
class ReleaseFile extends Model
{
    public $timestamps = false;
}
