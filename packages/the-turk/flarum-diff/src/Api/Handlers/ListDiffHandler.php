<?php

namespace TheTurk\Diff\Api\Handlers;

use Flarum\Extension\ExtensionManager;
use Flarum\Http\RequestUtil;
use Flarum\Http\SlugManager;
use Flarum\Http\UrlGenerator;
use Flarum\Post\Post;
use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TheTurk\Diff\Api\DiffPresenter;
use TheTurk\Diff\Models\Diff;

/**
 * GET /api/diff?id=<postId>[&page[offset]=..&page[limit]=..]
 *
 * Flarum 2.x PSR-15 replacement for the removed AbstractListController.
 * Keeps the 1.x wire contract: JSON:API document with `diff` resources.
 */
class ListDiffHandler implements RequestHandlerInterface
{
    public function __construct(
        protected UrlGenerator $url,
        protected ExtensionManager $extensions,
        protected DiffPresenter $presenter,
        protected SlugManager $slugManager
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $query = $request->getQueryParams();
        $postId = (int) ($query['id'] ?? 0);

        // Hidden/unapproved posts and posts in discussions the actor cannot see
        // must look like a missing post, not like a permission probe.
        $post = Post::whereVisibleTo($actor)->find($postId);

        if (! $post) {
            return $this->error(404, 'not_found');
        }

        if (! $actor->can('viewEditHistory')) {
            return $this->error(403, 'permission_denied');
        }

        // kvothe/reply-to-see: history is only visible to users who replied.
        if ($this->extensions->isEnabled('kvothe-reply-to-see')) {
            $participants = $post->discussion->participants()->pluck('id')->all();
            if ($actor->isGuest() || ! in_array($actor->id, $participants)) {
                return $this->error(403, 'permission_denied');
            }
        }

        $page = (array) ($query['page'] ?? []);
        $limit = max(1, min(50, (int) ($page['limit'] ?? 10)));
        $offset = max(0, (int) ($page['offset'] ?? 0));

        $rows = Diff::where('post_id', $post->id)
            ->orderBy('revision', 'desc')
            ->offset($offset)
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows->pop();
        }

        $data = [];
        $included = [];
        $users = [];

        foreach ($rows as $diff) {
            $attributes = $this->presenter->attributes($diff);

            $relationships = [];
            foreach (['actor' => 'actor_id', 'deletedUser' => 'deleted_user_id', 'rollbackedUser' => 'rollbacked_user_id'] as $name => $column) {
                $id = $diff->{$column};
                $relationships[$name] = ['data' => $id ? ['type' => 'users', 'id' => (string) $id] : null];
                if ($id) {
                    $users[$id] = true;
                }
            }

            $data[] = [
                'type' => 'diff',
                'id' => (string) $diff->id,
                'attributes' => $attributes,
                'relationships' => $relationships,
            ];
        }

        if ($users) {
            $userRows = User::whereIn('id', array_keys($users))->get();
            $slugDriver = $this->slugManager->forResource(User::class);
            foreach ($userRows as $user) {
                $included[] = [
                    'type' => 'users',
                    'id' => (string) $user->id,
                    'attributes' => [
                        'username' => $user->username,
                        'displayName' => $user->display_name,
                        'avatarUrl' => $user->avatar_url,
                        'avatarSrcset' => $user->avatar_srcset,
                        'slug' => $slugDriver->toSlug($user),
                    ],
                ];
            }
        }

        $base = $this->url->to('api')->route('diff.index');
        $link = static fn (int $start) => $base.'?'.http_build_query([
            'id' => $postId,
            'page' => ['offset' => $start, 'limit' => $limit],
        ], '', '&', PHP_QUERY_RFC3986);
        $links = ['first' => $link(0)];
        if ($offset > 0) {
            $links['prev'] = $link(max(0, $offset - $limit));
        }
        if ($hasMore) {
            $links['next'] = $link($offset + $limit);
        }

        return new JsonResponse([
            'data' => $data,
            'included' => $included,
            'links' => $links,
            'meta' => ['moreResults' => $hasMore],
        ]);
    }

    protected function error(int $status, string $code): JsonResponse
    {
        return new JsonResponse([
            'errors' => [[
                'status' => (string) $status,
                'code' => $code,
            ]],
        ], $status);
    }
}
