<?php

declare(strict_types=1);

namespace Flarum0x\Asset;

use Flarum\Console\AbstractCommand;
use Flarum\Foundation\Config;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\Queue;

final class CompensateAssetSyncCommand extends AbstractCommand
{
    public function __construct(
        private AssetSyncCoordinator $coordinator,
        private Config $config,
        private Queue $queue,
        private CacheRepository $cache,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('flarum0x:assets-compensate')
            ->setDescription('Dispatch asynchronous S3 asset sync if requested generation is ahead of published generation.');
    }

    protected function fire(): int
    {
        if (AssetSyncCoordinator::isAsyncEnabled($this->config, $this->queue, $this->cache)
            && $this->coordinator->hasPendingSync()) {
            $lockOwners = AssetSyncCoordinator::acquireNativeHttpSuppressionLocks($this->cache);
            try {
                $this->queue->push(new SyncS3AssetsJob($lockOwners));
            } catch (\Throwable $e) {
                AssetSyncCoordinator::releaseNativeHttpSuppressionLocks($this->cache, $lockOwners);
                throw $e;
            }
        }

        return self::SUCCESS;
    }
}
