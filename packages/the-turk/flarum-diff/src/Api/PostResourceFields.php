<?php

namespace TheTurk\Diff\Api;

use Flarum\Api\Schema;
use Flarum\Extension\ExtensionManager;
use Flarum\Http\RequestUtil;
use Flarum\Post\Post;
use TheTurk\Diff\Models\Diff;
use Tobyz\JsonApiServer\Context;

class PostResourceFields
{
    public function __construct(protected ExtensionManager $extensions)
    {
    }

    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('canViewEditHistory')
                ->get(function (Post $post, Context $context) {
                    $actor = RequestUtil::getActor($context->request);
                    if (! $actor->can('viewEditHistory')) {
                        return false;
                    }

                    if ($this->extensions->isEnabled('kvothe-reply-to-see')) {
                        if ($actor->isGuest()) {
                            return false;
                        }
                        $participants = $post->discussion->participants()->pluck('id')->all();

                        return in_array($actor->id, $participants);
                    }

                    return true;
                }),

            Schema\Boolean::make('canDeleteEditHistory')
                ->get(function (Post $post, Context $context) {
                    $actor = RequestUtil::getActor($context->request);

                    return $actor->can('deleteEditHistory')
                        || ($actor->id === $post->user_id && $actor->can('selfDeleteEditHistory'));
                }),

            Schema\Boolean::make('canRollbackEditHistory')
                ->get(function (Post $post, Context $context) {
                    $actor = RequestUtil::getActor($context->request);

                    return $actor->can('rollbackEditHistory')
                        || ($actor->id === $post->user_id && $actor->can('selfRollbackEditHistory'));
                }),

            Schema\Integer::make('revisionCount')
                ->get(fn (Post $post) => (int) Diff::where('post_id', $post->id)->max('revision')),
        ];
    }
}
