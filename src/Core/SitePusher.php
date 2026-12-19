<?php

namespace Flarum0x\Core;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Pusher\ApiErrorException;
use Pusher\Pusher;
use Pusher\PusherException;

final class SitePusher extends Pusher
{
    public static function fromUpstream(Pusher $client): self
    {
        // The extension and SDK have already resolved host/cluster and TLS.
        $options = $client->getSettings();
        $options['timeout'] = 2;

        return new self($options['auth_key'], $options['secret'], $options['app_id'], $options,
            new Client(['connect_timeout' => 1, 'timeout' => $options['timeout']]));
    }

    public static function deliver(callable $send): void
    {
        try {
            $send();
        } catch (PusherException|GuzzleException $error) {
            // The SDK also uses PusherException for invalid channels and encoding errors.
            if ($error instanceof PusherException && !$error instanceof ApiErrorException) {
                throw $error;
            }
            $status = $error instanceof RequestException
                ? $error->getResponse()?->getStatusCode()
                : $error->getCode();
            if ($status && $status < 500 && !in_array($status, [408, 429], true)) {
                throw $error;
            }
            error_log('Pusher delivery failed: '.get_class($error));
        }
    }
}
