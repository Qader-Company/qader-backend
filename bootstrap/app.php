<?php

use App\Facades\ApiResponse;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\CheckApiKey;
use App\Http\Middleware\CheckScopedPermission;
use App\Http\Middleware\CheckScopedRole;
use App\Http\Middleware\EnsureActiveApiUser;
use App\Http\Middleware\RejectBrowserApiRequests;
use App\Http\Middleware\RememberUserLocale;
use App\Http\Middleware\SetLocale;
use App\Modules\V1\TalentApplications\Domain\Exceptions\InterviewScheduleConflictException;
use App\Modules\V1\Trash\Domain\Exceptions\TrashDependenciesException;
use App\Modules\V1\Users\Domain\Exceptions\AccountPendingDeletionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\UnauthorizedException;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AddSecurityHeaders::class);

        $middleware->api(append: [
            RejectBrowserApiRequests::class,
            EnsureActiveApiUser::class,
        ]);

        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'locale' => SetLocale::class,
            'remember.locale' => RememberUserLocale::class,
            'role' => CheckScopedRole::class,
            'permission' => CheckScopedPermission::class,
            'api.key' => CheckApiKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->render(function (ValidationException $e, $request) {
            return ApiResponse::validationError(
                $e->errors(),
                $e->getMessage(),
            );
        });

        $exceptions->render(function (InterviewScheduleConflictException $e, $request) {
            return ApiResponse::validationError([
                'slots' => [$e->getMessage()],
                'conflicts' => $e->conflicts,
            ]);
        });

        $exceptions->render(function (TrashDependenciesException $e, $request) {
            return ApiResponse::failed(
                ['dependencies' => $e->dependencies],
                $e->getMessage(),
                $e->getStatusCode(),
            );
        });

        $exceptions->render(function (AccountPendingDeletionException $e, $request) {
            return ApiResponse::apiFormat([
                'data' => [
                    'code' => 'account_pending_deletion',
                    'restore_until' => $e->restoreUntil,
                ],
            ], $e->getMessage(), 423);
        });

        $exceptions->render(function (UnauthorizedException $e, $request) {
            return ApiResponse::unauthorized('auth.unauthorized');
        });

        $exceptions->render(function (AuthenticationException $e, $request) {
            return ApiResponse::unauthorized('auth.unauthorized');
        });

        $exceptions->render(function (AccessDeniedHttpException|AuthorizationException $e, $request) {
            $message = $e->getMessage() ?: 'api.forbidden';

            return ApiResponse::forbidden($message);
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            Log::notice('API model lookup failed.', [
                'model' => $e->getModel(),
                'ids' => $e->getIds(),
                'path' => $request->path(),
                'user_id' => $request->user()?->getAuthIdentifier(),
            ]);

            if ($request->acceptsHtml() && ! $request->expectsJson()) {
                return response()->view('errors.404', status: 404);
            }

            return ApiResponse::notFound();
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->acceptsHtml() && ! $request->expectsJson()) {
                return response()->view('errors.404', status: 404);
            }

            $message = $request->route() === null || $e->getPrevious() instanceof ModelNotFoundException
                ? null
                : $e->getMessage();

            return ApiResponse::notFound(filled($message) ? $message : null);
        });

        $exceptions->render(function (DomainException $e, $request) {
            return ApiResponse::message($e->getMessage(), 400);
        });

        $exceptions->render(function (InvalidArgumentException $e, $request) {
            return ApiResponse::message($e->getMessage(), 422);
        });

        $exceptions->render(function (ThrottleRequestsException $e, $request) {
            $retryAfter = (int) ($e->getHeaders()['Retry-After'] ?? 60);

            return ApiResponse::tooManyRequests($retryAfter);
        });

        $exceptions->render(function (HttpException $e, $request) {
            return ApiResponse::message($e->getMessage(), $e->getStatusCode());
        });
    })->create();
