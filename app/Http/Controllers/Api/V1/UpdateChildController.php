<?php

namespace App\Http\Controllers\Api\V1;

use App\Children\UpdateChildAction;
use App\Http\Controllers\Api\V1\Concerns\FormatsChildListing;
use App\Http\Requests\Api\V1\UpdateChildRequest;
use App\Models\Child;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Administrative child update (D-064).
 *
 * Only age, nationality, and neighborhood are accepted (see
 * UpdateChildRequest). A request that changes nothing still returns 200 but
 * writes no audit row, matching the existing update convention.
 */
final class UpdateChildController
{
    use FormatsChildListing;

    public function __invoke(
        UpdateChildRequest $request,
        Child $child,
        UpdateChildAction $action,
    ): JsonResponse {
        $child = $action->execute($child, $request->validated(), $request->user(), $request);

        return ApiResponse::success(
            $this->childDetailPayload($child),
            'Child updated successfully',
        );
    }
}
