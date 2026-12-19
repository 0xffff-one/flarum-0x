<?php

namespace Flarum0x\Security;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\RegistrationToken;
use FoF\OAuth\Avatar\AvatarDownloader;
use Illuminate\Support\Arr;
use RuntimeException;

final class AvatarServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $app = $this->container;
        $app->extend(SettingsRepositoryInterface::class, fn ($settings) => new AvatarSettings($settings));
        // Keep this binding even if OAuth is disabled while a job is pending.
        $app->bind(AvatarDownloader::class, DisabledAvatarDownloader::class);
        $events = $app->make('events');
        $hooks = ['eloquent.creating: '.RegistrationToken::class, 'eloquent.retrieved: '.RegistrationToken::class];
        $events->listen($hooks, static function (RegistrationToken $token): void {
            $token->user_attributes = Arr::except($token->user_attributes ?? [], [
                'avatar_url', 'avatar_url_2x', 'avatar_url_3x',
            ]);
        });
        $app->booted(static function () use ($app, $events, $hooks) {
            if ($app->make(SettingsRepositoryInterface::class)->get(AvatarSettings::KEY) !== '1'
                || !$app->make(AvatarDownloader::class) instanceof DisabledAvatarDownloader
                || !$events->hasListeners($hooks[0]) || !$events->hasListeners($hooks[1])) {
                throw new RuntimeException('Remote avatar import protection incomplete');
            }
        });
    }
}
