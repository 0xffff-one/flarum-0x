<?php

namespace TheTurk\Diff\Api\Handlers;

use Flarum\Http\RequestUtil;
use Flarum\Post\Post;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TheTurk\Diff\Commands\RollbackToDiff;
use TheTurk\Diff\Commands\RollbackToDiffHandler as RollbackToDiffCommandHandler;
use TheTurk\Diff\Models\Diff;

class RollbackDiffHandler implements RequestHandlerInterface
{
    public function __construct(protected RollbackToDiffCommandHandler $command)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $id = (int) ($request->getAttribute('routeParameters')['id'] ?? 0);
        $diff = Diff::find($id);

        if (! $diff || $diff->deleted_at !== null || ($diff->content === null && $diff->archive_id === null)) {
            return new JsonResponse(['errors' => [['status' => '404', 'code' => 'not_found']]], 404);
        }

        $post = Post::whereVisibleTo($actor)->find($diff->post_id);
        if (! $post) {
            return new JsonResponse(['errors' => [['status' => '404', 'code' => 'not_found']]], 404);
        }

        $isSelf = $actor->id === $post->user_id;
        $allowed = $actor->can('rollbackEditHistory') || ($isSelf && $actor->can('selfRollbackEditHistory'));
        if (! $allowed) {
            return new JsonResponse(['errors' => [['status' => '403', 'code' => 'permission_denied']]], 403);
        }

        $this->command->handle(new RollbackToDiff($actor, $diff->id));

        return new JsonResponse([
            'data' => [
                'type' => 'diff',
                'id' => (string) $diff->id,
                'attributes' => ['revision' => (int) $diff->revision],
            ],
        ]);
    }
}
