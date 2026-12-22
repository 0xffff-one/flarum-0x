<?php

declare(strict_types=1);

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$script = '/var/www/flarum/build/app/render-config.php';
if (!is_file($script)) {
    $script = dirname(__DIR__, 2) . '/build/app/render-config.php';
}
$tmpDir = sys_get_temp_dir() . '/flarum-render-config-test-' . getmypid();
mkdir($tmpDir, 0700, true);

function cleanup(string $dir): void
{
    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}

register_shutdown_function(static fn () => cleanup($tmpDir));

function runCompiler(string $script, string $outFile, array $env): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open(['php', $script, $outFile], $descriptors, $pipes, null, $env);
    expect(is_resource($proc), 'proc_open failed');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    return [$rc, (string) $stdout, (string) $stderr];
}

// 1. Happy path with *_FILE secrets, trailing newlines, prefetchUrlList, and customHead file
$dbSecret = 'synthetic-db-secret-999';
$redisSecret = 'synthetic-redis-secret-888';
$s3Secret = 'synthetic-s3-secret-777';
file_put_contents($tmpDir . '/db_pass', $dbSecret . "\n");
file_put_contents($tmpDir . '/redis_pass', $redisSecret . "\r\n");
file_put_contents($tmpDir . '/s3_secret', $s3Secret . "\n");
file_put_contents($tmpDir . '/head.html', "<meta name=\"test\" content=\"ok\">\n");

$outFile = $tmpDir . '/compiled.php';
[$rc, $out, $err] = runCompiler($script, $outFile, [
    'FLARUM_URL' => 'https://forum.example.test/',
    'FLARUM_CDN_URL' => 'https://cdn.example.test/',
    'FLARUM_DB_HOST' => 'mysql',
    'FLARUM_DB_PORT' => '3306',
    'FLARUM_DB_NAME' => 'flarum',
    'FLARUM_DB_USER' => 'flarum',
    'FLARUM_DB_PASSWORD_FILE' => $tmpDir . '/db_pass',
    'FLARUM_REDIS_HOST' => 'redis',
    'FLARUM_REDIS_PASSWORD_FILE' => $tmpDir . '/redis_pass',
    'FLARUM_DISK_DRIVER' => '{"flarum-avatars":"disk_s3"}',
    'FLARUM_S3_BUCKET' => 'bucket-test',
    'FLARUM_S3_KEY' => 'synthetic-key-111',
    'FLARUM_S3_SECRET_FILE' => $tmpDir . '/s3_secret',
    'FLARUM_S3_ENDPOINT' => 'https://s3.example.test',
    'FLARUM_S3_PUBLIC_BASE_URL' => 'https://static.example.test',
    'FLARUM_S3_DISK_URLS' => '{"flarum-assets":"https://forum.example.test/assets/"}',
    'FLARUM_FOF_UPLOAD_PREFIX' => 'files',
    'FLARUM_FETCH_IMAGE_SIZE_ALLOW_LIST' => 'static.example.test, cdn.example.test',
    'FLARUM_PREFETCH_URL_LIST' => 'https://cdn.example.test, https://static.example.test',
    'FLARUM_CUSTOM_HEAD_FILE' => $tmpDir . '/head.html',
]);
expect($rc === 0, "Expected rc=0, got {$rc}: {$err}");
expect($out === '' && $err === '', 'Compiler must produce zero output on success');
expect((fileperms($outFile) & 0777) === 0640, 'Compiled config must have mode 0640');

