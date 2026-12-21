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

class DiskS3Driver implements DriverInterface
{
    public function build(string $diskName, SettingsRepositoryInterface $settings, Config $config, array $localConfig): Cloud
    {
        $s3 = $config['disk_s3_config'];
        $sdk = Arr::except($s3, ['bucket', 'options', 'stream_reads', 'public_base_url', 'fly_config', 'key', 'secret', 'token']);
        if (!empty($s3['key']) && !empty($s3['secret'])) {
            $sdk['credentials'] = Arr::only($s3, ['key', 'secret', 'token']);
        }
        $client = new S3Client($sdk + ['version' => 'latest']);
        $adapter = new AwsS3V3Adapter($client, $s3['bucket'], $diskName,
            options: $s3['options'] ?? [], streamReads: $s3['stream_reads'] ?? false);
        $urls = ['bucket' => $s3['bucket'], 'root' => $diskName];
        if (!empty($s3['public_base_url'])) $urls['url'] = $s3['public_base_url'];

        return new CloudDisk(new Filesystem($adapter, $s3['fly_config'] ?? []), $adapter, $urls, $client);
    }
}
