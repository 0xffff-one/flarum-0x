<?php

declare(strict_types=1);

use Flarum\Extension\ExtensionManager;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Pusher\Listener\PushNewPost;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Pusher\Pusher;

$container = (require 'site.php')->bootApp()->getContainer();
$post = CommentPost::where('discussion_id', 1)->where('number', 110)->firstOrFail();
$db = $post->getConnection();
$calls = [];
$client = new Client(['handler' => function ($request) use (&$calls, $db) {
    $calls[] = [$db->transactionLevel(), $request->getMethod()];

    return Create::promiseFor(new Response(200, [], '{}'));
}]);
$pusher = new Pusher('fixture', 'test', '1234', ['host' => '127.0.0.1'], $client);
$listener = new PushNewPost($pusher, $container->make(ExtensionManager::class));
foreach ([false, true] as $commit) {
    $db->beginTransaction();
    $db->transaction(fn () => $listener->handle(new Posted($post)));
    if ($calls) {
        throw new RuntimeException('Broadcast before outer commit');
    }
    if ($commit) {
        $db->commit();
    } else {
        $db->rollBack();
    }
}
if ($calls !== [[0, 'POST']]) {
    throw new RuntimeException('Expected one broadcast after commit and none on rollback');
}

echo "Pusher transaction boundaries passed\n";
