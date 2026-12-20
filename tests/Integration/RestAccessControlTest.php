<?php

namespace BitApps\SMTP\Tests\Integration;

use BitApps\SMTP\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Verifies admin REST routes answer 401/403 (not 400) to callers without permission, and the retired config routes are gone.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestAccessControlTest extends IntegrationTestCase
{
    private const GUARDED_ROUTE = 'mail/providers';

    private const RETIRED_ROUTES = [
        'POST' => 'mail/config/save',
        'GET'  => 'mail/config/get',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('REST_REQUEST')) {
            \define('REST_REQUEST', true);
        }

        do_action('rest_api_init');
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function testLoggedOutRequestGets401(): void
    {
        wp_set_current_user(0);

        $response = $this->request('GET', self::GUARDED_ROUTE);

        $this->assertSame(401, $response->get_status());
    }

    public function testLoggedInSubscriberGets403(): void
    {
        $this->loginAs('subscriber');

        $response = $this->request('GET', self::GUARDED_ROUTE);

        $this->assertSame(403, $response->get_status());
    }

    public function testAdministratorIsAllowed(): void
    {
        $this->loginAs('administrator');

        $response = $this->request('GET', self::GUARDED_ROUTE);

        $this->assertSame(200, $response->get_status());
    }

    #[DataProvider('retiredRoutes')]
    public function testRetiredConfigRoutesReturnNoRoute(string $method, string $route): void
    {
        $this->loginAs('administrator');

        $response = $this->request($method, $route);

        $this->assertSame(404, $response->get_status());
        $this->assertSame('rest_no_route', $response->get_data()['code']);
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function retiredRoutes(): iterable
    {
        foreach (self::RETIRED_ROUTES as $method => $route) {
            yield $method . ' ' . $route => [$method, $route];
        }
    }

    /**
     * Creates a user with the given role and makes it the current user.
     */
    private function loginAs(string $role): void
    {
        $userId = wp_insert_user([
            'user_login' => $role . '_' . wp_generate_password(8, false),
            'user_pass'  => wp_generate_password(),
            'role'       => $role,
        ]);

        wp_set_current_user($userId);
    }

    /**
     * Dispatches a request to a plugin route through the REST server.
     */
    private function request(string $method, string $route): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/' . Config::SLUG . '/v' . Config::API_VERSION . '/' . $route);

        return rest_do_request($request);
    }
}
