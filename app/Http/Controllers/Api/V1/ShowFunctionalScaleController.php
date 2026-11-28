<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsFunctionalScale;
use App\Models\FunctionalScale;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ShowFunctionalScaleController
{
    use FormatsFunctionalScale;

    public function __invoke(FunctionalScale $scale): JsonResponse
    {
        return ApiResponse::success(
            $this->functionalScalePayload($scale),
            'Functional scale retrieved successfully',
        );
    }
}
