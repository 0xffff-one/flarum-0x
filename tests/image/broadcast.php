<?php

declare(strict_types=1);

use Flarum\Notification\NotificationSyncer;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Pusher\Listener\PushNewPost;
use Flarum\Subscriptions\Notification\NewPostBlueprint;
use Flarum\User\User;
use Flarum0x\Core;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Pusher\ApiErrorException;
use Pusher\Pusher;

$c = (require 'site.php')->bootApp()->getContainer();
$post = CommentPost::where('discussion_id', 1)->where('number', 110)->firstOrFail();
$db = $post->getConnection();
$pusher = $c->make(Pusher::class);
$driver = NotificationSyncer::getNotificationDrivers()['pusher'] ?? null;
if (!$pusher instanceof Core\SitePusher || !$driver instanceof Core\PusherNotificationDriver
    || !$c->make(PushNewPost::class) instanceof Core\PushNewPost) {
    throw new RuntimeException('Missing final Pusher bindings');
}
$config = $pusher->getSettings();
$http = (new ReflectionProperty(Pusher::class, 'client'))->getValue($pusher);
if ($config['host'] !== '127.0.0.1' || $config['scheme'] !== 'https' || $config['port'] !== 443) {
    throw new RuntimeException('Custom host or TLS lost');
}

// Keep the resolved client and queue. Intercept only the Guzzle transport.
$c->instance(Pusher::class, $pusher);
$calls = [];
$failure = null;
$http->getConfig('handler')->setHandler(function ($request, $options) use (&$calls, &$failure, $db) {
    if ($options['connect_timeout'] !== 1 || $options['timeout'] !== 2) {
        throw new RuntimeException('Unexpected Pusher request timeouts');
    }
    if ($failure) {
        throw $failure;
    }
    if ($request->getMethod() === 'GET') {
        $calls[] = [$db->transactionLevel(), 'channels'];

        return Create::promiseFor(new Response(200, [], '{"channels":{"private-user1":{},"private-user90":{}}}'));
    }
    $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    $calls[] = [$db->transactionLevel(), $payload['name'], $payload['channels'] ?? [$payload['channel']]];

    return Create::promiseFor(new Response(200, [], '{}'));
});
$broadcast = fn () => $c->make('events')->dispatch(new Posted($post, $post->user));
$notify = fn () => $driver->send(new NewPostBlueprint($post), [User::findOrFail(90)]);
foreach ([false, true] as $commit) {
    $db->beginTransaction();
    $db->transaction($broadcast);
    $db->transaction($notify);
    if ($calls) {
        throw new RuntimeException('Pusher request before outer commit');
    }
    if ($commit) {
        $db->commit();
    } else {
        $db->rollBack();
    }
}
if ($calls !== [[0, 'newPost', ['public']], [0, 'notification', ['private-user90']]]) {
    throw new RuntimeException('Unexpected post-commit deliveries: '.json_encode($calls));
}
// Only the author/admin may receive a broadcast for this hidden post.
$calls = [];
$db->table('posts')->where('id', $post->id)->update(['hidden_at' => new DateTimeImmutable()]);
try {
    $post->refresh();
    $broadcast();
    if ($calls !== [[0, 'channels'], [0, 'newPost', ['private-user1']]]) {
        throw new RuntimeException('Private broadcast leaked: '.json_encode($calls));
    }
} finally {
    $db->table('posts')->where('id', $post->id)->update(['hidden_at' => null]);
    $post->refresh();
}
echo "Private channel visibility passed\n";
foreach ([$broadcast, $notify] as $send) {
    foreach ([new LogicException(), new ApiErrorException('denied', 403)] as $failure) {
        try {
            $send();
        } catch (Throwable $error) {
            if ($error === $failure) {
                continue;
            }
            throw $error;
        }
        throw new RuntimeException('Pusher swallowed a non-transport failure');
    }
}
echo "Pusher: connect 1s, total 2s, rollback silent, post and notification after commit, logic and 403 propagated\n";
