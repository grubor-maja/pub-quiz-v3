<?php

use App\Http\Middleware\EnsureUserCanManage;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\SecurityHeaders;
use App\Services\DiscordAlert;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        $middleware->api(prepend: [
            ForceJsonResponse::class,
        ]);

        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'manager' => EnsureUserCanManage::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every unhandled error (a 500 for a visitor, a crashing command) is
        // also a Discord message; the same one at most once an hour. 404s,
        // validation and auth errors are not reported at all by Laravel, so
        // they never get here.
        $exceptions->report(function (Throwable $e) {
            $where = str_replace(base_path().'/', '', $e->getFile()).':'.$e->getLine();
            DiscordAlert::send(
                'error',
                'Greška u aplikaciji: '.class_basename($e),
                mb_substr($e->getMessage(), 0, 500)."\n`{$where}`"
                    .(app()->runningInConsole() ? '' : "\n".request()->method().' '.request()->path()),
                dedupeKey: 'exception:'.get_class($e).':'.$where,
            );
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Neautentifikovano.'], 401);
            }
        });

        // One answer for every API 404: a missing route, a missing record and
        // an admin route refused to a non-admin all look the same. Laravel's
        // default names the model class for a missing record, and gives an
        // empty message for abort(404), which told an admin route apart from
        // a route that does not exist.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Nije pronađeno.'], 404);
            }
        });
    })->create();
