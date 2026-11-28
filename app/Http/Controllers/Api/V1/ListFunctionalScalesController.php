<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsFunctionalScale;
use App\Http\Requests\Api\V1\ListFunctionalScalesRequest;
use App\Models\FunctionalScale;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ListFunctionalScalesController
{
    use FormatsFunctionalScale;

    public function __invoke(ListFunctionalScalesRequest $request): JsonResponse
    {
        $requested = $request->query('per_page', 15);
        $perPage = is_numeric($requested) ? (int) $requested : 15;
        $perPage = min(max($perPage, 1), 50);

        $filters = $request->validated();

        $scales = FunctionalScale::query()
            ->when(
                isset($filters['is_active']),
                fn ($query) => $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN)),
            )
            ->orderBy('display_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);

        return ApiResponse::success(
            $scales->getCollection()
                ->map(fn (FunctionalScale $scale): array => $this->functionalScalePayload($scale))
                ->all(),
            'Functional scales retrieved successfully',
            [
                'current_page' => $scales->currentPage(),
                'last_page' => $scales->lastPage(),
                'per_page' => $scales->perPage(),
                'total' => $scales->total(),
            ],
        );
    }
}
