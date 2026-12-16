<?php

declare(strict_types=1);

/*
 * Offline regression checks for the PWA Web Push path.
 *
 * These checks never leave the machine: the push service is replaced by a
 * Guzzle MockHandler, so every "delivery" is a synthetic response. They cover
 * the parts of the Web Push stack that the dependency upgrade touched:
 *
 *   1. the installed dependency graph (web-token/jwt-library 4.x, no abandoned
 *      web-token/jwt-* v2 packages),
 *   2. VAPID signing with the base64 keys already stored in the PWA settings,
 *   3. payload encryption for both content encodings, decrypted back with the
 *      synthetic subscription key,
 *   4. the subscription pruning decision of the patched PushSender, including
 *      transport failures (no response at all).
 *
 * Run it inside the app image so it uses the same PHP extensions as production:
 *
 *   docker run --rm -v "$PWD":/app -w /app --entrypoint php \
 *     flarum-0x-app-prod:latest tests/webpush/offline-webpush-check.php
 */

use Askvortsov\FlarumPWA\PushSender;
use Askvortsov\FlarumPWA\Util;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

require __DIR__.'/../../vendor/autoload.php';

const FIXTURE_ENDPOINT = 'https://push.example.test/send/offline-check';
const FIXTURE_SUBJECT = 'https://forum.example.test';

// Synthetic VAPID key pair, stored the way the PWA extension stores it
// (standard base64) so that Util::url_encode() is exercised as in production.
const FIXTURE_VAPID_PUBLIC = 'BBkaeOuW3GZymAaBvveSb/jmgFYmeNKMhZhtxKPl4X/KsAFJLH7steYGnlLvaT/EJvOY4XvRNbx+sNsO9t904wI=';
const FIXTURE_VAPID_PRIVATE = 'eKP0PKnXpszNNe7E6UDYywhQczXnq/Plu5emGdiMmPg=';

$failures = 0;
$checks = 0;

function check(string $label, bool $condition, string $detail = ''): void
{
    global $failures, $checks;

    $checks++;

    if ($condition) {
        echo "PASS  $label\n";

        return;
    }

    $failures++;
    echo "FAIL  $label".($detail !== '' ? " ($detail)" : '')."\n";
}

/**
 * @param mixed $actual
 * @param mixed $expected
 */
function checkSame(string $label, $expected, $actual): void
{
    check($label, $expected === $actual, 'expected '.var_export($expected, true).', got '.var_export($actual, true));
}

function b64uEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), ['+' => '-', '/' => '_']), '=');
}

function b64uDecode(string $data): string
{
    return base64_decode(strtr($data, ['-' => '+', '_' => '/']), true);
}

function hkdf(string $salt, string $ikm, string $info, int $length): string
{
    $prk = hash_hmac('sha256', $ikm, $salt, true);

    return substr(hash_hmac('sha256', $info.chr(1), $prk, true), 0, $length);
}

function ecPointToPem(string $rawPoint): string
{
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$rawPoint;

    return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
}

/**
 * JWS carries ECDSA signatures as r||s; OpenSSL wants a DER SEQUENCE of the two integers.
 */
function rawSignatureToDer(string $rawSignature): string
{
    $encodeInteger = static function (string $integer): string {
        $integer = ltrim($integer, "\0");

        if ($integer === '' || ord($integer[0]) > 0x7F) {
            $integer = "\0".$integer;
        }

        return "\x02".chr(strlen($integer)).$integer;
    };

    $integers = $encodeInteger(substr($rawSignature, 0, 32)).$encodeInteger(substr($rawSignature, 32, 32));

    return "\x30".chr(strlen($integers)).$integers;
}

function padTo32(string $bytes): string
{
    return str_pad($bytes, 32, "\0", STR_PAD_LEFT);
}

/**
 * @return array{0: resource, 1: string, 2: string}
 */
function createSubscriptionKeyPair(): array
{
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);

    if ($key === false) {
        throw new RuntimeException('Unable to create the synthetic subscription key pair.');
    }

    $details = openssl_pkey_get_details($key);
    $publicKey = "\x04".padTo32($details['ec']['x']).padTo32($details['ec']['y']);

    return [$key, $publicKey, $details['ec']['d']];
}

/**
 * @param resource $privateKey
 */
