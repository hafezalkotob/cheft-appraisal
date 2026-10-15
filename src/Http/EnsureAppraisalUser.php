<?php

namespace Cheft\Appraisal\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAppraisalUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user, 401);
        abort_if($user->trashed() || $user->isRestricted(), 403);
        abort_unless(
            $user->mobile_verified_at && is_string($user->mobile),
            403
        );

        return $next($request);
    }
}