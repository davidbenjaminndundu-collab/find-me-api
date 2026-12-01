<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => 'validation_error',
                'message' => 'Les données fournies sont invalides.',
                'details' => $exception->errors(),
                'errors' => $exception->errors(),
            ], $exception->status);
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => 'unauthenticated',
                'message' => 'Authentification requise.',
                'details' => null,
            ], 401);
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $statut = $exception->getStatusCode();

            $error = match ($statut) {
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                419 => 'csrf_token_mismatch',
                422 => 'validation_error',
                429 => 'too_many_requests',
                502 => 'bad_gateway',
                default => 'http_error',
            };

            $message = $exception->getMessage();

            if ($message === '') {
                $message = match ($statut) {
                    401 => 'Authentification requise.',
                    403 => 'Accès interdit pour ce rôle ou cette ressource.',
                    404 => 'Ressource introuvable.',
                    409 => 'Conflit.',
                    419 => 'Jeton CSRF invalide.',
                    429 => 'Trop de tentatives.',
                    502 => 'Le service de paiement est indisponible.',
                    default => 'Erreur HTTP.',
                };
            }

            return response()->json([
                'error' => $error,
                'message' => $message,
                'details' => null,
            ], $statut);
        });
    })->create();