<?php

namespace Hikarilan\FlarumPasskeyLogin\Middleware;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class ErrorHandler implements MiddlewareInterface
{
    private array $appliedRoutes = [
        '/authorization/passkey/registration',
        '/authorization/passkey/registration/options',
        '/authorization/passkey/assertion',
        '/authorization/passkey/assertion/options',
        '/api/passkeys',
        '/api/passkeys/*'
    ];

    public function __construct(private LoggerInterface $logger)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // make this middleware only work for the specified routes
        $path = $request->getUri()->getPath();
        $find = false;
        foreach ($this->appliedRoutes as $route) {
            if (preg_match('/^' . str_replace('/', '\/', $route) . '$/', $path)) {
                $find = true;
                break;
            }
        }

        if (!$find) {
            return $handler->handle($request);
        }

        try {
            return $handler->handle($request);
        } catch (Throwable $e) {
            $requestId = $this->resolveRequestId($request);
            $this->logger->error('Passkey route exception', [
                'request_id' => $requestId,
                'method' => $request->getMethod(),
                'path' => $path,
                'route' => (string) $request->getAttribute('routeName', ''),
                'exception' => get_class($e),
                'code' => $e->getCode(),
                'file' => basename($e->getFile()),
                'line' => $e->getLine(),
                'message' => $this->sanitizeMessage($e->getMessage()),
            ]);

            return new JsonResponse([
                'error_msg' => 'Passkey request failed.',
            ], 500, ['X-Request-Id' => $requestId]);
        }
    }

    private function resolveRequestId(ServerRequestInterface $request): string
    {
        $header = trim($request->getHeaderLine('X-Request-Id'));
        if ($header !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $header)) {
            return $header;
        }

        return bin2hex(random_bytes(8));
    }

    private function sanitizeMessage(string $message): string
    {
        $singleLine = trim((string) preg_replace('/[\r\n\t]+/', ' ', $message));
        // Redact long hex/base64/token-like substrings so challenges or credentials never enter logs.
        $redacted = (string) preg_replace('/[A-Za-z0-9+\/_=-]{32,}/', '[REDACTED]', $singleLine);
        if (strlen($redacted) > 240) {
            return substr($redacted, 0, 240) . '...';
        }

        return $redacted;
    }
}
