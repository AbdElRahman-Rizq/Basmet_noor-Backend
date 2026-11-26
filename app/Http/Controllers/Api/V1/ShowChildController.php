<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsChildListing;
use App\Models\Child;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Admin-only child detail (T-3.10). Soft-deleted children resolve to 404
 * through the model's global scope.
 */
final class ShowChildController
{
    use FormatsChildListing;

    public function __invoke(Child $child): JsonResponse
    {
        return ApiResponse::success(
            $this->childDetailPayload($child),
            'Child retrieved successfully',
        );
    }
}
