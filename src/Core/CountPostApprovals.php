<?php

/*
 * This file is part of fof/first-post-approval.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Flarum0x\Core;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Post\Post;
use Flarum\User\User;

final class CountPostApprovals extends \FoF\FirstPostApproval\Listeners\CountPostApprovals
{
    public function handle(PostWasApproved $event): void
    {
        $post = $event->post;

        if (! $post->user_id) {
            return;
        }

        // Do not count posts if they were hidden (which approves them).
        if ($post->hidden_at !== null) {
            return;
        }

        $column = $post->number == 1
            ? 'first_discussion_approval_count'
            : 'first_post_approval_count';

        // Claim and increment atomically. Under concurrency the posts row lock
        // makes exactly one UPDATE report an affected row, and the increment is
        // committed with the claim.
        $post->getConnection()->transaction(function () use ($post, $column) {
            $claimed = Post::query()
                ->whereKey($post->id)
                ->whereNull('hidden_at')
                ->whereNull('first_post_approval_counted')
                ->update(['first_post_approval_counted' => 1]);

            if ($claimed !== 1) {
                return;
            }

            User::query()->whereKey($post->user_id)->where($column, '<', 255)->increment($column);
        });
    }
}