$cfg = require $outFile;
expect($cfg['url'] === 'https://forum.example.test', 'url mismatch');
expect($cfg['cdnUrl'] === 'https://cdn.example.test', 'cdnUrl mismatch');
expect($cfg['database']['password'] === $dbSecret, 'db password mismatch');
expect($cfg['redisConfig']['password'] === $redisSecret, 'redis password mismatch');
expect($cfg['disk_driver'] === ['flarum-avatars' => 'disk_s3'], 'disk_driver map mismatch');
expect($cfg['disk_s3_config']['secret'] === $s3Secret, 's3 secret mismatch');
expect(($cfg['disk_s3_config']['disk_urls'] ?? null) === ['flarum-assets' => 'https://forum.example.test/assets'], 's3 disk_urls mismatch');
expect($cfg['fetch_image_size_allow_list'] === ['static.example.test', 'cdn.example.test'], 'allowList mismatch');
expect($cfg['prefetchUrlList'] === ['https://cdn.example.test', 'https://static.example.test'], 'prefetchUrlList mismatch');
expect($cfg['customHead'] === "<meta name=\"test\" content=\"ok\">\n", 'customHead mismatch');
expect(!isset($cfg['img_proxy_base']), 'Empty img_proxy_base should be omitted');

// 2. Fail-closed on missing required secret & verify zero secret leakage in stderr
[$rc2, $out2, $err2] = runCompiler($script, $tmpDir . '/fail1.php', [
    'FLARUM_URL' => 'https://forum.example.test',
    'FLARUM_DB_HOST' => 'mysql',
    'FLARUM_DB_NAME' => 'flarum',
    'FLARUM_DB_USER' => 'flarum',
    'FLARUM_REDIS_PASSWORD' => $redisSecret,
]);
expect($rc2 !== 0, 'Expected failure when FLARUM_DB_PASSWORD is missing');
expect(!str_contains($out2 . $err2, $redisSecret), 'Error output must never echo secrets');

// 3. Fail-closed on unreadable *_FILE path
[$rc3, , $err3] = runCompiler($script, $tmpDir . '/fail2.php', [
    'FLARUM_URL' => 'https://forum.example.test',
    'FLARUM_DB_HOST' => 'mysql',
    'FLARUM_DB_NAME' => 'flarum',
    'FLARUM_DB_USER' => 'flarum',
    'FLARUM_DB_PASSWORD_FILE' => $tmpDir . '/does-not-exist',
]);
expect($rc3 !== 0 && str_contains($err3, 'FLARUM_DB_PASSWORD_FILE'), 'Expected failure on missing *_FILE');

// 4. Fail-closed on invalid URL
[$rc4, , $err4] = runCompiler($script, $tmpDir . '/fail3.php', [
    'FLARUM_URL' => 'ftp://invalid.example',
    'FLARUM_DB_HOST' => 'mysql',
    'FLARUM_DB_NAME' => 'flarum',
    'FLARUM_DB_USER' => 'flarum',
    'FLARUM_DB_PASSWORD' => 'pw',
]);
expect($rc4 !== 0 && str_contains($err4, 'FLARUM_URL'), 'Expected failure on invalid URL');

// 5. Fail-closed on invalid FLARUM_S3_DISK_URLS (non-HTTP URL or non-object JSON)
[$rc5, , $err5] = runCompiler($script, $tmpDir . '/fail4.php', [
    'FLARUM_URL' => 'https://forum.example.test',
    'FLARUM_DB_HOST' => 'mysql',
    'FLARUM_DB_NAME' => 'flarum',
    'FLARUM_DB_USER' => 'flarum',
    'FLARUM_DB_PASSWORD' => 'pw',
    'FLARUM_S3_BUCKET' => 'bucket-test',
    'FLARUM_S3_KEY' => 'k',
    'FLARUM_S3_SECRET' => 's',
    'FLARUM_S3_ENDPOINT' => 'https://s3.example.test',
    'FLARUM_S3_PUBLIC_BASE_URL' => 'https://static.example.test',
    'FLARUM_S3_DISK_URLS' => '{"flarum-assets":"ftp://bad.example"}',
]);
expect($rc5 !== 0 && str_contains($err5, 'FLARUM_S3_DISK_URLS'), 'Expected failure on invalid FLARUM_S3_DISK_URLS');

echo "render-config.php unit tests passed (5/5)\n";
