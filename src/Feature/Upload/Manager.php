<?php

namespace Flarum0x\Feature\Upload;

use Aws\CommandInterface;
use Aws\S3\S3Client;
use Flarum\Foundation\Config;
use FoF\Upload\Adapters\AwsS3;
use FoF\Upload\Helpers\Util;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Psr\Http\Message\RequestInterface;

final class Manager extends \FoF\Upload\Adapters\Manager
{
    // Mirror FoF Upload 2.1.2's credentials and ACL handling. Its constructor
    // call for the Flysystem adapter is the only place to set the key prefix.
    protected function awsS3(Util $util): ?AwsS3
    {
        $config = $this->config->getS3Config();
        if (!is_string($config['bucket'])) {
            return null;
        }

        $options = [
            'version' => 'latest',
            'region' => $config['region'],
            'endpoint' => $config['endpoint'],
            'use_path_style_endpoint' => $config['use_path_style_endpoint'],
        ];
        if (isset($config['credentials'])) {
            $options['credentials'] = $config['credentials'];
        }
        $client = new S3Client($options);
        if (empty($config['acl'])) {
            $client->getHandlerList()->appendInit(
                fn (callable $handler) => function (CommandInterface $command, ?RequestInterface $request = null) use ($handler) {
                    unset($command['ACL']);

                    return $handler($command, $request);
                },
                'fof-upload.no-acl'
            );
        }

        $prefix = resolve(Config::class)['fof_upload_prefix'] ?? '';

        return new AwsS3(
            new AwsS3V3Adapter($client, $config['bucket'], $prefix),
            $this->settings, $this->url, $this->config, $config['bucket'], $config['region'] ?? null
        );
    }
}
