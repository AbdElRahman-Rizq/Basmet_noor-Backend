<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsReinforcerCatalog;
use App\Http\Requests\Api\V1\ListReinforcersRequest;
use App\Models\ReinforcerCatalog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ListReinforcersController
{
    use FormatsReinforcerCatalog;

    public function __invoke(ListReinforcersRequest $request): JsonResponse
    {
        $requested = $request->query('per_page', 15);
        $perPage = is_numeric($requested) ? (int) $requested : 15;
        $perPage = min(max($perPage, 1), 50);

        $filters = $request->validated();

        $reinforcers = ReinforcerCatalog::query()
            ->when(
                isset($filters['category']),
                fn ($query) => $query->where('category', $filters['category']),
            )
            ->when(
                isset($filters['is_active']),
                fn ($query) => $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN)),
            )
            ->orderBy('display_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);

        return ApiResponse::success(
            $reinforcers->getCollection()
                ->map(fn (ReinforcerCatalog $reinforcer): array => $this->reinforcerPayload($reinforcer))
                ->all(),
            'Reinforcers retrieved successfully',
            [
                'current_page' => $reinforcers->currentPage(),
                'last_page' => $reinforcers->lastPage(),
                'per_page' => $reinforcers->perPage(),
                'total' => $reinforcers->total(),
            ],
        );
    }
}
