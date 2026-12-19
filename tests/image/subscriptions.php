<?php

declare(strict_types=1);

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Notification\Notification;
use Flarum\Notification\NotificationSyncer;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Hidden;
use Flarum\Post\Event\Restored;
use Flarum\Subscriptions\Job\SendReplyNotification as Original;
use Flarum\Subscriptions\Listener\SendNotificationWhenReplyIsPosted as Listener;
use Flarum\Subscriptions\Notification\NewPostBlueprint;
use Flarum0x\Core;

$c = (require 'site.php')->bootApp()->getContainer();
if (!$c->make(Listener::class) instanceof Core\SendNotificationWhenReplyIsPosted) {
    throw new RuntimeException('Missing reply listener binding');
}
$db = $c->make('db')->connection();
$events = $c->make('events');
$postAt = fn (int $number) => CommentPost::where('discussion_id', 1)->where('number', $number)->firstOrFail();
$post = $postAt(107);
$alerts = fn ($post) => Notification::matchingBlueprint(new NewPostBlueprint($post));
$history = fn () => $alerts($post)->where('user_id', 90)->whereNotNull('read_at')->sole();

// Replay both implementations against the very same read row and cursor.
$original = $history();
if ($original->is_deleted) {
    throw new RuntimeException('Missing read notification before replay');
}
foreach ([Original::class => 1, Core\SendReplyNotification::class => 0] as $job => $expected) {
    $db->beginTransaction();
    try {
        (new $job($post, 107))->handle($c->make(NotificationSyncer::class));
        $row = $history();
        if ($row->id !== $original->id || $row->read_at != $original->read_at || (int) $row->is_deleted !== $expected) {
            throw new RuntimeException('Wrong historical state after replay: '.$job);
        }
        echo "$job replay 107: read row retained, is_deleted=$expected\n";
    } finally {
        $db->rollBack();
    }
}

$db->beginTransaction();
try {
    $events->dispatch(new Hidden($post, $post->user));
    (new Core\SendReplyNotification($post, 107))->handle($c->make(NotificationSyncer::class));
    if (!$history()->is_deleted || $alerts($post)->where('is_deleted', false)->exists()) {
        throw new RuntimeException('Retry revived moderated notifications');
    }
    $events->dispatch(new Restored($post, $post->user));
    if ($history()->is_deleted) {
        throw new RuntimeException('Restore no longer works');
    }

    // Recreate the two tail snapshots in the synthetic discussion, without
    // retaining any approval, cursor or notification changes after this test.
    $next = $postAt(108);
    $alerts($post)->delete();
    $alerts($next)->delete();
    $db->table('discussion_user')->updateOrInsert(['discussion_id' => 1, 'user_id' => 1],
        ['subscription' => 'follow', 'last_read_post_number' => 103]);
    $db->table('discussion_user')->where('discussion_id', 1)->where('user_id', 90)->update(['last_read_post_number' => 103]);
    $approve = function ($reply, $tail) use ($events, $db) {
        // Approval recomputes discussion metadata from visible posts.
        $db->table("posts")->where("discussion_id", 1)->where("number", ">", 107)
            ->update(["hidden_at" => null]);
        $db->table("posts")->where("discussion_id", 1)->where("number", ">", $tail)
            ->update(["hidden_at" => new DateTimeImmutable()]);
        $reply->unsetRelation('discussion');
        $events->dispatch(new PostWasApproved($reply, $reply->user));
    };
    $recipients = fn ($reply) => $alerts($reply)->where('is_deleted', false)->orderBy('user_id')->pluck('user_id')->all();
    $approve($post, 107);
    if ($recipients($post) !== [90, 92]) {
        throw new RuntimeException('Approved gap recipients: '.json_encode($recipients($post)));
    }
    $approve($next, 108);
    if ($recipients($next) !== [93]) {
        throw new RuntimeException('Approved contiguous recipients: '.json_encode($recipients($next)));
    }
    $alerts($post)->delete();
    $approve($post, 110);
    if ($recipients($post)) {
        throw new RuntimeException('Approval of old post widened the gap');
    }
    echo "Approval: 103/105 -> 107, only 107 -> 108, author excluded, older approval bounded, moderation preserved\n";
} finally {
    $db->rollBack();
}
