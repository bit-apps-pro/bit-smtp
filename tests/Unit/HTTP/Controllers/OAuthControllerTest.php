<?php

namespace BitApps\SMTP\Tests\Unit\HTTP\Controllers;

use BitApps\SMTP\Deps\BitApps\WPKit\Http\Request\Request;
use BitApps\SMTP\Deps\BitApps\WPKit\Http\Response;
use BitApps\SMTP\HTTP\Controllers\OAuthController;
use BitApps\SMTP\HTTP\Services\MailConfigService;
use BitApps\SMTP\Mail\Connections\Connection;
use BitApps\SMTP\Mail\Contracts\OAuth2ProviderInterface;
use BitApps\SMTP\Mail\Contracts\ProviderInterface;
use BitApps\SMTP\Mail\Contracts\TransportInterface;
use BitApps\SMTP\Mail\Http\ApiClient;
use BitApps\SMTP\Mail\Http\ApiResponse;
use BitApps\SMTP\Mail\OAuth\OAuthStateCodec;
use BitApps\SMTP\Mail\Providers\ProviderRegistry;
use BitApps\SMTP\Tests\BaseUnitTestCase;
use Brain\Monkey\Functions;
use Mockery;

/**
 * @internal
 *
 * @coversNothing
 */
class OAuthControllerTest extends BaseUnitTestCase
{
    private const CALLBACK_URL = 'https://site.test/bit-smtp/oauth/callback';

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    /**
     * @var ApiClient|Mockery\MockInterface
     */
    private $apiClient;

    /**
     * @var MailConfigService|Mockery\MockInterface
     */
    private $config;

    /**
     * @var ProviderRegistry|Mockery\MockInterface
     */
    private $registry;

    /**
     * @var OAuth2ProviderInterface|Mockery\MockInterface
     */
    private $transport;

    private CapturingOAuthController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('__')->returnArg(1);
        Functions\when('wp_salt')->justReturn('unit-test-salt');
        Functions\when('home_url')->justReturn(self::CALLBACK_URL);
        Functions\when('current_user_can')->justReturn(true);

        $this->apiClient = Mockery::mock(ApiClient::class);
        $this->config    = Mockery::mock(MailConfigService::class);
        $this->registry  = Mockery::mock(ProviderRegistry::class);

        $this->transport = Mockery::mock(TransportInterface::class, OAuth2ProviderInterface::class);

