<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * The last value a file brought in for one key, so the next import of that file can tell who changed what.
 * See docs/architecture/data-model.md#import_baselines.
 *
 * @property string $id
 * @property string $project_id
 * @property string|null $branch null on main: a file imported on a branch has its own baselines there
 * @property string $source the imported file's name
 * @property string $locale
 * @property string $key "namespace:key"
 * @property string $value
 * @property Carbon|null $updated_at
 */
#[Fillable(['project_id', 'branch', 'source', 'locale', 'key', 'value'])]
class ImportBaseline extends Model
{
    /**
     * Base value by "namespace:key" for one file of a project in one language, on one branch (null is main).
     *
     * @return array<string, string>
     */
    public static function valuesFor(string $projectId, string $source, string $locale, ?string $branch = null): array
    {
        $values = [];

        foreach (self::where('project_id', $projectId)->where('branch', $branch)->where('source', $source)->where('locale', $locale)->get(['key', 'value']) as $baseline) {
            $values[$baseline->key] = $baseline->value;
        }

        return $values;
    }

    public static function advance(string $projectId, string $source, string $locale, string $key, string $value, ?string $branch = null): void
    {
        self::where('project_id', $projectId)->where('branch', $branch)->where('source', $source)->where('locale', $locale)->where('key', $key)
            ->update(['value' => $value], ['upsert' => true]);
    }
}
