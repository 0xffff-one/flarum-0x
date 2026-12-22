<?php

declare(strict_types=1);

/**
 * Startup-only Flarum runtime config compiler (OPS-05).
 *
 * Reads non-secret FLARUM_* env vars and *_FILE secret files once at container
 * boot and atomically emits a single PHP array file (e.g. /run/flarum/config.php
 * on tmpfs) so PHP-FPM serves every request from OPcache with zero disk I/O.
 *
 * Never echoes secret values to stdout or stderr.
 */

function fail(string $message): never
{
    fwrite(STDERR, "render-config error: {$message}\n");
    exit(1);
}

function readEnvOrFile(string $name, bool $required = false, ?string $default = null): ?string
{
    $fileVar = $name . '_FILE';
    $filePath = getenv($fileVar);
    $rawVal = getenv($name);

    if ($filePath !== false && $filePath !== '') {
        if (!is_file($filePath) || !is_readable($filePath)) {
            fail("{$fileVar} is not a readable file");
        }
        $contents = file_get_contents($filePath);
        if ($contents === false) {
            fail("Failed to read {$fileVar}");
        }
        $value = rtrim($contents, "\r\n");
    } elseif ($rawVal !== false && $rawVal !== '') {
        $value = $rawVal;
    } else {
        if ($required) {
            fail("Missing required configuration {$name} (or {$fileVar})");
        }
        return $default;
    }

    if ($required && $value === '') {
        fail("Configuration {$name} must not be empty");
    }

    return $value;
}

function readBoolEnv(string $name, bool $default = false): bool
{
    $raw = getenv($name);
    if ($raw === false || $raw === '') {
        return $default;
    }
    $val = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($val === null) {
        fail("Invalid boolean value for {$name}");
    }
    return $val;
}

function readPortEnv(string $name, int $default): int
{
    $raw = getenv($name);
    if ($raw === false || $raw === '') {
        return $default;
    }
    if (!ctype_digit($raw)) {
        fail("Invalid port for {$name}");
    }
    $port = (int) $raw;
    if ($port < 1 || $port > 65535) {
        fail("Port out of range for {$name}");
    }
    return $port;
}

function validateHttpUrl(string $name, string $url): string
{
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = parse_url($url, PHP_URL_HOST);
    if (!in_array(strtolower((string) $scheme), ['http', 'https'], true) || !is_string($host) || $host === '') {
        fail("Invalid HTTP(S) URL for {$name}");
    }
    return rtrim($url, '/');
}

function readCsvEnv(string $name): array
{
    $raw = getenv($name);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));
}

$target = $argv[1] ?? '/run/flarum/config.php';
$targetDir = dirname($target);
if (!is_dir($targetDir) || !is_writable($targetDir)) {
    fail("Target directory is not writable: {$targetDir}");
}

$url = validateHttpUrl('FLARUM_URL', (string) readEnvOrFile('FLARUM_URL', true));
$dbHost = (string) readEnvOrFile('FLARUM_DB_HOST', true);
$dbPort = readPortEnv('FLARUM_DB_PORT', 3306);
$dbName = (string) readEnvOrFile('FLARUM_DB_NAME', true);
$dbUser = (string) readEnvOrFile('FLARUM_DB_USER', true);
$dbPassword = (string) readEnvOrFile('FLARUM_DB_PASSWORD', true);

$config = [
    'debug' => readBoolEnv('FLARUM_DEBUG', false),
    'offline' => readBoolEnv('FLARUM_OFFLINE', false),
    'database' => [
        'driver' => 'mysql',
        'host' => $dbHost,
        'port' => $dbPort,
        'database' => $dbName,
        'username' => $dbUser,
        'password' => $dbPassword,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => (string) readEnvOrFile('FLARUM_DB_PREFIX', false, ''),
        'strict' => false,
        'engine' => 'InnoDB',
        'prefix_indexes' => true,
    ],
    'url' => $url,
    'paths' => [
        'api' => (string) readEnvOrFile('FLARUM_PATH_API', false, 'api'),
        'admin' => (string) readEnvOrFile('FLARUM_PATH_ADMIN', false, 'admin'),
    ],
    'headers' => [
        'poweredByHeader' => readBoolEnv('FLARUM_POWERED_BY_HEADER', false),
        'referrerPolicy' => (string) readEnvOrFile('FLARUM_REFERRER_POLICY', false, 'same-origin'),
    ],
];

$cdnUrl = readEnvOrFile('FLARUM_CDN_URL');
if ($cdnUrl !== null) {
    $config['cdnUrl'] = validateHttpUrl('FLARUM_CDN_URL', $cdnUrl);
}

$diskDriver = readEnvOrFile('FLARUM_DISK_DRIVER');
if ($diskDriver !== null) {
    $trimmed = trim($diskDriver);
    if (str_starts_with($trimmed, '{')) {
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            fail('FLARUM_DISK_DRIVER JSON must be an object mapping disk names to drivers');
        }
        $config['disk_driver'] = $decoded;
    } else {
        $config['disk_driver'] = $diskDriver;
    }
}

