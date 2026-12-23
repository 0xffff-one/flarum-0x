<?php

declare(strict_types=1);

use Aws\CommandPool;
use Flarum\Foundation\Config;
use Flarum\Foundation\Console\AssetsPublishCommand;
use Flarum\Frontend\AssetManager;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum0x\Asset\BufferedVersioner;
use Flarum0x\Asset\AssetUploadPhases;
use Flarum0x\Extend\DiskS3\DiskS3Driver;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Filesystem\FilesystemManager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$root = dirname(__DIR__, 2);
$container = (require $root . '/site.php')->bootApp()->getContainer();
$config = $container->make(Config::class);
$s3 = $config['disk_s3_config'] ?? null;

if (!is_array($s3) || empty($s3['bucket'])) {
    fwrite(STDERR, "sync-assets-s3 requires disk_s3_config in config.php\n");
    exit(1);
}

$lockTimeout = 0;
$noDbLock = false;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--lock-timeout=(\d+)$/', $arg, $match)) $lockTimeout = (int) $match[1];
    elseif ($arg === '--no-db-lock') $noDbLock = true;
    else { fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(2); }
}
$db = $container->make('db')->connection();
$lockHeld = false;
if (!$noDbLock) {
    if ($db->getDriverName() !== 'mysql') { fwrite(STDERR, "S3 asset sync requires MySQL named locks\n"); exit(1); }
    $lockHeld = (int) $db->selectOne('SELECT GET_LOCK(?, ?) AS acquired', ['flarum_0x_assets_publish', $lockTimeout], false)->acquired === 1;
    if (!$lockHeld) { fwrite(STDERR, "S3 asset publish lock is busy\n"); exit(75); }
}
register_shutdown_function(static function () use ($db, &$lockHeld): void {
    if ($lockHeld) {
        try { $db->selectOne('SELECT RELEASE_LOCK(?)', ['flarum_0x_assets_publish'], false); } catch (Throwable) {}
        $lockHeld = false;
    }
});

