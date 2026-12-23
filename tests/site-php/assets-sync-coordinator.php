<?php

declare(strict_types=1);

require '/var/www/flarum/vendor/autoload.php';

use Flarum0x\Asset\AssetSyncCoordinator;
use Flarum0x\Asset\SyncS3AssetsJob;

function checkSync(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$container = (require '/var/www/flarum/site.php')->bootApp()->getContainer();
$db = $container->make('db')->connection();

// Verify Flarum DI container can auto-wire AssetSyncCoordinator (required by SyncS3AssetsJob::handle)
$coordinator = $container->make(AssetSyncCoordinator::class);
checkSync($coordinator instanceof AssetSyncCoordinator, 'container should resolve AssetSyncCoordinator');
$job = new SyncS3AssetsJob();
checkSync($job->tries === 3 && $job->timeout === 120, 'SyncS3AssetsJob retry and timeout bounds');

$keys = ['flarum_0x.assets.requested_generation', 'flarum_0x.assets.published_generation'];
$saved = [];
foreach ($keys as $key) {
    $saved[$key] = $db->table('settings')->where('key', $key)->value('value');
}

try {
    foreach ($keys as $key) {
        $db->table('settings')->where('key', $key)->delete();
    }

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

    // Single-pass budget (used by SyncS3AssetsJob) must return more_pending=true when B arrives mid-run
    $db->table('settings')->where('key', $keys[1])->update(['value' => (string) $a]);
    $singlePasses = 0;
    $singleResult = $coordinator->runSync(function () use (&$singlePasses, $coordinator): int {
        $singlePasses++;
        $coordinator->requestSync();
        return 0;
    }, timeoutSeconds: 90, maxPasses: 1);
    checkSync($singlePasses === 1 && $singleResult === ['status' => 'synced', 'more_pending' => true], 'single-pass run must stop after 1 pass and report more_pending');

    $db->table('settings')->where('key', $keys[1])->update(['value' => (string) $a]);
    $contention = $coordinator->runSync(static fn (): int => 75);
    checkSync(
        $contention['status'] === 'contended' && (int) $db->table('settings')->where('key', $keys[1])->value('value') === $a,
        'contention must preserve published generation'
    );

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

    // Verify MySQL named lock mutual exclusion on live MySQL 8.4
    $lockName = 'flarum_0x_assets_publish';
    $acquired = (int) $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false)->acquired;
    checkSync($acquired === 1, 'primary connection should acquire named lock');
    $owner = $db->selectOne('SELECT IS_USED_LOCK(?) AS owner, CONNECTION_ID() AS cid', [$lockName], false);
    checkSync((int) $owner->owner === (int) $owner->cid, 'IS_USED_LOCK must match current CONNECTION_ID');

    $cfg = $container->make(Flarum\Foundation\Config::class)['database'];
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