$s3Bucket = readEnvOrFile('FLARUM_S3_BUCKET');
if ($s3Bucket !== null) {
    $s3Endpoint = validateHttpUrl('FLARUM_S3_ENDPOINT', (string) readEnvOrFile('FLARUM_S3_ENDPOINT', true));
    $s3PublicBase = validateHttpUrl('FLARUM_S3_PUBLIC_BASE_URL', (string) readEnvOrFile('FLARUM_S3_PUBLIC_BASE_URL', true));
    $config['disk_s3_config'] = [
        'region' => (string) readEnvOrFile('FLARUM_S3_REGION', false, 'auto'),
        'bucket' => $s3Bucket,
        'key' => (string) readEnvOrFile('FLARUM_S3_KEY', true),
        'secret' => (string) readEnvOrFile('FLARUM_S3_SECRET', true),
        'endpoint' => $s3Endpoint,
        'public_base_url' => $s3PublicBase,
        'use_path_style_endpoint' => readBoolEnv('FLARUM_S3_USE_PATH_STYLE', true),
        'fly_config' => [
            'ACL' => (string) readEnvOrFile('FLARUM_S3_ACL', false, 'public-read'),
        ],
    ];
    $s3DiskUrlsRaw = readEnvOrFile('FLARUM_S3_DISK_URLS');
    if ($s3DiskUrlsRaw !== null) {
        $decoded = json_decode(trim($s3DiskUrlsRaw), true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            fail('FLARUM_S3_DISK_URLS JSON must be an object mapping disk names to HTTP(S) URLs');
        }
        $diskUrls = [];
        foreach ($decoded as $diskName => $diskUrl) {
            if (!is_string($diskName) || trim($diskName) === '' || !is_string($diskUrl)) {
                fail('FLARUM_S3_DISK_URLS entries must map non-empty disk names to HTTP(S) URLs');
            }
            $diskUrls[$diskName] = validateHttpUrl("FLARUM_S3_DISK_URLS[{$diskName}]", $diskUrl);
        }
        if ($diskUrls !== []) {
            $config['disk_s3_config']['disk_urls'] = $diskUrls;
        }
    }
}

$uploadPrefix = readEnvOrFile('FLARUM_FOF_UPLOAD_PREFIX');
if ($uploadPrefix !== null) {
    $config['fof_upload_prefix'] = $uploadPrefix;
}

$allowList = readCsvEnv('FLARUM_FETCH_IMAGE_SIZE_ALLOW_LIST');
if ($allowList !== []) {
    $config['fetch_image_size_allow_list'] = $allowList;
}

$imgProxyBase = readEnvOrFile('FLARUM_IMG_PROXY_BASE');
if ($imgProxyBase !== null) {
    $config['img_proxy_base'] = validateHttpUrl('FLARUM_IMG_PROXY_BASE', $imgProxyBase);
    $config['img_proxy_key'] = (string) readEnvOrFile('FLARUM_IMG_PROXY_KEY', true);
    $config['img_proxy_salt'] = (string) readEnvOrFile('FLARUM_IMG_PROXY_SALT', true);
}

$redisHost = readEnvOrFile('FLARUM_REDIS_HOST');
if ($redisHost !== null) {
    $redisDbRaw = getenv('FLARUM_REDIS_DATABASE');
    $redisDb = ($redisDbRaw !== false && $redisDbRaw !== '') ? (int) $redisDbRaw : 1;
    $config['redisConfig'] = [
        'host' => $redisHost,
        'port' => readPortEnv('FLARUM_REDIS_PORT', 6379),
        'password' => readEnvOrFile('FLARUM_REDIS_PASSWORD'),
        'database' => $redisDb,
    ];
}

$prefetch = readCsvEnv('FLARUM_PREFETCH_URL_LIST');
if ($prefetch !== []) {
    $config['prefetchUrlList'] = $prefetch;
}

$customHeadFile = getenv('FLARUM_CUSTOM_HEAD_FILE');
if ($customHeadFile !== false && $customHeadFile !== '') {
    if (!is_file($customHeadFile) || !is_readable($customHeadFile)) {
        fail('FLARUM_CUSTOM_HEAD_FILE is not a readable file');
    }
    $head = file_get_contents($customHeadFile);
    if ($head === false) {
        fail('Failed to read FLARUM_CUSTOM_HEAD_FILE');
    }
    $config['customHead'] = $head;
}

$tmp = $target . '.tmp.' . getmypid();
$rendered = "<?php return " . var_export($config, true) . ";\n";
if (file_put_contents($tmp, $rendered) === false) {
    fail("Failed to write temporary config file");
}
chmod($tmp, 0640);
if (!rename($tmp, $target)) {
    @unlink($tmp);
    fail("Failed to atomically move compiled config into place");
}
