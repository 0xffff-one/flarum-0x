<?php

declare(strict_types=1);

$container = (require 'site.php')->bootApp()->getContainer();
$db = $container->make('db')->connection();
$before = (int) $db->table('discussions')->where('id', 1)->value('allocated_number');
$postsBefore = (int) $db->table('posts')->where('discussion_id', 1)->count();

Flarum\Post\CommentPost::creating(static fn () => false);
$post = new Flarum\Post\CommentPost();
$post->discussion_id = 1;
$post->user_id = 1;
$post->content = 'Vetoed post';
$post->time = Illuminate\Support\Carbon::now();

try {
    $post->save();
    throw new RuntimeException('Expected vetoed post insertion to throw');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() !== 'Post insertion was vetoed') {
        throw $exception;
    }
}

$after = (int) $db->table('discussions')->where('id', 1)->value('allocated_number');
$postsAfter = (int) $db->table('posts')->where('discussion_id', 1)->count();
if ($after !== $before || $postsAfter !== $postsBefore) {
    throw new RuntimeException('Veto must roll back both post and allocated number');
}

echo "Vetoed insertion rolled back without consuming a post number\n";
