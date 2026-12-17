<?php

namespace TheTurk\Diff\Api\Handlers;

use TheTurk\Diff\Commands\DeleteDiff;
use TheTurk\Diff\Commands\DeleteDiffHandler as DeleteDiffCommandHandler;
use Flarum\Http\RequestUtil;
use Flarum\Post\Post;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TheTurk\Diff\Models\Diff;

class DeleteDiffHandler implements RequestHandlerInterface
{
    public function __construct(protected DeleteDiffCommandHandler $command) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $id = (int) ($request->getAttribute('routeParameters')['id'] ?? 0);
        $diff = Diff::find($id);

        if (! $diff) {
            return new JsonResponse(['errors' => [['status' => '404', 'code' => 'not_found']]], 404);
        }

        $post = Post::whereVisibleTo($actor)->find($diff->post_id);
        if (! $post) {
            return new JsonResponse(['errors' => [['status' => '404', 'code' => 'not_found']]], 404);
        }

        $isSelf = $actor->id === $diff->actor_id;
        $allowed = $actor->can('deleteEditHistory') || ($isSelf && $actor->can('selfDeleteEditHistory'));
        if (! $allowed) {
            return new JsonResponse(['errors' => [['status' => '403', 'code' => 'permission_denied']]], 403);
        }

        $this->command->handle(new DeleteDiff($actor, $diff->id));

        return new JsonResponse(null, 204);
    }
}
