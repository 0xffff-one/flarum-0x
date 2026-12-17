<?php

declare(strict_types=1);

namespace Hikarilan\FlarumPasskeyLogin\Api\Handlers;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Hikarilan\FlarumPasskeyLogin\Models\Passkey;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ShowPasskeyHandler implements RequestHandlerInterface
{
    use PasskeyJson;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        /** @var Passkey $passkey */
        $passkey = Passkey::query()->findOrFail(((array) $request->getAttribute('routeParameters', []))['id'] ?? '');

        if ((int) $passkey->user_id !== (int) $actor->id) {
            throw new ValidationException(['passkey' => 'You are not allowed to access this passkey.']);
        }

        return new JsonResponse(['data' => $this->passkeyResource($passkey)]);
    }
}
