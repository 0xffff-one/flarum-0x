<?php

namespace Flarum0x\Core;

use Flarum\Notification\NotificationSyncer;
use Flarum\Subscriptions\Notification\NewPostBlueprint;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Collection;

final class SendReplyNotification extends \Flarum\Subscriptions\Job\SendReplyNotification
{
    public function handle(NotificationSyncer $notifications): void
    {
        $post = $this->post;
        $discussion = $post->discussion;
        $tail = $this->lastPostNumber;
        $floor = $tail - 1;
        // Only widen the interval for the tail itself, never for an older approval.
        if ($post->number === $tail && $floor > 0) {
            $floor = $discussion->posts()->where('number', '<', $tail)->max('number') ?? $floor;
        }

        $recipients = [];
        $discussion->readers()
            ->select('users.id', 'users.preferences', 'discussion_user.last_read_post_number')
            ->where('users.id', '!=', $post->user_id)
            ->where('discussion_user.subscription', 'follow')
            ->chunk(150, function (Collection $followers) use ($floor, $tail, &$recipients) {
                $ids = $followers->filter(function (User $user) use ($floor, $tail) {
                    $read = $user->last_read_post_number;

                    return $user->getPreference('flarum-subscriptions.notify_for_all_posts', false)
                        || ($read !== null && $read >= $floor && $read < $tail);
                })->modelKeys();
                array_push($recipients, ...User::query()->whereIn('id', $ids)->get()->all());
            });

        // Scope the additive policy to this job, retaining core drivers and visibility filters.
        (new ReplyNotificationSyncer())->sync(new NewPostBlueprint($post), $recipients);
    }
}
