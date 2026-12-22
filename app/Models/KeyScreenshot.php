<?php

namespace App\Models;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A picture of where a key's text appears, for translators. The file lives on the screenshots disk (SCREENSHOTS_DISK),
 * private, and is served only through an authorized route. See docs/architecture/data-model.md#screenshots.
 *
 * @property string $id
 * @property string $project_id
 * @property string $key_id
 * @property string $path on the default disk
 * @property string $name the uploaded file name
 * @property string $mime
 * @property int $size bytes
 * @property string $uploaded_by user id
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'key_id', 'path', 'name', 'mime', 'size', 'uploaded_by'])]
class KeyScreenshot extends Model
{
    public const MAX_PER_KEY = 10;

    /** Kilobytes, as Laravel's max rule counts them. */
    public const MAX_KB = 5120;

    /** No SVG: it can carry scripts. */
    public const MIMES = ['png', 'jpg', 'jpeg', 'webp'];

    /** The private disk screenshots live on (filesystems.screenshots). */
    public static function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.screenshots'));
    }
}
