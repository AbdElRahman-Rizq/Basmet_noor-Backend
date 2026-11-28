<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsReinforcerCatalog;
use App\Models\ReinforcerCatalog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ShowReinforcerController
{
    use FormatsReinforcerCatalog;

    public function __invoke(ReinforcerCatalog $reinforcer): JsonResponse
    {
        return ApiResponse::success(
            $this->reinforcerPayload($reinforcer),
            'Reinforcer retrieved successfully',
        );
    }
}
