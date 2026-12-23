<?php

declare(strict_types=1);

require '/var/www/flarum/vendor/autoload.php';

use Flarum\Foundation\Config;
use Flarum\Frontend\RecompileFrontendAssets;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\Event\Saved;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum0x\Asset\AssetSyncCoordinator;
use Flarum0x\Asset\SyncS3AssetsJob;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;

function checkSync(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$container = (require '/var/www/flarum/site.php')->bootApp()->getContainer();
$db = $container->make('db')->connection();

// 1. DI container resolution & job bounds
$coordinator = $container->make(AssetSyncCoordinator::class);
checkSync($coordinator instanceof AssetSyncCoordinator, 'container should resolve AssetSyncCoordinator');
$job = new SyncS3AssetsJob();
checkSync($job->tries === 3 && $job->timeout === 120, 'SyncS3AssetsJob retry and timeout bounds');

// 2. isAsyncEnabled() activation gate
$arrayCache = new CacheRepository(new ArrayStore());
$syncQueue = new SyncQueue();
$asyncQueue = new class extends \Illuminate\Queue\NullQueue {
    public array $pushed = [];
    public bool $failPush = false;
    public function size($queue = null) { return count($this->pushed); }
    public function push($job, $data = '', $queue = null) {
        if ($this->failPush) throw new RuntimeException('simulated queue outage');
        $this->pushed[] = $job;
        return 'job-id';
    }
    public function pushRaw($payload, $queue = null, array $options = []) { return 'raw'; }
    public function later($delay, $job, $data = '', $queue = null) { return 'later'; }
    public function pop($queue = null) { return null; }
};
$s3Config = new Config([
    'url' => 'http://127.0.0.1',
    'disk_driver' => ['flarum-assets' => 'disk_s3'],
    'disk_s3_config' => ['bucket' => 'test-bucket'],
]);
$localConfig = new Config(['url' => 'http://127.0.0.1']);
$disabledConfig = new Config([
    'url' => 'http://127.0.0.1',
    'async_assets' => false,
    'disk_driver' => ['flarum-assets' => 'disk_s3'],
    'disk_s3_config' => ['bucket' => 'test-bucket'],
]);
checkSync(AssetSyncCoordinator::isAsyncEnabled($localConfig, $asyncQueue, $arrayCache) === false, 'local disk must disable async assets');
checkSync(AssetSyncCoordinator::isAsyncEnabled($s3Config, $syncQueue, $arrayCache) === false, 'SyncQueue must disable async assets');
checkSync(AssetSyncCoordinator::isAsyncEnabled($disabledConfig, $asyncQueue, $arrayCache) === false, 'async_assets=false must disable async assets');
putenv('FLARUM_ASYNC_ASSETS=0');
checkSync(AssetSyncCoordinator::isAsyncEnabled($s3Config, $asyncQueue, $arrayCache) === false, 'FLARUM_ASYNC_ASSETS=0 must disable async assets');
putenv('FLARUM_ASYNC_ASSETS');
checkSync(AssetSyncCoordinator::isAsyncEnabled($s3Config, $asyncQueue, $arrayCache) === true, 'disk_s3 + async queue + LockProvider must enable async assets');

$keys = ['flarum_0x.assets.requested_generation', 'flarum_0x.assets.published_generation'];
$saved = [];
foreach ($keys as $key) {
    $saved[$key] = $db->table('settings')->where('key', $key)->value('value');
}

try {
    foreach ($keys as $key) {
        $db->table('settings')->where('key', $key)->delete();
    }

    // 3. Monotonic generation convergence & single-pass budget
    $a = $coordinator->requestSync();
    checkSync($coordinator->hasPendingSync() === true, 'hasPendingSync should be true after requestSync');

    $passes = 0;
    $result = $coordinator->runSync(function () use (&$passes, $coordinator): int {
        if (++$passes === 1) {
            $coordinator->requestSync();
        }
        return 0;
    });
    checkSync($passes === 2 && $result === ['status' => 'synced', 'more_pending' => false], 'generation B should converge after A');
    $published = (int) $db->table('settings')->where('key', $keys[1])->value('value');
    checkSync($published === $a + 1, 'published generation should advance monotonically to B');
    checkSync($coordinator->hasPendingSync() === false, 'hasPendingSync should be false once converged');

    $db->table('settings')->where('key', $keys[1])->update(['value' => (string) $a]);
    $singlePasses = 0;
    $singleResult = $coordinator->runSync(function () use (&$singlePasses, $coordinator): int {
        $singlePasses++;
        $coordinator->requestSync();
        return 0;
    }, timeoutSeconds: 90, maxPasses: 1);
    checkSync($singlePasses === 1 && $singleResult === ['status' => 'synced', 'more_pending' => true], 'single-pass run must stop after 1 pass and report more_pending');

    // 4. Contention & failure non-advance
    $db->table('settings')->where('key', $keys[1])->update(['value' => (string) $a]);
    $contention = $coordinator->runSync(static fn (): int => 75);
    checkSync($contention['status'] === 'contended' && (int) $db->table('settings')->where('key', $keys[1])->value('value') === $a, 'contention must preserve published generation');

    try {
        $coordinator->runSync(static fn (): int => 2);
        checkSync(false, 'non-zero subprocess exit should throw');
    } catch (RuntimeException) {
    }
    checkSync((int) $db->table('settings')->where('key', $keys[1])->value('value') === $a, 'failure must preserve published generation');

    $latestRequested = (int) $db->table('settings')->where('key', $keys[0])->value('value');
    $db->table('settings')->where('key', $keys[1])->update(['value' => (string) $latestRequested]);
    $called = false;
    $upToDate = $coordinator->runSync(static function () use (&$called): int {
        $called = true;
        return 0;
    });
    checkSync(!$called && $upToDate['status'] === 'up_to_date', 'equal generations should short circuit');

    // 5. Native HTTP suppression locks + owner-safe release + RecompileFrontendAssets suppression
    $owners = AssetSyncCoordinator::acquireNativeHttpSuppressionLocks($arrayCache, 60);
    checkSync(count($owners) === 3, 'should acquire all 3 native rebuild locks');

    $settingsRepo = $container->make(SettingsRepositoryInterface::class);
    $settingsRepo->set('assets_dirty.forum', 1);
    $recompile = new RecompileFrontendAssets(
        $container->make('flarum.assets.forum'),
        $container->make(LocaleManager::class),
        null,
        $settingsRepo,
        $arrayCache
    );
    $recompile->recompileIfDirty();
    checkSync((int) $settingsRepo->get('assets_dirty.forum') === 1, 'held native lock must suppress synchronous HTTP recompileIfDirty');
    $settingsRepo->delete('assets_dirty.forum');

    // Release with stale owner must NOT release a lock owned by a newer owner
    AssetSyncCoordinator::releaseNativeHttpSuppressionLocks($arrayCache, ['flarum.assets.recompile.forum' => 'stale-owner']);
    checkSync($arrayCache->getStore()->lock('flarum.assets.recompile.forum', 60)->get() === false, 'stale owner must not release active lock');
    $refreshedOwners = AssetSyncCoordinator::refreshNativeHttpSuppressionLocks($arrayCache, $owners, AssetSyncCoordinator::NATIVE_LOCK_TTL_SECONDS);
    checkSync(count($refreshedOwners) === 3 && AssetSyncCoordinator::NATIVE_LOCK_TTL_SECONDS === 120, 'refreshNativeHttpSuppressionLocks must renew all 3 locks with 120s TTL');
    AssetSyncCoordinator::releaseNativeHttpSuppressionLocks($arrayCache, $refreshedOwners);
    $reacquired = $arrayCache->getStore()->lock('flarum.assets.recompile.forum', 60);
    checkSync($reacquired->get() === true, 'matching owner must release lock cleanly');
    $reacquired->release();

    // 6. Dispatch failure releases acquired native locks while preserving MySQL requested_generation
    $beforeReq = (int) $db->table('settings')->where('key', $keys[0])->value('value');
    $asyncQueue->failPush = true;
    try {
        $coordinator->triggerAsyncSync($asyncQueue, $arrayCache);
        checkSync(false, 'triggerAsyncSync should rethrow queue push failure');
    } catch (RuntimeException) {
    } finally {
        $asyncQueue->failPush = false;
    }
    $afterReq = (int) $db->table('settings')->where('key', $keys[0])->value('value');
    checkSync($afterReq === $beforeReq + 1, 'dispatch failure must preserve incremented requested_generation');
    $lockAfterFail = $arrayCache->getStore()->lock('flarum.assets.recompile.forum', 60);
    checkSync($lockAfterFail->get() === true, 'dispatch failure must release acquired native locks');
    $lockAfterFail->release();

    // 7. SyncS3AssetsJob lock lifecycle: preserve on more_pending, release on synced
    $asyncQueue->pushed = [];
    $lockOwners = AssetSyncCoordinator::acquireNativeHttpSuppressionLocks($arrayCache, 60);
    $jobPending = new SyncS3AssetsJob($lockOwners);
    $jobPending->handle($coordinator, $asyncQueue, $arrayCache, function () use ($coordinator): int {
        $coordinator->requestSync();
        return 0;
    });
    checkSync(count($asyncQueue->pushed) === 1 && $asyncQueue->pushed[0] instanceof SyncS3AssetsJob, 'more_pending must enqueue follow-up SyncS3AssetsJob');
    checkSync($arrayCache->getStore()->lock('flarum.assets.recompile.forum', 60)->get() === false, 'more_pending must keep native locks held for follow-up');

    $jobDone = $asyncQueue->pushed[0];
    $jobDone->handle($coordinator, $asyncQueue, $arrayCache, static fn (): int => 0);
    $lockAfterDone = $arrayCache->getStore()->lock('flarum.assets.recompile.forum', 60);
    checkSync($lockAfterDone->get() === true, 'converged SyncS3AssetsJob must release native locks');
    $lockAfterDone->release();

    // 7b. Incomplete native lock ownership must defer publication without invoking runner or leaking partial locks
    $heldByHttp = $arrayCache->getStore()->lock('flarum.assets.recompile.admin', 60);
    checkSync($heldByHttp->get() === true, 'test should acquire admin native lock to simulate HTTP recompile');
    $runnerInvoked = false;
    $jobDeferred = new SyncS3AssetsJob();
    $jobDeferred->handle($coordinator, $asyncQueue, $arrayCache, static function () use (&$runnerInvoked): int {
        $runnerInvoked = true;
        return 0;
    });
    checkSync($runnerInvoked === false, 'incomplete native lock set must defer publication without running subprocess');
    $forumFree = $arrayCache->getStore()->lock('flarum.assets.recompile.forum', 60);
    checkSync($forumFree->get() === true, 'partial locks acquired before deferral must be released');
    $forumFree->release();
    $heldByHttp->release();

    // 7c. Transient failure releases refreshed locks so retry with original serialized payload succeeds immediately
    $coordinator->requestSync();
    $origOwners = AssetSyncCoordinator::acquireNativeHttpSuppressionLocks($arrayCache, 120);
    $jobFail = new SyncS3AssetsJob($origOwners);
    try {
        $jobFail->handle($coordinator, $asyncQueue, $arrayCache, static fn (): int => 2);
        checkSync(false, 'transient subprocess failure should throw');
    } catch (RuntimeException) {
    }
    $retryRan = false;
    $jobRetry = new SyncS3AssetsJob($origOwners);
    $jobRetry->handle($coordinator, $asyncQueue, $arrayCache, static function () use (&$retryRan): int {
        $retryRan = true;
        return 0;
    });
    checkSync($retryRan === true, 'retry with original payload must acquire fresh locks and succeed after transient failure');

    // 8. Live two-connection MySQL 8.4 GET_LOCK mutual exclusion
    $lockName = 'flarum_0x_assets_publish';
    $acquired = (int) $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false)->acquired;
    checkSync($acquired === 1, 'primary connection should acquire named lock');
    $owner = $db->selectOne('SELECT IS_USED_LOCK(?) AS owner, CONNECTION_ID() AS cid', [$lockName], false);
    checkSync((int) $owner->owner === (int) $owner->cid, 'IS_USED_LOCK must match current CONNECTION_ID');

    $cfg = $container->make(Config::class)['database'];
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s', $cfg['host'], (int) ($cfg['port'] ?? 3306), $cfg['database']);
    $pdo2 = new PDO($dsn, $cfg['username'], $cfg['password']);
    $stmt = $pdo2->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute([$lockName]);
    checkSync((int) $stmt->fetchColumn() === 0, 'second MySQL connection must not acquire held named lock');
    $pdo2 = null;

    $db->selectOne('SELECT RELEASE_LOCK(?)', [$lockName], false);
} finally {
    foreach ($keys as $key) {
        $db->table('settings')->where('key', $key)->delete();
        if ($saved[$key] !== null) {
            $db->table('settings')->insert(['key' => $key, 'value' => $saved[$key]]);
        }
    }
}

echo "assets-sync-coordinator unit tests passed\n";
