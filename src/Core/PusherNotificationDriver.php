<?php

namespace Flarum0x\Core;

use Flarum\Notification\Blueprint\BlueprintInterface;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Queue\SyncQueue;

final class PusherNotificationDriver extends \Flarum\Pusher\PusherNotificationDriver
{
    public function __construct(private Factory $queues, private ConnectionInterface $db)
    {
    }

    public function send(BlueprintInterface $blueprint, array $users): void
    {
        if (!$users) {
            return;
        }

        $this->db->afterCommit(function () use ($blueprint, $users) {
            // Notification drivers boot before the queue routing decorator.
            $this->queue = $this->queues->connection();
            if ($this->queue instanceof SyncQueue) {
                SitePusher::deliver(fn () => parent::send($blueprint, $users));
            } else {
                // Preserve queue errors, serialized job class and worker retries.
                parent::send($blueprint, $users);
            }
        });
    }
}
