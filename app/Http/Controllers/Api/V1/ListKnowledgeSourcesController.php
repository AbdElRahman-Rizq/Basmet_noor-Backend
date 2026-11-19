<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsKnowledgeSource;
use App\Models\KnowledgeSource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ListKnowledgeSourcesController
{
    use FormatsKnowledgeSource;

    public function __invoke(): JsonResponse
    {
        $sources = KnowledgeSource::query()->orderBy('name')->get();

        return ApiResponse::success(
            $sources->map(fn (KnowledgeSource $source): array => $this->knowledgeSourcePayload($source))->all(),
            'Knowledge sources retrieved successfully',
        );
    }
}
