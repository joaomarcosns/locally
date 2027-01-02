<?php

namespace App\Support;

use App\Models\TranslationKey;
use App\Models\User;

/**
 * Live key presence over Laravel Reverb (Pusher protocol): one presence channel per key. Reverb trusts a
 * subscription only with a signature from this app, so the signature is the authorization.
 */
final class KeyPresence
{
    /**
     * What the browser needs to connect, or null when presence is off (no key or secret configured).
     *
     * @return array{key: string, host: string, port: int, scheme: string}|null
     */
    public static function config(): ?array
    {
        $key = config('services.reverb.key');

        if (blank($key) || blank(config('services.reverb.secret'))) {
            return null;
        }

        return [
            'key' => (string) $key,
            'host' => (string) config('services.reverb.host'),
            'port' => (int) config('services.reverb.port'),
            'scheme' => config('services.reverb.scheme') === 'https' ? 'https' : 'http',
        ];
    }

    public static function channel(TranslationKey $key): string
    {
        return "presence-project.{$key->project_id}.key.{$key->id}";
    }

    /**
     * The Pusher presence-channel signature for this connection, channel and member.
     *
     * @return array{channel: string, auth: string, channel_data: string}
     */
    public static function authorize(TranslationKey $key, User $user, string $socketId): array
    {
        $channel = self::channel($key);
        $data = json_encode(['user_id' => (string) $user->id, 'user_info' => ['name' => $user->name]], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', "$socketId:$channel:$data", (string) config('services.reverb.secret'));

        return ['channel' => $channel, 'auth' => config('services.reverb.key').':'.$signature, 'channel_data' => $data];
    }
}
