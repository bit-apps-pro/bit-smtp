<?php

namespace BitApps\SMTP\HTTP;

use BitApps\SMTP\Deps\BitApps\WPKit\Http\Response;

/**
 * Builds the one REST denial response used by every capability guard.
 */
final class AccessDenied
{
    /**
     * Error response with WordPress core status: 401 when logged out, 403 when logged in without the capability.
     */
    public static function response(): Response
    {
        return Response::error([], rest_authorization_required_code())
            ->message(__('Sorry, you are not allowed to do that.', 'bit-smtp'));
    }
}
