<?php

namespace App\Audit;

use App\Models\ApiToken;
use App\Models\User;

/**
 * Who performs an Action. Actions take one explicitly instead of reading auth().
 */
final readonly class Actor
{
    /**
     * @param  'user'|'api_token'|'system'  $type
     */
    public function __construct(
        public string $type,
        public ?string $id,
        public string $display,
    ) {}

    public static function user(User $user): self
    {
        return new self('user', $user->id, $user->name);
    }

    public static function token(ApiToken $token): self
    {
        return new self('api_token', $token->id, $token->name);
    }

    public static function system(): self
    {
        return new self('system', null, 'Locally');
    }

    /**
     * @return array{type: string, id: ?string, display: string}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'display' => $this->display];
    }
}
