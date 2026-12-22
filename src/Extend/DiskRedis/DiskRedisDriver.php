<?php

declare(strict_types=1);

namespace Flarum0x\Extend\DiskRedis;

use Flarum\Filesystem\DriverInterface;
use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;
use Predis\Client;
use RuntimeException;

final class DiskRedisDriver implements DriverInterface
{
    public function build(string $diskName, SettingsRepositoryInterface $settings, Config $config, array $localConfig): Cloud
    {
        $redisCfg = $config['redisConfig'] ?? null;
        if (!is_array($redisCfg) || empty($redisCfg['host'])) {
            throw new RuntimeException('disk_redis requires redisConfig in config.php');
        }

        $params = [
            'scheme' => 'tcp',
            'host' => (string) $redisCfg['host'],
            'port' => isset($redisCfg['port']) ? (int) $redisCfg['port'] : 6379,
            'database' => isset($redisCfg['database']) ? (int) $redisCfg['database'] : 1,
        ];
        if (isset($redisCfg['password']) && $redisCfg['password'] !== '' && $redisCfg['password'] !== null) {
            $params['password'] = (string) $redisCfg['password'];
        }

        $options = [];
        if (isset($redisCfg['prefix']) && is_string($redisCfg['prefix']) && $redisCfg['prefix'] !== '') {
            $options['prefix'] = $redisCfg['prefix'];
        }

        $client = new Client($params, $options);
        $adapter = new RedisFlysystemAdapter($client, $diskName);
        $filesystem = new Filesystem($adapter);
        $baseUrl = rtrim((string) ($localConfig['url'] ?? ($config->url() . '/' . $diskName)), '/');

        return new class($filesystem, $adapter, $localConfig, $baseUrl) extends FilesystemAdapter {
            public function __construct($driver, $adapter, array $config, private string $diskBaseUrl)
            {
                parent::__construct($driver, $adapter, $config);
            }

            public function url($path)
            {
                return $this->concatPathToUrl($this->diskBaseUrl, ltrim((string) $path, '/'));
            }
        };
    }
}
