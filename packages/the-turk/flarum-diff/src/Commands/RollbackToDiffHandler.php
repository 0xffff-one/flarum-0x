<?php

namespace TheTurk\Diff\Commands;

use Carbon\Carbon;
use Flarum\Api\Client;
use Flarum\Post\Command\EditPost;
use Flarum\Post\PostRepository;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Contracts\Bus\Dispatcher;
use RuntimeException;
use TheTurk\Diff\Models\Diff;
use TheTurk\Diff\Repositories\DiffArchiveRepository;

class RollbackToDiffHandler
{
    public function __construct(
        protected PostRepository $posts,
        protected Dispatcher $bus,
        protected DiffArchiveRepository $diffArchive,
        protected Client $api
    ) {
    }

    public function handle(RollbackToDiff $command): Diff
    {
        $actor = $command->actor;
        $target = Diff::findOrFail($command->diffId);

        return $target->getConnection()->transaction(function () use ($actor, $target) {
            // Serialize rollbacks on this post before reading the revision tail.
            $post = $this->posts->queryVisibleTo($actor)->lockForUpdate()->findOrFail($target->post_id);
            if (!$actor->can('rollbackEditHistory')
                && !($actor->id === $post->user_id && $actor->can('selfRollbackEditHistory'))) {
                throw new PermissionDeniedException();
            }

            $history = Diff::where('post_id', $post->id);
            $diff = (clone $history)->whereNull('deleted_at')->lockForUpdate()->findOrFail($target->id);
            $content = $this->source($diff);
            if ($content === null || $content === $post->content) {
                return $diff;
            }

            $next = (int) $history->max('revision') + 1;
            $data = ['attributes' => ['content' => $content]];
            if (class_exists(EditPost::class)) {
                $this->bus->dispatch(new EditPost($post->id, $actor, $data));
            } else {
                // Use the 2.x resource's edit policy, validation and Saving/Revised hooks.
                $data += ['type' => 'posts', 'id' => (string) $post->id];
                $response = $this->api->withActor($actor)->withoutErrorHandling()
                    ->withBody(['data' => $data])->patch('/posts/'.$post->id);
                if ($response->getStatusCode() !== 200) {
                    throw new RuntimeException('Core rejected the rollback edit');
                }
            }

            // PostActions must have snapshotted the previous tail and appended a marker.
            // Fail the entire edit if history tracking was skipped.
            $previous = (clone $history)->where('revision', $next - 1)->firstOrFail();
            if ($this->source($previous) !== $post->content) {
                throw new RuntimeException('Rollback did not preserve the previous revision');
            }
            $marker = $history->where('revision', $next)->whereNull('content')
                ->where('actor_id', $actor->id)->firstOrFail();
            $diff->rollbacked_user_id = $actor->id;
            $diff->rollbacked_at = Carbon::now();
            $diff->rollbacked_to = $marker->id;
            if (!$diff->save()) {
                throw new RuntimeException('Could not record the rollback marker');
            }

            return $diff;
        });
    }

    private function source(Diff $diff): ?string
    {
        return $diff->archive_id === null
            ? $diff->content
            : $this->diffArchive->getArchivedContent($diff->archive_id, $diff->id);
    }
}