function ecdhSecret($privateKey, string $peerPublicKey): string
{
    $secret = openssl_pkey_derive(ecPointToPem($peerPublicKey), $privateKey);

    if ($secret === false) {
        throw new RuntimeException('Unable to derive the shared secret.');
    }

    return $secret;
}

/**
 * @param resource $privateKey
 */
function decryptAesGcm(string $body, array $headers, string $userPublicKey, string $authSecret, $privateKey): string
{
    preg_match('/(?:^|;)\s*dh=([^;]+)/', $headers['crypto-key'], $dhMatch);
    preg_match('/(?:^|;)\s*salt=([^;,]+)/', $headers['encryption'], $saltMatch);

    $serverPublicKey = b64uDecode($dhMatch[1]);
    $salt = b64uDecode($saltMatch[1]);

    $secret = ecdhSecret($privateKey, $serverPublicKey);
    $ikm = hkdf($authSecret, $secret, 'Content-Encoding: auth'."\0", 32);
    $length = chr(0).'A';
    $context = chr(0).$length.$userPublicKey.$length.$serverPublicKey;

    $cek = hkdf($salt, $ikm, 'Content-Encoding: aesgcm'."\0".'P-256'.$context, 16);
    $nonce = hkdf($salt, $ikm, 'Content-Encoding: nonce'."\0".'P-256'.$context, 12);

    $tag = substr($body, -16);
    $plain = openssl_decrypt(substr($body, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

    if ($plain === false) {
        throw new RuntimeException('Unable to decrypt the aesgcm payload.');
    }

    $paddingLength = unpack('n', substr($plain, 0, 2))[1];

    return substr($plain, 2 + $paddingLength);
}

/**
 * @param resource $privateKey
 */
function decryptAes128Gcm(string $body, string $userPublicKey, string $authSecret, $privateKey): string
{
    $salt = substr($body, 0, 16);
    $idLength = ord($body[20]);
    $serverPublicKey = substr($body, 21, $idLength);
    $cipherText = substr($body, 21 + $idLength);

    $secret = ecdhSecret($privateKey, $serverPublicKey);
    $ikm = hkdf($authSecret, $secret, "WebPush: info\0".$userPublicKey.$serverPublicKey, 32);

    $cek = hkdf($salt, $ikm, "Content-Encoding: aes128gcm\0", 16);
    $nonce = hkdf($salt, $ikm, "Content-Encoding: nonce\0", 12);

    $tag = substr($cipherText, -16);
    $plain = openssl_decrypt(substr($cipherText, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

    if ($plain === false) {
        throw new RuntimeException('Unable to decrypt the aes128gcm payload.');
    }

    return rtrim(rtrim($plain, "\0"), "\x02");
}

/**
 * @param array<int, Response|\Throwable> $queue
 * @return array{0: WebPush, 1: \ArrayObject<int, array{request: \Psr\Http\Message\RequestInterface}>}
 */
function createOfflineWebPush(array $queue, array $vapidKeys): array
{
    // An ArrayObject keeps the request log reachable after this function returns.
    $history = new ArrayObject();
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($history));

    $webPush = new WebPush(
        [
            'VAPID' => [
                'subject' => FIXTURE_SUBJECT,
                'publicKey' => Util::url_encode($vapidKeys['public']),
                'privateKey' => Util::url_encode($vapidKeys['private']),
            ],
        ],
        [],
        30,
        ['handler' => $stack]
    );
    $webPush->setReuseVAPIDHeaders(true);
    $webPush->setAutomaticPadding(false);

    return [$webPush, $history];
}

/**
 * Deliver one notification against the synthetic push service.
 *
 * @param array<int, Response|\Throwable> $queue
 * @return array{report: MessageSentReport, request: \Psr\Http\Message\RequestInterface|null}
 */
function deliver(array $queue, Subscription $subscription, string $payload, array $vapidKeys): array
{
    [$webPush, $history] = createOfflineWebPush($queue, $vapidKeys);
    $webPush->queueNotification($subscription, $payload, ['topic' => 'offline-check']);
    $reports = iterator_to_array($webPush->flush(), false);

    return [
        'report' => $reports[0],
        'request' => $history[0]['request'] ?? null,
    ];
}

function pushSenderPruningDecision(?int $statusCode): bool
{
    $reflection = new ReflectionClass(PushSender::class);
    $sender = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('shouldDeleteSubscription');

    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }

    return $method->invoke($sender, $statusCode);
}

// ---------------------------------------------------------------------------
// 1. Dependency graph
// ---------------------------------------------------------------------------

$lock = json_decode(file_get_contents(__DIR__.'/../../composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$locked = [];

foreach ($lock['packages'] as $package) {
    $locked[$package['name']] = $package['version'];
}

check('web-token/jwt-library is installed', isset($locked['web-token/jwt-library']));
check(
    'web-token/jwt-library is at least 4.3.1',
    isset($locked['web-token/jwt-library']) && version_compare(ltrim($locked['web-token/jwt-library'], 'v'), '4.3.1', '>='),
    $locked['web-token/jwt-library'] ?? 'missing'
);

foreach (['jwt-core', 'jwt-key-mgmt', 'jwt-signature', 'jwt-signature-algorithm-ecdsa', 'jwt-util-ecc'] as $legacy) {
    check("abandoned web-token/$legacy is gone", ! isset($locked["web-token/$legacy"]));
}

check(
    'minishlink/web-push is at least 9.0.4',
    isset($locked['minishlink/web-push']) && version_compare(ltrim($locked['minishlink/web-push'], 'v'), '9.0.4', '>='),
    $locked['minishlink/web-push'] ?? 'missing'
);

// ---------------------------------------------------------------------------
// 2. VAPID signing with the keys stored in the PWA settings
// ---------------------------------------------------------------------------

$vapidKeys = ['public' => FIXTURE_VAPID_PUBLIC, 'private' => FIXTURE_VAPID_PRIVATE];
$vapidPublicKey = b64uDecode(Util::url_encode($vapidKeys['public']));
$vapidPrivateKey = b64uDecode(Util::url_encode($vapidKeys['private']));

checkSame('stored VAPID public key is a P-256 point', 65, strlen($vapidPublicKey));
checkSame('stored VAPID private key is a P-256 scalar', 32, strlen($vapidPrivateKey));

[$subscriptionKey, $userPublicKey] = createSubscriptionKeyPair();
$authSecret = random_bytes(16);
$subscription = Subscription::create([
    'endpoint' => FIXTURE_ENDPOINT,
    'keys' => ['p256dh' => b64uEncode($userPublicKey), 'auth' => b64uEncode($authSecret)],
]);

$payload = json_encode(['title' => 'Offline check', 'content' => 'synthetic', 'link' => FIXTURE_SUBJECT]);
$delivered = deliver([new Response(201)], $subscription, $payload, $vapidKeys);
$report = $delivered['report'];
$request = $delivered['request'];

check('synthetic delivery reports success', $report->isSuccess());
checkSame('synthetic delivery status', 201, $report->getResponse()->getStatusCode());
check('synthetic delivery captured one request', $request !== null);
$authorization = $request->getHeaderLine('Authorization');
check('request carries a VAPID authorization header', str_starts_with($authorization, 'WebPush '), $authorization);
checkSame('request topic header', 'offline-check', $request->getHeaderLine('Topic'));
checkSame('request TTL header', '2419200', $request->getHeaderLine('TTL'));

$jwt = substr($authorization, strlen('WebPush '));
[$jwtHeader, $jwtPayload, $jwtSignature] = array_pad(explode('.', $jwt), 3, '');
$decodedHeader = json_decode(b64uDecode($jwtHeader), true);
$decodedPayload = json_decode(b64uDecode($jwtPayload), true);

checkSame('VAPID JWT header', ['typ' => 'JWT', 'alg' => 'ES256'], $decodedHeader);
checkSame('VAPID JWT audience', 'https://push.example.test', $decodedPayload['aud'] ?? null);
checkSame('VAPID JWT subject', FIXTURE_SUBJECT, $decodedPayload['sub'] ?? null);
check(
    'VAPID JWT expires within 24 hours',
    isset($decodedPayload['exp']) && $decodedPayload['exp'] > time() && $decodedPayload['exp'] <= time() + 86400
);

preg_match('/p256ecdsa=([A-Za-z0-9_-]+)/', $request->getHeaderLine('Crypto-Key'), $vapidKeyMatch);
checkSame('VAPID header key matches the stored public key', Util::url_encode($vapidKeys['public']), $vapidKeyMatch[1] ?? null);
checkSame(
    'VAPID JWT signature verifies with the stored public key',
    1,
    openssl_verify($jwtHeader.'.'.$jwtPayload, rawSignatureToDer(b64uDecode($jwtSignature)), ecPointToPem($vapidPublicKey), OPENSSL_ALGO_SHA256)
);

// ---------------------------------------------------------------------------
// 3. Payload encryption for both content encodings
// ---------------------------------------------------------------------------

$headers = [
    'encryption' => $request->getHeaderLine('Encryption'),
    'crypto-key' => $request->getHeaderLine('Crypto-Key'),
];
checkSame('aesgcm payload uses the aesgcm content encoding', 'aesgcm', $request->getHeaderLine('Content-Encoding'));
check(
    'aesgcm payload decrypts to the exact notification payload',
    decryptAesGcm((string) $request->getBody(), $headers, $userPublicKey, $authSecret, $subscriptionKey) === $payload
);

$subscription128 = Subscription::create([
    'endpoint' => FIXTURE_ENDPOINT,
    'keys' => ['p256dh' => b64uEncode($userPublicKey), 'auth' => b64uEncode($authSecret)],
    'contentEncoding' => 'aes128gcm',
]);
$reports128 = deliver([new Response(201)], $subscription128, $payload, $vapidKeys);
check('aes128gcm delivery reports success', $reports128['report']->isSuccess());
$request128 = $reports128['request'];
checkSame('aes128gcm content encoding header', 'aes128gcm', $request128->getHeaderLine('Content-Encoding'));
check(
    'aes128gcm payload decrypts to the exact notification payload',
    decryptAes128Gcm((string) $request128->getBody(), $userPublicKey, $authSecret, $subscriptionKey) === $payload
);

// ---------------------------------------------------------------------------
// 4. Subscription pruning decisions (patched PushSender)
// ---------------------------------------------------------------------------

checkSame('successful report keeps the subscription', false, pushSenderPruningDecision(201));
checkSame('400 keeps the subscription', false, pushSenderPruningDecision(400));
checkSame('401 (bad VAPID keys) keeps the subscription', false, pushSenderPruningDecision(401));
checkSame('403 (bad VAPID keys) keeps the subscription', false, pushSenderPruningDecision(403));
checkSame('404 prunes the subscription', true, pushSenderPruningDecision(404));
checkSame('410 prunes the subscription', true, pushSenderPruningDecision(410));
checkSame('429 keeps the subscription', false, pushSenderPruningDecision(429));
checkSame('500 keeps the subscription', false, pushSenderPruningDecision(500));
checkSame('transport failure without a response keeps the subscription', false, pushSenderPruningDecision(null));

foreach ([401, 403, 404, 410, 500] as $statusCode) {
    $report = deliver([new Response($statusCode)], $subscription, $payload, $vapidKeys)['report'];

    checkSame("HTTP $statusCode is reported as a failure", false, $report->isSuccess());
    checkSame("HTTP $statusCode report exposes its status", $statusCode, $report->getResponse()->getStatusCode());
    checkSame(
        "HTTP $statusCode pruning decision",
        in_array($statusCode, [404, 410], true),
        pushSenderPruningDecision($report->getResponse()?->getStatusCode())
    );
}

$transportReport = deliver([
    new ConnectException('synthetic transport failure', new Request('POST', FIXTURE_ENDPOINT)),
], $subscription, $payload, $vapidKeys)['report'];

check('transport failure is reported as a failure', ! $transportReport->isSuccess());
checkSame('transport failure has no response', null, $transportReport->getResponse());
checkSame(
    'transport failure pruning decision',
    false,
    pushSenderPruningDecision($transportReport->getResponse()?->getStatusCode())
);
check('transport failure keeps a readable reason', $transportReport->getReason() !== '');

$patchedSource = file_get_contents(__DIR__.'/../../vendor/askvortsov/flarum-pwa/src/PushSender.php');
check('patched PushSender no longer dereferences a null response', ! str_contains($patchedSource, 'getResponse()->getStatusCode()'));
check('patched PushSender routes failures through shouldDeleteSubscription', str_contains($patchedSource, 'shouldDeleteSubscription('));

// ---------------------------------------------------------------------------

echo "\n$checks checks, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
