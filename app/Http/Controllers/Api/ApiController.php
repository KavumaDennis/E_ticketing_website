<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Base controller for the mobile REST API.
 *
 * Provides a consistent response envelope for every endpoint:
 *
 *   success: { success, message, data }
 *   errors:  { success, message, errors }
 *   paged:   { success, message, data, meta }
 *
 * All validation / authorization helpers used below intentionally re-use the
 * framework's built-in exception handling so every client sees the same JSON.
 */
abstract class ApiController extends Controller
{
    /**
     * Successful response envelope.
     */
    protected function ok(string $message = '', mixed $data = [], int $status = 200): JsonResponse
    {
        return Response::json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    /**
     * Error / validation failure response envelope.
     */
    protected function fail(string $message = '', array $errors = [], int $status = 422): JsonResponse
    {
        return Response::json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $status);
    }

    /**
     * Successful response with no content (204).
     */
    protected function noContent(): JsonResponse
    {
        return Response::json([
            'success' => true,
            'message' => '',
            'data' => [],
        ], 204);
    }

    /**
     * Paginated collection response envelope.
     *
     * @param  \Illuminate\Pagination\LengthAwarePaginator  $paginator
     */
    protected function paged(LengthAwarePaginator $paginator, string $message = '', array $data = []): JsonResponse
    {
        return Response::json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ], 200);
    }

    /**
     * Find a model by its route key or throw a 404 JSON response.
     */
    protected function findOrFail(string $model, mixed $id): mixed
    {
        $row = $model::find($id);

        if (! $row) {
            throw new NotFoundHttpException('The requested resource was not found.');
        }

        return $row;
    }

    /**
     * Abort with a 403 JSON response when the flag is false.
     */
    protected function abortUnless(bool $condition, string $message = 'This action is unauthorized.'): void
    {
        if (! $condition) {
            $exception = new AuthorizationException($message);
            throw $exception->withStatus(403);
        }
    }

    /**
     * Authenticated user (guarded by sanctum).
     */
    protected function user(): ?\App\Models\User
    {
        return request()->user();
    }
}