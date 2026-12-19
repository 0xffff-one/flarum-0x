<?php

namespace Flarum0x\Core;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Post\Event\Posted;

final class SendNotificationWhenReplyIsPosted extends \Flarum\Subscriptions\Listener\SendNotificationWhenReplyIsPosted
{
    public function handle(Posted|PostWasApproved $event): void
    {
        // Snapshot the tail at dispatch, even if the queue drains much later.
        $this->queue->push(new SendReplyNotification($event->post, $event->post->discussion->last_post_number));
    }
}