        $this->controller = new CapturingOAuthController($this->apiClient, $this->config, $this->registry);
    }

    public function testAuthorizeBuildsConsentUrlWithGoogleParamsAndValidState(): void
    {
        $connection = $this->gmailConnection();

        $this->registerGmailTransport();
        $this->transport->shouldReceive('authUrl')->once()->with($connection)->andReturn(self::AUTH_URL);
        $this->transport->shouldReceive('scopes')->andReturn([self::SCOPE]);
        $this->transport->shouldReceive('extraAuthParams')->andReturn(['access_type' => 'offline', 'prompt' => 'consent']);
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($connection);

        $this->controller->authorize($this->request(['connection_id' => 'conn_1', 'provider' => 'gmail']));

        $this->assertSame(Response::SUCCESS, Response::getStatus());
        $data = (array) Response::getData();

        $this->assertStringStartsWith(self::AUTH_URL . '?', $data['url']);
        parse_str(parse_url($data['url'], PHP_URL_QUERY), $query);

        $this->assertSame('CLIENT-123', $query['client_id']);
        $this->assertSame(self::CALLBACK_URL, $query['redirect_uri']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame(self::SCOPE, $query['scope']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('consent', $query['prompt']);
        $this->assertArrayNotHasKey('login_hint', $query);

        $decoded = OAuthStateCodec::decode($query['state']);
        $this->assertSame('conn_1', $decoded['connection_id']);
        $this->assertSame('gmail', $decoded['provider']);
    }

    public function testAuthorizeSendsAValidFromEmailAsLoginHint(): void
    {
        $connection = $this->gmailConnection(['fromEmail' => 'owner@example.com']);

        $this->registerGmailTransport();
        $this->transport->shouldReceive('authUrl')->andReturn(self::AUTH_URL);
        $this->transport->shouldReceive('scopes')->andReturn([self::SCOPE]);
        $this->transport->shouldReceive('extraAuthParams')->andReturn([]);
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($connection);

        $this->controller->authorize($this->request(['connection_id' => 'conn_1', 'provider' => 'gmail']));

        parse_str(parse_url(((array) Response::getData())['url'], PHP_URL_QUERY), $query);
        $this->assertSame('owner@example.com', $query['login_hint']);
    }

    public function testAuthorizeRejectsWhenCapabilityMissing(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('rest_authorization_required_code')->justReturn(403);
        $this->config->shouldNotReceive('connectionById');

        $this->controller->authorize($this->request(['connection_id' => 'conn_1', 'provider' => 'gmail']));

        $this->assertSame(Response::ERROR, Response::getStatus());
        $this->assertSame(403, Response::getHttpStatusCode());
    }

    public function testAuthorizeRejectsUnknownProvider(): void
    {
        $this->config->shouldReceive('connectionById')->andReturn($this->gmailConnection());
        $this->registry->shouldReceive('has')->with('mystery')->andReturn(false);

        $this->controller->authorize($this->request(['connection_id' => 'conn_1', 'provider' => 'mystery']));

        $this->assertSame(Response::ERROR, Response::getStatus());
    }

    public function testAuthorizeRejectsNonOAuth2Provider(): void
    {
        $this->config->shouldReceive('connectionById')->andReturn($this->gmailConnection());
        $provider = Mockery::mock(ProviderInterface::class);
        $provider->shouldReceive('transport')->andReturn(Mockery::mock(TransportInterface::class));
        $this->registry->shouldReceive('has')->with('other_smtp')->andReturn(true);
        $this->registry->shouldReceive('get')->with('other_smtp')->andReturn($provider);

        $this->controller->authorize($this->request(['connection_id' => 'conn_1', 'provider' => 'other_smtp']));

        $this->assertSame(Response::ERROR, Response::getStatus());
    }

    public function testAuthorizeRejectsMissingClientId(): void
    {
        $this->registerGmailTransport();
        $connection = Connection::fromArray([
            'id'       => 'conn_1', 'provider' => 'gmail', 'kind' => 'api',
            'settings' => [], 'credentials' => [],
        ]);
        $this->config->shouldReceive('connectionById')->andReturn($connection);

        $this->controller->authorize($this->request(['connection_id' => 'conn_1', 'provider' => 'gmail']));

        $this->assertSame(Response::ERROR, Response::getStatus());
    }

    public function testCallbackExchangesCodeAndStoresTokens(): void
    {
        $state = OAuthStateCodec::encode('conn_1', 'gmail');

        $this->registerGmailTransport();
        $this->transport->shouldReceive('tokenUrl')->andReturn(self::TOKEN_URL);
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($this->gmailConnection());

        $this->apiClient->shouldReceive('postForm')
            ->once()
            ->with(self::TOKEN_URL, [
                'grant_type'    => 'authorization_code',
                'code'          => 'AUTH-CODE',
                'client_id'     => 'CLIENT-123',
                'client_secret' => 'SECRET-XYZ',
                'redirect_uri'  => self::CALLBACK_URL,
            ])
            ->andReturn(new ApiResponse(200, [
                'access_token'  => 'access-token-value',
                'refresh_token' => 'refresh-token-value',
                'expires_in'    => 3600,
                'id_token'      => self::idToken(['email' => 'owner@example.com']),
            ]));

        $before = time();
        $this->config->shouldReceive('saveOAuthGrant')
            ->once()
            ->with(Mockery::on(function (array $saved) use ($before): bool {
                return $saved['credentials']['refresh_token'] === ['source' => 'database', 'value' => 'refresh-token-value']
                    && $saved['credentials']['access_token']  === ['source' => 'database', 'value' => 'access-token-value']
                    && $saved['settings']['oauth_account']    === 'owner@example.com'
                    && $saved['settings']['token_expires_at'] >= $before + 3600
                    && $saved['settings']['token_expires_at'] <= time()  + 3600;
            }))
            ->andReturn(true);
        $this->config->shouldNotReceive('saveConnection');
        $this->config->shouldNotReceive('updateConnectionSettings');

        $this->controller->callback($this->request(['code' => 'AUTH-CODE', 'state' => $state]));

        $this->assertSame(1, $this->controller->emitCount);
        $this->assertStringContainsString('"status":"success"', $this->controller->emittedHtml);
        $this->assertStringNotContainsString('access-token-value', $this->controller->emittedHtml);
        $this->assertStringNotContainsString('refresh-token-value', $this->controller->emittedHtml);
        $this->assertStringNotContainsString('SECRET-XYZ', $this->controller->emittedHtml);
    }

    public function testCallbackShowsErrorPageWhenPersistenceFails(): void
    {
        $state = OAuthStateCodec::encode('conn_1', 'gmail');

        $this->registerGmailTransport();
        $this->transport->shouldReceive('tokenUrl')->andReturn(self::TOKEN_URL);
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($this->gmailConnection());
        $this->apiClient->shouldReceive('postForm')->once()->andReturn(new ApiResponse(200, [
            'access_token'  => 'access-token-value',
            'refresh_token' => 'refresh-token-value',
            'expires_in'    => 3600,
        ]));
        $this->config->shouldReceive('saveOAuthGrant')->once()->andReturn(false);
        $this->config->shouldNotReceive('updateConnectionSettings');

        $this->controller->callback($this->request(['code' => 'AUTH-CODE', 'state' => $state]));

        $this->assertSame(1, $this->controller->emitCount);
        $this->assertStringContainsString('"status":"error"', $this->controller->emittedHtml);
        $this->assertStringContainsString('"reason":"save_failed"', $this->controller->emittedHtml);
    }

    public function testCallbackRejectsInvalidStateWithoutExchangeOrSave(): void
    {
        $this->apiClient->shouldNotReceive('postForm');
        $this->config->shouldNotReceive('saveOAuthGrant');
        $this->config->shouldNotReceive('connectionById');

        $this->controller->callback($this->request(['code' => 'AUTH-CODE', 'state' => 'tampered.state']));

        $this->assertSame(1, $this->controller->emitCount);
        $this->assertStringContainsString('"reason":"invalid_state"', $this->controller->emittedHtml);
    }

    public function testCallbackPageReportsToTheOpenerAndOnTheChannelBeforeClosing(): void
    {
        $this->controller->callback($this->request(['code' => 'AUTH-CODE', 'state' => 'tampered.state']));

        $html          = $this->controller->emittedHtml;
        $openerPost    = strpos($html, 'window.opener.postMessage(message, window.location.origin);');
        $channelOpen   = strpos($html, 'new BroadcastChannel("' . OAuthController::CALLBACK_CHANNEL . '");');
        $channelPost   = strpos($html, 'channel.postMessage(message);');
        $channelClose  = strpos($html, 'channel.close();');
        $windowClose   = strpos($html, 'window.close();');

        $this->assertNotFalse($openerPost);
        $this->assertNotFalse($channelOpen);
        $this->assertNotFalse($channelPost);
        $this->assertNotFalse($channelClose);
        $this->assertNotFalse($windowClose);
        $this->assertLessThan($channelPost, $channelOpen);
        $this->assertLessThan($channelClose, $channelPost);
        $this->assertLessThan($windowClose, $channelClose);
        $this->assertStringContainsString("typeof BroadcastChannel !== 'undefined'", $html);
    }

    public function testCallbackRejectsProviderErrorParamWithoutSave(): void
    {
        $this->apiClient->shouldNotReceive('postForm');
        $this->config->shouldNotReceive('saveOAuthGrant');
        $this->config->shouldNotReceive('connectionById');

        $this->controller->callback($this->request([
            'error' => 'access_denied',
            'state' => OAuthStateCodec::encode('conn_1', 'gmail'),
        ]));

        $this->assertSame(1, $this->controller->emitCount);
        $this->assertStringContainsString('"reason":"access_denied"', $this->controller->emittedHtml);
    }

    public function testCallbackNeverReflectsAnUnknownProviderErrorValue(): void
    {
        $this->controller->callback($this->request(['error' => 'evil</script><script>x()', 'state' => '']));

        $this->assertStringContainsString('"reason":"unknown"', $this->controller->emittedHtml);
        $this->assertStringNotContainsString('evil', $this->controller->emittedHtml);
    }

    public function testCallbackDoesNotSaveWhenTokenExchangeFails(): void
    {
        $state = OAuthStateCodec::encode('conn_1', 'gmail');

        $this->registerGmailTransport();
        $this->transport->shouldReceive('tokenUrl')->andReturn(self::TOKEN_URL);
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($this->gmailConnection());

        $this->apiClient->shouldReceive('postForm')->once()->andReturn(new ApiResponse(400, ['error' => 'invalid_grant']));
        $this->config->shouldNotReceive('saveOAuthGrant');

        $this->controller->callback($this->request(['code' => 'AUTH-CODE', 'state' => $state]));

        $this->assertSame(1, $this->controller->emitCount);
        $this->assertStringContainsString('"reason":"invalid_grant"', $this->controller->emittedHtml);
    }

    public function testCallbackReportsAWrongClientSecretAsInvalidClient(): void
    {
        $state = OAuthStateCodec::encode('conn_1', 'gmail');

        $this->registerGmailTransport();
        $this->transport->shouldReceive('tokenUrl')->andReturn(self::TOKEN_URL);
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($this->gmailConnection());
        $this->apiClient->shouldReceive('postForm')->once()->andReturn(new ApiResponse(401, ['error' => 'invalid_client']));

        $this->controller->callback($this->request(['code' => 'AUTH-CODE', 'state' => $state]));

        $this->assertStringContainsString('"reason":"invalid_client"', $this->controller->emittedHtml);
    }

    public function testCallbackReportsAMissingConnection(): void
    {
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn(null);
        $this->apiClient->shouldNotReceive('postForm');

        $this->controller->callback($this->request(['code' => 'AUTH-CODE', 'state' => OAuthStateCodec::encode('conn_1', 'gmail')]));

        $this->assertStringContainsString('"reason":"connection_not_found"', $this->controller->emittedHtml);
    }

    public function testDisconnectClearsTokensAndReturnsSuccess(): void
    {
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($this->gmailConnection());
        $this->config->shouldReceive('disconnectOAuth')->once()->with('conn_1')->andReturn(true);

        $this->controller->disconnect($this->request(['connection_id' => 'conn_1']));

        $this->assertSame(Response::SUCCESS, Response::getStatus());
    }

    public function testDisconnectRejectsWhenCapabilityMissing(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('rest_authorization_required_code')->justReturn(403);
        $this->config->shouldNotReceive('disconnectOAuth');

        $this->controller->disconnect($this->request(['connection_id' => 'conn_1']));

        $this->assertSame(Response::ERROR, Response::getStatus());
        $this->assertSame(403, Response::getHttpStatusCode());
    }

    public function testDisconnectReturnsErrorForUnknownConnection(): void
    {
        $this->config->shouldReceive('connectionById')->with('conn_missing')->andReturn(null);
        $this->config->shouldNotReceive('disconnectOAuth');

        $this->controller->disconnect($this->request(['connection_id' => 'conn_missing']));

        $this->assertSame(Response::ERROR, Response::getStatus());
    }

    public function testDisconnectReturnsErrorWhenServiceFails(): void
    {
        $this->config->shouldReceive('connectionById')->with('conn_1')->andReturn($this->gmailConnection());
        $this->config->shouldReceive('disconnectOAuth')->once()->with('conn_1')->andReturn(false);

        $this->controller->disconnect($this->request(['connection_id' => 'conn_1']));

        $this->assertSame(Response::ERROR, Response::getStatus());
    }

    private function registerGmailTransport(): void
    {
        $provider = Mockery::mock(ProviderInterface::class);
        $provider->shouldReceive('transport')->andReturn($this->transport);
        $this->registry->shouldReceive('has')->with('gmail')->andReturn(true);
        $this->registry->shouldReceive('get')->with('gmail')->andReturn($provider);
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function gmailConnection(array $overrides = []): Connection
    {
        return Connection::fromArray($overrides + [
            'id'          => 'conn_1',
            'provider'    => 'gmail',
            'kind'        => 'api',
            'settings'    => ['client_id' => 'CLIENT-123'],
            'credentials' => ['client_secret' => ['source' => 'database', 'value' => 'SECRET-XYZ']],
        ]);
    }

    /**
     * Unsigned id_token carrying the given claims.
     *
     * @param array<string,string> $claims
     */
    private static function idToken(array $claims): string
    {
        $encode = static fn (string $json): string => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return $encode('{"alg":"none"}') . '.' . $encode((string) json_encode($claims)) . '.sig';
    }

    /**
     * @param array<string,string> $params
     *
     * @return Request|Mockery\MockInterface
     */
    private function request(array $params)
    {
        $request = Mockery::mock(Request::class);
        $request->shouldReceive('get')->andReturnUsing(static function (string $key, $default = null) use ($params) {
            return $params[$key] ?? $default;
        });

        return $request;
    }
}

/**
 * Captures terminal HTML for testing without browser exit under PHPUnit's strict output policy.
 *
 * @internal
 */
class CapturingOAuthController extends OAuthController
{
    public string $emittedHtml = '';

    public int $emitCount = 0;

    protected function emit(string $html): void
    {
        $this->emittedHtml = $html;
        ++$this->emitCount;
    }
}
