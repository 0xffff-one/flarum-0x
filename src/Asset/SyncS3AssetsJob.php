<?php

declare(strict_types=1);

namespace Flarum0x\Asset;

use Flarum\Queue\AbstractJob;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\Queue;
use Throwable;

final class SyncS3AssetsJob extends AbstractJob
{
    public int $tries = 3;
    public int $timeout = 120;
    public array $backoff = [5, 15];

    private const SUBPROCESS_TIMEOUT_SECONDS = 90;

    /** @param array<string, string> $lockOwners */
    public function __construct(
        public array $lockOwners = [],
    ) {
    }

    public function handle(AssetSyncCoordinator $coordinator, Queue $queue, CacheRepository $cache, ?callable $runner = null): void
    {
        $this->lockOwners = AssetSyncCoordinator::refreshNativeHttpSuppressionLocks($cache, $this->lockOwners);

        if ($cache->getStore() instanceof LockProvider
            && count($this->lockOwners) < count(AssetSyncCoordinator::NATIVE_REBUILD_LOCKS)) {
            AssetSyncCoordinator::releaseNativeHttpSuppressionLocks($cache, $this->lockOwners);
            $this->lockOwners = [];
            $this->release(5);
            return;
        }

        try {
            $result = $coordinator->runSync($runner, timeoutSeconds: self::SUBPROCESS_TIMEOUT_SECONDS, maxPasses: 1);
            if ($result['status'] === 'contended') {
                AssetSyncCoordinator::releaseNativeHttpSuppressionLocks($cache, $this->lockOwners);
                $this->lockOwners = [];
                $this->release(5);
                return;
            }
            if ($result['more_pending']) {
                $queue->push(new self($this->lockOwners));
                return;
            }
            AssetSyncCoordinator::releaseNativeHttpSuppressionLocks($cache, $this->lockOwners);
            $this->lockOwners = [];
        } catch (Throwable $e) {
            AssetSyncCoordinator::releaseNativeHttpSuppressionLocks($cache, $this->lockOwners);
            $this->lockOwners = [];
            throw $e;
        }
    }
}
