<?php

declare(strict_types=1);

namespace Flarum0x\Asset;

use Flarum\Queue\AbstractJob;
use Illuminate\Contracts\Bus\Dispatcher;

final class SyncS3AssetsJob extends AbstractJob
{
    public int $tries = 3;
    public int $timeout = 120;
    public array $backoff = [5, 15];

    private const SUBPROCESS_TIMEOUT_SECONDS = 90;

    public function handle(AssetSyncCoordinator $coordinator, Dispatcher $dispatcher): void
    {
        $result = $coordinator->runSync(timeoutSeconds: self::SUBPROCESS_TIMEOUT_SECONDS, maxPasses: 1);
        if ($result['status'] === 'contended') {
            $this->release(5);
            return;
        }
        if ($result['more_pending']) {
            $dispatcher->dispatch(new self());
        }
    }
}
