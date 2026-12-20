<?php

namespace BitApps\SMTP\HTTP\Middleware;

use BitApps\SMTP\Deps\BitApps\WPKit\Http\Request\Request;
use BitApps\SMTP\Deps\BitApps\WPKit\Utils\Capabilities;
use BitApps\SMTP\HTTP\AccessDenied;

/**
 * Authorization gate for admin REST (manage_options); CSRF enforced separately by WP.
 */
final class CapabilityCheckerMiddleware
{
    public function handle(Request $request, ...$params)
    {
        if (!Capabilities::check('manage_options')) {
            return AccessDenied::response();
        }

        return true;
    }
}
