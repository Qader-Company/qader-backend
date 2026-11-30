<?php

namespace App\Http\Middleware;

use App\Modules\V1\Users\Application\Services\UserActivationChecker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class EnsureActiveApiUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if ($user !== null && ! UserActivationChecker::isActive($user)) {
            $user->tokens()->delete();
            $user->userDevices()->delete();

            throw new AccessDeniedHttpException(__('auth.account_inactive'));
        }

        return $next($request);
    }
}
