<?php

namespace Flarum0x\Core;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Post\Event\Posted;

final class SendNotificationWhenReplyIsPosted extends \Flarum\Subscriptions\Listener\SendNotificationWhenReplyIsPosted
{
    public function handle(Posted|PostWasApproved $event): void
    {
        // Snapshot the tail inside the transaction, then push only after commit.
        $tail = $event->post->discussion->last_post_number;
        $event->post->getConnection()->afterCommit(
            fn () => $this->queue->push(new SendReplyNotification($event->post, $tail))
        );
    }
}
