<?php

declare(strict_types=1);

namespace Hikarilan\FlarumPasskeyLogin\Api\Handlers;

use Flarum\Http\RequestUtil;
use Hikarilan\FlarumPasskeyLogin\Models\Passkey;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ListPasskeyHandler implements RequestHandlerInterface
{
    use PasskeyJson;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $data = Passkey::query()
            ->where('user_id', $actor->id)
            ->get()
            ->map(fn (Passkey $passkey) => $this->passkeyResource($passkey))
            ->all();

        return new JsonResponse(['data' => $data]);
    }
}
