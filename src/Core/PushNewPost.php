<?php

namespace Flarum0x\Core;

use Flarum\Post\Event\Posted;

final class PushNewPost extends \Flarum\Pusher\Listener\PushNewPost
{
    public function handle(Posted $event): void
    {
        // Keep upstream guest and per-user visibility checks inside the callback.
        $event->post->getConnection()->afterCommit(
            fn () => SitePusher::deliver(fn () => parent::handle($event))
        );
    }
}
