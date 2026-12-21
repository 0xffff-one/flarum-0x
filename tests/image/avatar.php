<?php

declare(strict_types=1);

use Flarum\Api\Client;
use Flarum\Forum\Auth\Registration;
use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Flarum0x\Security\AvatarSettings;
use Flarum0x\Security\DisabledAvatarDownloader;
use FoF\OAuth\Avatar\AvatarDownloader;
use FoF\OAuth\Controllers\AuthController;
use FoF\OAuth\Jobs\ApplyProviderAvatar;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Laminas\Diactoros\ServerRequest;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;

// Run under CLI with these two PHP DNS functions disabled. The replacements
// count attempts even when provider code catches or suppresses a failure.
if (function_exists('dns_get_record') || function_exists('gethostbynamel')) {
    throw new RuntimeException('Missing isolated DNS probes');
}
if (!function_exists('dns_get_record')) {
    function dns_get_record(...$args): array
    {
        ++$GLOBALS['dnsAttempts'];

        return [];
    }
    function gethostbynamel(...$args): array
    {
        ++$GLOBALS['dnsAttempts'];

        return [];
    }
}
$dnsAttempts = 0;
dns_get_record('fixture.invalid');
gethostbynamel('fixture.invalid');
if ($dnsAttempts !== 2) {
    throw new RuntimeException('DNS probes not active');
}
$dnsAttempts = 0;

$c = (require "site.php")->bootApp()->getContainer();
const AVATAR = 'http://127.0.0.1:18765/avatar.png';

// Replace the identity provider only. Run FoF's real post-exchange controller.
final class FixtureOAuth extends AuthController
{
    public int $avatarLookups = 0;

    protected function getProviderName(): string
    {
        return 'fixture';
    }

    protected function setSuggestions(Registration $registration, ResourceOwnerInterface $user, string $token): void
    {
        $registration->provideTrustedEmail($user->toArray()['email'])
            ->provideAvatar(AVATAR)->provideAvatar2x(AVATAR)->provideAvatar3x(AVATAR);
    }

    protected function providerAvatarUrl(ResourceOwnerInterface $resourceOwner, string $token): ?string
    {
        ++$this->avatarLookups;

        return AVATAR;
    }

    public function finish(string $id, string $email, ?User $actor = null): void
    {
        $session = new Store('test', new ArraySessionHandler(5));
        $session->start();
        if ($actor) {
            $this->put(self::SESSION_LINKTO, $actor->id, $session);
        }
        $response = $this->handleOAuthResponse(
            RequestUtil::withActor(new ServerRequest(), $actor ?? new Guest()),
            new AccessToken(['access_token' => 'synthetic']),
            new GenericResourceOwner(compact('id', 'email'), 'id'),
            $session
        );
        if ($response->getStatusCode() !== 302) {
            throw new RuntimeException('OAuth redirect missing');
        }
    }
}

$db = $c->make('db')->connection();
$settings = $c->make(SettingsRepositoryInterface::class);
$downloader = $c->make(AvatarDownloader::class);
$before = file_get_contents('/tmp/media-requests');
$db->beginTransaction();
try {
    $settings->set(AvatarSettings::KEY, '0');
    if ($settings->get(AvatarSettings::KEY) !== '1' || $settings->all()[AvatarSettings::KEY] !== '1'
        || !$downloader instanceof DisabledAvatarDownloader || $downloader->download(AVATAR) !== null) {
        throw new RuntimeException('Remote avatars enabled');
    }
    $controller = $c->make(FixtureOAuth::class);
    foreach (['NewOAuth', 'OldOAuth'] as $username) {
        $email = strtolower($username).'@example.invalid';
        $controller->finish($username, $email);
        $token = RegistrationToken::where('identifier', $username)->firstOrFail();
        if ($token->getRawOriginal('user_attributes') === null
            || json_decode($token->getRawOriginal('user_attributes'), true) !== ['email' => $email]) {
            throw new RuntimeException('Creating hook did not sanitize persisted attributes');
        }
        if ($username === 'OldOAuth') {
            $dirty = ['email' => $email, 'avatar_url' => AVATAR, 'avatar_url_2x' => AVATAR, 'avatar_url_3x' => AVATAR];
            $db->table('registration_tokens')->where('token', $token->token)->update(['user_attributes' => json_encode($dirty)]);
            $token = RegistrationToken::validOrFail($token->token);
            if ($token->user_attributes !== ['email' => $email] || !str_contains($token->getRawOriginal('user_attributes'), 'avatar_url')) {
                throw new RuntimeException('Retrieved hook failed');
            }
        }
        $response = $c->make(Client::class)->withActor(new Guest())->withoutErrorHandling()->withBody([
            'data' => ['type' => 'users', 'attributes' => ['username' => $username, 'token' => $token->token]],
        ])->post('/users');
        if ($response->getStatusCode() !== 201 || RegistrationToken::find($token->token)) {
            throw new RuntimeException('Registration failed');
        }
        $user = User::where('email', $email)->firstOrFail();
        if ($user->getRawOriginal('avatar_url') !== null || !$user->loginProviders()->where('identifier', $username)->exists()) {
            throw new RuntimeException('Unexpected registered user state');
        }
    }
    $controller->finish('manual', $email, $user);
    $controller->finish('automatic', $email);
    if ($controller->avatarLookups !== 0 || $user->loginProviders()->whereIn('identifier', ['manual', 'automatic'])->count() !== 2) {
        throw new RuntimeException('OAuth association failed or requested provider avatar');
    }
    $job = unserialize(serialize(new ApplyProviderAvatar($user->id, AVATAR)));
    $c->make(Illuminate\Contracts\Queue\Queue::class)->push($job);
    if ($dnsAttempts !== 0 || $user->refresh()->getRawOriginal('avatar_url') !== null || file_get_contents('/tmp/media-requests') !== $before) {
        throw new RuntimeException('Unexpected avatar download');
    }
    echo "OAuth: new and persisted token registrations, manual and automatic association, historical job, zero DNS and HTTP requests\n";
} finally {
    $db->rollBack();
}
