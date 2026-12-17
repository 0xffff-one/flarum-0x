<?php

declare(strict_types=1);

namespace Hikarilan\FlarumPasskeyLogin\Api\Handlers;

use Hikarilan\FlarumPasskeyLogin\Models\Passkey;

/**
 * Builds the same JSON:API shape the 1.x PasskeySerializer exposed, so the
 * unchanged frontend model keeps working on Flarum 2.x.
 */
trait PasskeyJson
{
    /**
     * @return array<string, mixed>
     */
    protected function passkeyResource(Passkey $passkey): array
    {
        return [
            'type' => 'passkeys',
            'id' => (string) $passkey->id,
            'attributes' => [
                'id' => $passkey->id,
                'user_id' => $passkey->user_id,
                'alias' => $passkey->alias,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_seen_at' => $passkey->last_seen_at?->toIso8601String(),
            ],
        ];
    }
}
