<?php

declare(strict_types=1);

namespace Flarum0x\Asset;

use Flarum\Extension\Event\Disabled;
use Flarum\Extension\Event\Enabled;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Flarum\Settings\Event\Saved;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Queue\Queue;
use Psr\Log\LoggerInterface;
use Throwable;

final class AssetSyncServiceProvider extends AbstractServiceProvider
{
    public function boot(EventDispatcher $events): void
    {
        $container = $this->container;

        $trigger = static function () use ($container): void {
            try {
                if (!self::enabled($container)) {
                    return;
                }
                $container->make(AssetSyncCoordinator::class)->triggerAsyncSync(
                    $container->make(Queue::class),
                    $container->make(CacheRepository::class)
                );
            } catch (Throwable $e) {
                $container->make(LoggerInterface::class)->error('Could not dispatch asynchronous asset sync.', ['exception' => $e]);
            }
        };

        // ClearingCache is intentionally excluded: CacheClearCommand::clear() runs warmAssets() synchronously after ClearingCache,
        // so enqueueing a background publisher here would race with its direct remote commits.
        $events->listen([Enabled::class, Disabled::class], $trigger);

        $events->listen(Saved::class, static function () use ($container, $trigger): void {
            try {
                if (!self::enabled($container)) {
                    return;
                }
                $settings = $container->make(SettingsRepositoryInterface::class);
                foreach (['admin', 'forum', 'common'] as $name) {
                    if ($settings->get('assets_dirty.' . $name)) {
                        $trigger();
                        return;
                    }
                }
            } catch (Throwable $e) {
                $container->make(LoggerInterface::class)->error('Could not dispatch asynchronous asset sync.', ['exception' => $e]);
            }
        });
    }

    private static function enabled(mixed $container): bool
    {
        return AssetSyncCoordinator::isAsyncEnabled(
            $container->make(Config::class),
            $container->make(Queue::class),
            $container->make(CacheRepository::class)
        );
    }
}
