<?php

declare(strict_types=1);

namespace Hikarilan\FlarumPasskeyLogin\Api\Handlers;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Hikarilan\FlarumPasskeyLogin\Models\Passkey;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class UpdatePasskeyHandler implements RequestHandlerInterface
{
    use PasskeyJson;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $data = (array) Arr::get((array) $request->getParsedBody(), 'data', []);
        $attributes = (array) Arr::get($data, 'attributes', []);
        $queryId = (string) ((array) $request->getAttribute('routeParameters', []))['id'] ?? '';
        $bodyId = (string) Arr::get($data, 'id', '');

        if ($queryId !== $bodyId) {
            throw new ValidationException(['passkey' => "It's very suspicious that the id in the query and the id in the body are mismatch."]);
        }

        /** @var Passkey $passkey */
        $passkey = Passkey::query()->findOrFail($bodyId);

        if ((int) $passkey->user_id !== (int) $actor->id) {
            throw new ValidationException(['passkey' => 'You are not allowed to update this passkey.']);
        }

        $passkey->alias = Arr::get($attributes, 'alias');
        $passkey->save();

        return new JsonResponse(['data' => $this->passkeyResource($passkey->fresh())]);
    }
}
