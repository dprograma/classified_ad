<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->renderable(function (Throwable $e, $request) {
            if ($request->is('api/*')) {
                return $this->handleApiException($e);
            }
        });
    }

    protected function handleApiException(Throwable $e): JsonResponse
    {
        // Illuminate\Auth\AuthenticationException and AuthorizationException
        // aren't HttpException subclasses, so without this they'd fall into
        // the generic 500 branch below - every unauthenticated or
        // unauthorized API request would report as a server error instead
        // of 401/403, which breaks frontend logic that specifically checks
        // for those status codes (e.g. session-expiry handling).
        if ($e instanceof \Illuminate\Auth\AuthenticationException) {
            return response()->json([
                'message' => $e->getMessage() ?: 'Unauthenticated.',
            ], 401);
        }

        if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
            return response()->json([
                'message' => $e->getMessage() ?: 'This action is unauthorized.',
            ], 403);
        }

        if ($e instanceof HttpException) {
            $statusCode = $e->getStatusCode();
            $message = $e->getMessage() ?: 'An HTTP error occurred.';
        } elseif ($e instanceof ValidationException) {
            return $this->convertValidationExceptionToResponse($e, request());
        } else {
            $statusCode = 500;
            $message = config('app.debug') ? $e->getMessage() : 'A server error occurred.';
        }

        return response()->json([
            'message' => $message,
        ], $statusCode);
    }
}
