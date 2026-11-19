<?php

namespace App\Http\Controllers\Api\V1;

use App\Children\RegisterChildAction;
use App\Http\Controllers\Api\V1\Concerns\FormatsChild;
use App\Http\Requests\Api\V1\RegisterChildRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class RegisterChildController
{
    use FormatsChild;

    public function __invoke(RegisterChildRequest $request, RegisterChildAction $action): JsonResponse
    {
        $child = $action->execute($request->validated(), $request->user(), $request);

        return ApiResponse::success(
            $this->childPayload($child),
            'Child registered successfully',
            status: 201,
        );
    }
}
