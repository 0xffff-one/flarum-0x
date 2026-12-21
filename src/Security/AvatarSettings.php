<?php

namespace Flarum0x\Security;

use Flarum\Settings\SettingsRepositoryInterface;

final class AvatarSettings implements SettingsRepositoryInterface
{
    public const KEY = 'fof-oauth.disable_avatars';

    public function __construct(private SettingsRepositoryInterface $inner)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $key === self::KEY ? '1' : $this->inner->get($key, $default);
    }

    public function all(): array
    {
        return [self::KEY => '1'] + $this->inner->all();
    }

    public function set(string $key, mixed $value): void
    {
        $this->inner->set($key, $key === self::KEY ? '1' : $value);
    }

    public function delete(string $keyLike): void
    {
        $this->inner->delete($keyLike);
    }
}
