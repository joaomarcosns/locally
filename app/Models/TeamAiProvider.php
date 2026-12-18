<?php

namespace App\Models;

use App\Enums\AiProvider;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Support\Carbon;
use MongoDB\Laravel\Eloquent\Model;

/**
 * One AI service a team configured. The key is encrypted with the app key and never sent to the browser.
 *
 * @property string $id
 * @property string $team_id
 * @property AiProvider $provider
 * @property string|null $secret
 * @property string|null $base_url
 * @property string $model
 * @property bool $active
 * @property int $version
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['team_id', 'provider', 'secret', 'base_url', 'model', 'active', 'version', 'updated_by'])]
#[Hidden(['secret'])]
class TeamAiProvider extends Model
{
    protected $table = 'team_ai_providers';

    protected function casts(): array
    {
        return [
            'provider' => AiProvider::class,
            'secret' => 'encrypted',
            'active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** The provider the team uses for suggestions, or null when it has none. */
    public static function activeFor(string $teamId): ?self
    {
        return self::where('team_id', $teamId)->where('active', true)->first();
    }

    /** The last characters of the key, so people can tell keys apart without seeing them. */
    public function keyHint(): ?string
    {
        return $this->secret ? '…'.substr($this->secret, -4) : null;
    }
}
