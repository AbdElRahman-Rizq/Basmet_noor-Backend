<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsChildListing;
use App\Models\Child;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin-only child listing (T-3.10).
 *
 * `children.view_own` is intentionally not consulted: the parent scope needs
 * parent authentication, which is still blocked by P-01/P-32.
 */
final class ListChildrenController
{
    use FormatsChildListing;

    public function __invoke(Request $request): JsonResponse
    {
        $requested = $request->query('per_page', 15);
        $perPage = is_numeric($requested) ? (int) $requested : 15;
        $perPage = min(max($perPage, 1), 50);

        // Soft-deleted children are excluded by the model's global scope.
        $children = Child::query()
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);

        return ApiResponse::success(
            $children->getCollection()
                ->map(fn (Child $child): array => $this->childListPayload($child))
                ->all(),
            'Children retrieved successfully',
            [
                'current_page' => $children->currentPage(),
                'last_page' => $children->lastPage(),
                'per_page' => $children->perPage(),
                'total' => $children->total(),
            ],
        );
    }
}
