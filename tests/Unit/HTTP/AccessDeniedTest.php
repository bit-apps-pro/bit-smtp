<?php

namespace BitApps\SMTP\Tests\Unit\HTTP;

use BitApps\SMTP\Deps\BitApps\WPKit\Http\Response;
use BitApps\SMTP\HTTP\AccessDenied;
use BitApps\SMTP\Tests\BaseUnitTestCase;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 *
 * @coversNothing
 */
final class AccessDeniedTest extends BaseUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Response::reset();
        Functions\when('__')->returnArg(1);
    }

    protected function tearDown(): void
    {
        Response::reset();
        parent::tearDown();
    }

    #[DataProvider('coreStatuses')]
    public function testResponseUsesTheStatusWordPressCoreChoosesForTheCurrentUser(int $coreStatus): void
    {
        Functions\when('rest_authorization_required_code')->justReturn($coreStatus);

        AccessDenied::response();

        $this->assertSame(Response::ERROR, Response::getStatus());
        $this->assertSame($coreStatus, Response::getHttpStatusCode());
        $this->assertSame('Sorry, you are not allowed to do that.', Response::getMessage());
    }

    /**
     * @return iterable<string,array{int}>
     */
    public static function coreStatuses(): iterable
    {
        yield 'logged out' => [401];

        yield 'logged in without the capability' => [403];
    }
}
