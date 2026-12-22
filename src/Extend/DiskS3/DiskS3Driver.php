<?php

namespace Flarum0x\Extend\DiskS3;

use Aws\S3\S3Client;
use Flarum\Filesystem\DriverInterface;
use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Filesystem\AwsS3V3Adapter as CloudDisk;
use Illuminate\Support\Arr;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use League\MimeTypeDetection\MimeTypeDetector;

class DiskS3Driver implements DriverInterface
{
    private const WEB_ASSET_MIME_MAP = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8',
        'map' => 'application/json; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'ttf' => 'font/ttf',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
    ];

    public static function createMimeTypeDetector(): MimeTypeDetector
    {
        $extDetector = new ExtensionMimeTypeDetector();
        $finfoDetector = new FinfoMimeTypeDetector();
        $webMap = self::WEB_ASSET_MIME_MAP;

        return new class($webMap, $extDetector, $finfoDetector) implements MimeTypeDetector {
            public function __construct(
                private array $webMap,
                private ExtensionMimeTypeDetector $extDetector,
                private FinfoMimeTypeDetector $finfoDetector,
            ) {}

            public function detectMimeType(string $path, $contents): ?string
            {
                return $this->detectMimeTypeFromPath($path)
                    ?? $this->finfoDetector->detectMimeType($path, $contents);
            }

            public function detectMimeTypeFromBuffer(string $contents): ?string
            {
                return $this->finfoDetector->detectMimeTypeFromBuffer($contents);
            }

            public function detectMimeTypeFromPath(string $path): ?string
            {
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                if ($ext !== '' && isset($this->webMap[$ext])) {
                    return $this->webMap[$ext];
                }

                return $this->extDetector->detectMimeTypeFromPath($path);
            }

            public function detectMimeTypeFromFile(string $path): ?string
            {
                return $this->detectMimeTypeFromPath($path)
                    ?? $this->finfoDetector->detectMimeTypeFromFile($path);
            }
        };
    }

    public static function createS3Client(array $s3): S3Client
    {
        $sdk = Arr::except($s3, ['bucket', 'options', 'stream_reads', 'public_base_url', 'disk_urls', 'fly_config', 'key', 'secret', 'token']);
        if (!empty($s3['key']) && !empty($s3['secret'])) {
            $sdk['credentials'] = Arr::only($s3, ['key', 'secret', 'token']);
        }

        return new S3Client($sdk + ['version' => 'latest']);
    }

    public function build(string $diskName, SettingsRepositoryInterface $settings, Config $config, array $localConfig): Cloud
    {
        $s3 = $config['disk_s3_config'];
        $client = self::createS3Client($s3);
        $adapter = new AwsS3V3Adapter(
            $client,
            $s3['bucket'],
            $diskName,
            mimeTypeDetector: self::createMimeTypeDetector(),
            options: $s3['options'] ?? [],
            streamReads: $s3['stream_reads'] ?? false,
        );
        $urls = ['bucket' => $s3['bucket'], 'root' => $diskName];
        if (!empty($s3['public_base_url'])) $urls['url'] = $s3['public_base_url'];
        $filesystem = new Filesystem($adapter, $s3['fly_config'] ?? []);

        $diskUrl = is_array($s3['disk_urls'] ?? null) ? ($s3['disk_urls'][$diskName] ?? null) : null;
        if (is_string($diskUrl) && $diskUrl !== '') {
            $baseUrl = rtrim($diskUrl, '/');
            return new class($filesystem, $adapter, $urls, $client, $baseUrl) extends CloudDisk {
                public function __construct($driver, $adapter, array $config, S3Client $client, private string $diskBaseUrl)
                {
                    parent::__construct($driver, $adapter, $config, $client);
                }

                public function url($path)
                {
                    return $this->concatPathToUrl($this->diskBaseUrl, ltrim($path, '/'));
                }
            };
        }

        return new CloudDisk($filesystem, $adapter, $urls, $client);
    }
}