try {
$stageDir = sys_get_temp_dir() . '/flarum-assets-stage-' . getmypid();
if (!mkdir($stageDir, 0755, true) && !is_dir($stageDir)) {
    fwrite(STDERR, "Failed to create staging directory: {$stageDir}\n");
    exit(1);
}

$cleanup = static function () use ($stageDir): void {
    if (!is_dir($stageDir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($stageDir);
};
register_shutdown_function($cleanup);

/** @var FilesystemManager $filesystem */
$filesystem = $container->make(Factory::class);
$publicAssetsUrl = rtrim($filesystem->disk('flarum-assets')->url(''), '/');
$stageDisk = $filesystem->build([
    'driver' => 'local',
    'root' => $stageDir,
    'url' => $publicAssetsUrl,
    'visibility' => 'public',
]);
$filesystem->set('flarum-assets', $stageDisk);

// Buffer all revision writes in memory so a failed compile, S3 listing, or upload
// can never flush partial revisions to MySQL during PHP shutdown (__destruct).
$realVersioner = $container->make(VersionerInterface::class);
$bufferedVersioner = new BufferedVersioner($realVersioner);
$container->instance(VersionerInterface::class, $bufferedVersioner);

// 1. Publish core & extension static assets to local staging dir (zero S3 RTTs).
$publishCmd = $container->make(AssetsPublishCommand::class);
$publishRc = $publishCmd->run(new ArrayInput([]), new ConsoleOutput());
if ($publishRc !== 0) {
    fwrite(STDERR, "assets:publish failed with code {$publishRc}\n");
    exit($publishRc);
}

// 2. Copy bundled site static assets into local staging dir.
$staticCopies = [
    [
        'source' => $root . '/resources/assets/hljs-loader/loader.min.js',
        'target' => 'hljs-loader/loader.min.js',
    ],
    [
        'source' => $root . '/vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js',
        'target' => 'xslt-polyfill/xslt-polyfill.min.js',
    ],
];
foreach ($staticCopies as $item) {
    $bytes = is_file($item['source']) ? file_get_contents($item['source']) : false;
    if (!is_string($bytes) || $bytes === '') {
        fwrite(STDERR, "Missing bundled static asset source: {$item['source']}\n");
        exit(1);
    }
    $stageDisk->put($item['target'], $bytes);
}

$required = [
    'extensions/the-turk-mathren/katex/katex.min.js',
    'extensions/the-turk-mathren/katex/katex.min.css',
    'hljs-loader/loader.min.js',
    'xslt-polyfill/xslt-polyfill.min.js',
];
foreach ($required as $path) {
    if (!$stageDisk->exists($path) || (int) $stageDisk->size($path) <= 0) {
        fwrite(STDERR, "Required staged asset missing or empty: {$path}\n");
        exit(1);
    }
}

// 3. Recompile all frontend assets locally with revisions buffered in memory.
$locales = $container->make(LocaleManager::class);
$locales->clearCache();
$settings = $container->make(SettingsRepositoryInterface::class);

$recompiledFrontends = [];
foreach ($container->make(AssetManager::class)->all() as $assets) {
    $assets->makeCss()->commit(true);
    $assets->makeJs()->commit(true);
    foreach ($locales->getLocales() as $locale => $name) {
        $assets->makeLocaleCss($locale)->commit(true);
        $assets->makeLocaleJs($locale)->commit(true);
    }
    $assets->makeJsDirectory()->commit(true);
    $recompiledFrontends[] = $assets->getName();
    echo 'Recompiled ' . $assets->getName() . PHP_EOL;
    gc_collect_cycles();
}

// 4. List existing remote objects in one paginated ListObjectsV2 scan.
$client = DiskS3Driver::createS3Client($s3);
$bucket = (string) $s3['bucket'];
$prefix = 'flarum-assets/';
$remoteIndex = [];
$token = null;
do {
    $params = ['Bucket' => $bucket, 'Prefix' => $prefix];
    if ($token !== null) {
        $params['ContinuationToken'] = $token;
    }
    $res = $client->listObjectsV2($params);
    foreach ($res['Contents'] ?? [] as $obj) {
        $key = (string) ($obj['Key'] ?? '');
        if (!str_starts_with($key, $prefix)) {
            continue;
        }
        $rel = substr($key, strlen($prefix));
        $remoteIndex[$rel] = [
            'etag' => strtolower(trim((string) ($obj['ETag'] ?? ''), '"')),
            'size' => (int) ($obj['Size'] ?? -1),
        ];
    }
    $token = !empty($res['IsTruncated']) ? (string) $res['NextContinuationToken'] : null;
} while ($token !== null);

// 5. Preserve configured S3 PutObject options (same precedence as Flysystem AwsS3V3Adapter:
// disk_s3_config.options merged with fly_config, with fly_config overriding options).
$allowedUploadOptions = [
    'ACL',
    'CacheControl',
    'ChecksumAlgorithm',
    'ContentDisposition',
    'ContentEncoding',
    'ContentLanguage',
    'Expires',
    'Metadata',
    'ObjectLockLegalHoldStatus',
    'ObjectLockMode',
    'ObjectLockRetainUntilDate',
    'RequestPayer',
    'ServerSideEncryption',
    'SSECustomerAlgorithm',
    'SSECustomerKey',
    'SSECustomerKeyMD5',
    'SSEKMSKeyId',
    'StorageClass',
    'Tagging',
    'WebsiteRedirectLocation',
];
$mergedConfigOptions = array_merge(
    is_array($s3['options'] ?? null) ? $s3['options'] : [],
    is_array($s3['fly_config'] ?? null) ? $s3['fly_config'] : [],
);
$basePutOptions = array_intersect_key($mergedConfigOptions, array_flip($allowedUploadOptions));
if (!array_key_exists('ACL', $basePutOptions)) {
    $basePutOptions['ACL'] = 'public-read';
} elseif ($basePutOptions['ACL'] === '' || $basePutOptions['ACL'] === null) {
    unset($basePutOptions['ACL']);
}

// 6. Diff local staged files against remote ETag (MD5) + Size and upload only deltas concurrently.
// Force a full upload when S3 upload options changed since the last sync (or FLARUM_S3_SYNC_FORCE=1)
// so updated CacheControl / ACL / encryption metadata always propagates to existing objects.
ksort($basePutOptions);
$optionsFingerprint = hash('sha256', json_encode($basePutOptions, JSON_THROW_ON_ERROR));
$optionsKey = 'flarum_0x.s3_assets_options_hash';
$forceUpload = getenv('FLARUM_S3_SYNC_FORCE') === '1'
    || $settings->get($optionsKey) !== $optionsFingerprint;

$mimeDetector = DiskS3Driver::createMimeTypeDetector();
$concurrency = max(1, (int) (getenv('FLARUM_S3_SYNC_CONCURRENCY') ?: 8));

$phaseCommands = [1 => [], 2 => []];
$total = 0;
$skipped = 0;
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $fileInfo) {
    if (!$fileInfo->isFile()) {
        continue;
    }
    $abs = $fileInfo->getPathname();
    $rel = ltrim(str_replace('\\', '/', substr($abs, strlen($stageDir))), '/');
    $size = (int) $fileInfo->getSize();
    $md5 = strtolower((string) md5_file($abs));
    $total++;

    if (!$forceUpload && isset($remoteIndex[$rel]) && $remoteIndex[$rel]['etag'] === $md5 && $remoteIndex[$rel]['size'] === $size) {
        $skipped++;
        continue;
    }

    $ct = $mimeDetector->detectMimeTypeFromPath($rel) ?? 'application/octet-stream';
    $params = array_merge($basePutOptions, [
        'Bucket' => $bucket,
        'Key' => $prefix . $rel,
        'SourceFile' => $abs,
        'ContentType' => $ct,
    ]);
    $phase = AssetUploadPhases::isEntryBundle($rel) ? 2 : 1;
    $phaseCommands[$phase][] = $client->getCommand('PutObject', $params);
}

$uploaded = count($phaseCommands[1]) + count($phaseCommands[2]);
foreach ([1, 2] as $phase) {
    if ($phaseCommands[$phase] === []) continue;
    $errors = [];
    $pool = new CommandPool($client, $phaseCommands[$phase], [
        'concurrency' => $concurrency,
        'rejected' => static function ($reason) use (&$errors): void {
            $errors[] = $reason instanceof Throwable ? $reason->getMessage() : (string) $reason;
        },
    ]);
    $pool->promise()->wait();

    if ($errors !== []) {
        fwrite(STDERR, 'S3 asset sync phase ' . $phase . ' failed (' . count($errors) . " errors): {$errors[0]}\n");
        exit(1);
    }
}

if ($lockHeld) {
    $owner = $db->selectOne('SELECT IS_USED_LOCK(?) AS owner, CONNECTION_ID() AS connection_id', ['flarum_0x_assets_publish'], false);
    if ((int) $owner->owner !== (int) $owner->connection_id) {
        fwrite(STDERR, "S3 asset publish lock ownership was lost before revision commit\n");
        exit(1);
    }
}

// 7. Commit buffered DB revisions and upload-options fingerprint only after all S3 uploads succeeded.
$bufferedVersioner->commitToInner();
$settings->set($optionsKey, $optionsFingerprint);
foreach ($recompiledFrontends as $name) {
    $settings->delete('assets_dirty.' . $name);
}

echo "Synced flarum-assets to disk_s3: total={$total} uploaded={$uploaded} skipped={$skipped} concurrency={$concurrency}\n";
} finally {
    if ($lockHeld) {
        $db->selectOne('SELECT RELEASE_LOCK(?)', ['flarum_0x_assets_publish'], false);
        $lockHeld = false;
    }
}
