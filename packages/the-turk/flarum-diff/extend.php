<?php

/**
 * Diff Extension for Flarum.
 *
 * LICENSE: For the full copyright and license information,
 * please view the LICENSE file that was distributed
 * with this source code.
 */

namespace TheTurk\Diff;

use Flarum\Api\Serializer\BasicPostSerializer;
use Flarum\Api\Serializer\PostSerializer;
use Flarum\Extend;
use Flarum\Foundation\Paths;
use Flarum\Post\Post;
use Illuminate\Console\Scheduling\Event;
use TheTurk\Diff\Api\Controllers;
use TheTurk\Diff\Api\Serializers\DiffSerializer;
use TheTurk\Diff\Api\Serializers\SerializeDiffsOnPosts;
use TheTurk\Diff\Console\ArchiveCommand;
use TheTurk\Diff\Models\Diff;

$isFlarum2 = class_exists(\Flarum\Api\Resource\PostResource::class);

if ($isFlarum2) {
    // Flarum 2.x: the 1.x serializer/controller layer no longer exists, so the
    // same routes are served by PSR-15 handlers returning the JSON:API shape.
    return [
        (new Extend\Routes('api'))
            ->get('/diff', 'diff.index', \TheTurk\Diff\Api\Handlers\ListDiffHandler::class)
            ->delete('/diff/{id}', 'diff.delete', \TheTurk\Diff\Api\Handlers\DeleteDiffHandler::class)
            ->post('/diff/{id}', 'diff.rollback', \TheTurk\Diff\Api\Handlers\RollbackDiffHandler::class),

        (new Extend\Frontend('admin'))
            ->css(__DIR__.'/less/admin.less')
            ->js(__DIR__.'/js/dist-2.x/admin.js'),

        (new Extend\Frontend('forum'))
            ->css(__DIR__.'/less/forum.less')
            ->js(__DIR__.'/js/dist-2.x/forum.js'),

        (new Extend\Locales(__DIR__.'/locale')),

        (new Extend\Model(Post::class))
            ->hasMany('diff', Diff::class, 'post_id'),

        (new Extend\ApiResource(\Flarum\Api\Resource\PostResource::class))
            ->fields(\TheTurk\Diff\Api\PostResourceFields::class),

        (new Extend\Event())
            ->subscribe(Listeners\PostActions::class),

        (new Extend\Settings())
            ->serializeToForum('textFormattingForDiffPreviews', 'the-turk-diff.textFormatting', 'boolVal', true),

        (new Extend\User())
            ->registerPreference('diffRenderer', 'strval', 'sideBySide'),

        (new Extend\Console())
            ->command(Console\ArchiveCommand::class)
            ->schedule(Console\ArchiveCommand::class, function (Event $event) {
                /** @var Paths $paths */
                $paths = resolve(Paths::class);
                $event->weeklyOn(2, '2:00')
                    ->appendOutputTo($paths->storage.(DIRECTORY_SEPARATOR.'logs'.DIRECTORY_SEPARATOR.'diff-archive-task.log'));
            }),
    ];
}

return [
    (new Extend\Routes('api'))
        ->get('/diff', 'diff.index', Controllers\ListDiffController::class)
        ->delete('/diff/{id}', 'diff.delete', Controllers\DeleteDiffController::class)
        ->post('/diff/{id}', 'diff.rollback', Controllers\RollbackToDiffController::class),

    (new Extend\Frontend('admin'))
        ->css(__DIR__.'/less/admin.less')
        ->js(__DIR__.'/js/dist/admin.js'),

    (new Extend\Frontend('forum'))
        ->css(__DIR__.'/less/forum.less')
        ->js(__DIR__.'/js/dist/forum.js'),

    (new Extend\Locales(__DIR__.'/locale')),

    (new Extend\Model(Post::class))
        ->hasMany('diff', Diff::class, 'post_id'),

    (new Extend\Event())
        ->subscribe(Listeners\PostActions::class),

    (new Extend\Console())
        ->command(ArchiveCommand::class)
        ->schedule(ArchiveCommand::class, function (Event $event) {
            /** @var Paths $paths */
            $paths = resolve(Paths::class);
            $event->weeklyOn(2, '2:00')
                ->appendOutputTo($paths->storage.(DIRECTORY_SEPARATOR.'logs'.DIRECTORY_SEPARATOR.'diff-archive-task.log'));
        }),

    (new Extend\ApiSerializer(BasicPostSerializer::class))
        ->hasMany('diff', DiffSerializer::class),

    (new Extend\ApiSerializer(PostSerializer::class))
        ->attributes(SerializeDiffsOnPosts::class),

    (new Extend\Settings())
        ->serializeToForum('textFormattingForDiffPreviews', 'the-turk-diff.textFormatting', 'boolVal', true),

    (new Extend\User())
        ->registerPreference('diffRenderer', 'strval', 'sideBySide'),
];
