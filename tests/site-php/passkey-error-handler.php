<?php

declare(strict_types=1);

require '/var/www/flarum/vendor/autoload.php';

use Hikarilan\FlarumPasskeyLogin\Middleware\ErrorHandler;
use Laminas\Diactoros\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;

function expect(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$records = [];
$logger = new class($records) extends AbstractLogger {
    public function __construct(private array &$records) {}
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
};

$middleware = new ErrorHandler($logger);

// 1. Passkey route throws -> generic 500 JSON to client, scrubbed diagnostic log to server logger
$secretToken = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
$req = (new ServerRequest([], [], 'http://127.0.0.1/authorization/passkey/registration/options', 'GET'))
    ->withHeader('X-Request-Id', 'req-passkey-123')
    ->withHeader('Cookie', 'flarum_session=super-secret-cookie')
    ->withAttribute('routeName', 'authorization.passkey.registration.options')
    ->withParsedBody(['credential' => 'top-secret-body']);

$throwingHandler = new class($secretToken) implements RequestHandlerInterface {
    public function __construct(private string $tok) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new \RuntimeException("Unknown parameter with token {$this->tok}\nsecond-line");
    }
};

$res = $middleware->process($req, $throwingHandler);
expect($res->getStatusCode() === 500, 'Expected HTTP 500');
expect($res->getHeaderLine('X-Request-Id') === 'req-passkey-123', 'Expected X-Request-Id echo');
$body = (string) $res->getBody();
expect($body === '{"error_msg":"Passkey request failed."}', "Client body must stay generic, got: {$body}");
expect(!str_contains($body, 'RuntimeException') && !str_contains($body, $secretToken), 'Client body leaked internals');

expect(count($records) === 1, 'Expected exactly 1 server error log');
$log = $records[0];
expect($log['level'] === 'error', 'Expected error log level');
expect($log['context']['request_id'] === 'req-passkey-123', 'request_id mismatch');
expect($log['context']['path'] === '/authorization/passkey/registration/options', 'path mismatch');
expect($log['context']['route'] === 'authorization.passkey.registration.options', 'route mismatch');
expect($log['context']['exception'] === 'RuntimeException', 'exception class mismatch');
expect(str_contains($log['context']['message'], '[REDACTED]'), 'Long token in exception message must be redacted');
$serialized = json_encode($log);
expect(!str_contains($serialized, $secretToken), 'Raw token leaked into server log');
expect(!str_contains($serialized, 'super-secret-cookie'), 'Cookie leaked into server log');
expect(!str_contains($serialized, 'top-secret-body'), 'Request body leaked into server log');

// 2. Non-passkey route is NOT swallowed
$otherReq = new ServerRequest([], [], 'http://127.0.0.1/api/discussions', 'GET');
$reThrown = false;
try {
    $middleware->process($otherReq, $throwingHandler);
} catch (\RuntimeException) {
    $reThrown = true;
}
expect($reThrown, 'Non-passkey route exception must not be swallowed');
expect(count($records) === 1, 'Non-passkey route must not log via passkey ErrorHandler');

echo "passkey-error-handler unit tests passed (2/2)\n";
