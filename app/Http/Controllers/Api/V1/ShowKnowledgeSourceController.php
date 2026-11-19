<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsKnowledgeSource;
use App\Models\KnowledgeSource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ShowKnowledgeSourceController
{
    use FormatsKnowledgeSource;

    public function __invoke(KnowledgeSource $knowledgeSource): JsonResponse
    {
        return ApiResponse::success(
            $this->knowledgeSourcePayload($knowledgeSource),
            'Knowledge source retrieved successfully',
        );
    }
}
