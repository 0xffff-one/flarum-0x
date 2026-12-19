<?php

namespace Flarum0x\Core;

use Flarum\Database\Console\MigrateCommand;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Notification\NotificationSyncer;
use Flarum\Pusher\Listener\PushNewPost as PostListener;
use Flarum\Pusher\PusherNotificationDriver as PusherDriver;
use Flarum\Subscriptions\Listener\SendNotificationWhenReplyIsPosted as ReplyListener;
use FoF\FirstPostApproval\Listeners\CountPostApprovals as Upstream;
use Pusher\Pusher;
use RuntimeException;

final class SiteServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(Upstream::class, CountPostApprovals::class);
        $this->container->bind(MigrateCommand::class, SiteMigrateCommand::class);
        $this->container->bind(ReplyListener::class, SendNotificationWhenReplyIsPosted::class);
        $this->container->bind(PostListener::class, PushNewPost::class);
        $this->container->bind(PusherDriver::class, PusherNotificationDriver::class);
        $this->container->extend(Pusher::class, fn (Pusher $client) => SitePusher::fromUpstream($client));

        $this->container->booted(function () {
            if (!$this->container->make(Upstream::class) instanceof CountPostApprovals
                || !$this->container->make(MigrateCommand::class) instanceof SiteMigrateCommand
                || !$this->container->make(ReplyListener::class) instanceof SendNotificationWhenReplyIsPosted) {
                throw new RuntimeException('Site migration, approval or subscription binding missing');
            }

            if ($this->container->make(ExtensionManager::class)->isEnabled('flarum-pusher')
                && (!$this->container->make(Pusher::class) instanceof SitePusher
                    || !$this->container->make(PostListener::class) instanceof PushNewPost
                    || !(NotificationSyncer::getNotificationDrivers()['pusher'] ?? null) instanceof PusherNotificationDriver)) {
                throw new RuntimeException('Site Pusher binding missing');
            }
        });
    }
}
