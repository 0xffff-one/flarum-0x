<?php

declare(strict_types=1);

require '/var/www/flarum/vendor/autoload.php';

use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum0x\Extend\DiskRedis\DiskRedisDriver;
use Predis\Client;

function expectTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$settings = new class implements SettingsRepositoryInterface {
    public function all(): array { return []; }
    public function get(string $key, mixed $default = null): mixed { return $default; }
    public function set(string $key, mixed $value): void {}
    public function delete(string $keyLike): void {}
};

// 1. Fail-closed when redisConfig is missing
$driver = new DiskRedisDriver();
$threw = false;
try {
    $driver->build('flarum-sitemaps', $settings, new Config(['url' => 'https://forum.example.com']), []);
} catch (RuntimeException $e) {
    $threw = str_contains($e->getMessage(), 'redisConfig');
}
expectTrue($threw, 'Expected DiskRedisDriver to fail closed when redisConfig is missing');

// 2. Round-trip CRUD + URL + listContents against live container Redis
$rawCfg = require '/data/flarum/config.php';
$redisCfg = $rawCfg['redisConfig'] ?? null;
expectTrue(is_array($redisCfg) && !empty($redisCfg['host']), 'Expected live redisConfig in /data/flarum/config.php');

$config = new Config([
    'url' => 'https://forum.example.com',
    'redisConfig' => $redisCfg,
]);
$diskName = 'flarum-sitemaps-unit-' . getmypid();
$disk = $driver->build($diskName, $settings, $config, [
    'url' => 'https://forum.example.com/sitemaps',
]);

expectTrue(
    $disk->url('sitemap.xml') === 'https://forum.example.com/sitemaps/sitemap.xml',
    'Expected disk_redis url() to preserve localConfig url prefix, got: ' . $disk->url('sitemap.xml')
);

$xml = '<?xml version="1.0" encoding="UTF-8"?><urlset><url><loc>https://forum.example.com/</loc></url></urlset>';
$disk->put('sitemap.xml', $xml);
$disk->put('sitemap-0.xml', $xml);

expectTrue($disk->exists('sitemap.xml'), 'Expected sitemap.xml to exist in Redis disk');
expectTrue($disk->get('sitemap.xml') === $xml, 'Expected sitemap.xml content to round-trip losslessly');
expectTrue($disk->size('sitemap.xml') === strlen($xml), 'Expected sitemap.xml size to match');

$files = $disk->files();
sort($files);
expectTrue($files === ['sitemap-0.xml', 'sitemap.xml'], 'Expected listContents/files to return stored keys');

$disk->delete('sitemap.xml');
expectTrue(!$disk->exists('sitemap.xml'), 'Expected deleted key to no longer exist');

// 3. Verify redisConfig['prefix'] isolates disks sharing the same Redis DB
$prefixA = 'tenantA:' . getmypid() . ':';
$prefixB = 'tenantB:' . getmypid() . ':';
$diskA = $driver->build('flarum-sitemaps', $settings, new Config(['url' => 'https://a.example.com', 'redisConfig' => ['prefix' => $prefixA] + $redisCfg]), ['url' => 'https://a.example.com/sitemaps']);
$diskB = $driver->build('flarum-sitemaps', $settings, new Config(['url' => 'https://b.example.com', 'redisConfig' => ['prefix' => $prefixB] + $redisCfg]), ['url' => 'https://b.example.com/sitemaps']);
$diskA->put('sitemap.xml', '<a/>');
$diskB->put('sitemap.xml', '<b/>');
expectTrue($diskA->get('sitemap.xml') === '<a/>' && $diskB->get('sitemap.xml') === '<b/>', 'Expected different redisConfig prefixes to isolate disk keys');
$diskA->delete('sitemap.xml');
expectTrue(!$diskA->exists('sitemap.xml') && $diskB->exists('sitemap.xml'), 'Expected deleting in tenantA not to affect tenantB');

// Cleanup test hash keys
$baseParams = [
    'scheme' => 'tcp',
    'host' => (string) $redisCfg['host'],
    'port' => (int) ($redisCfg['port'] ?? 6379),
    'database' => (int) ($redisCfg['database'] ?? 1),
] + (!empty($redisCfg['password']) ? ['password' => (string) $redisCfg['password']] : []);
$rawClient = new Client($baseParams);
$origPrefix = is_string($redisCfg['prefix'] ?? null) ? $redisCfg['prefix'] : '';
$rawClient->del([
    "{$origPrefix}flarum:disk:{$diskName}:files",
    "{$origPrefix}flarum:disk:{$diskName}:meta",
    "{$prefixA}flarum:disk:flarum-sitemaps:files",
    "{$prefixA}flarum:disk:flarum-sitemaps:meta",
    "{$prefixB}flarum:disk:flarum-sitemaps:files",
    "{$prefixB}flarum:disk:flarum-sitemaps:meta",
]);

echo "sitemaps-disk-redis unit tests passed (9/9)\n";
