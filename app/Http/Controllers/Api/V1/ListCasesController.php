<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsCaseFile;
use App\Http\Requests\Api\V1\ListCasesRequest;
use App\Models\CaseFile;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Admin case listing (T-3.12). Soft-deleted rows are excluded by the model's
 * global scope. Pagination follows the established 15/50 convention.
 */
final class ListCasesController
{
    use FormatsCaseFile;

    public function __invoke(ListCasesRequest $request): JsonResponse
    {
        $requested = $request->query('per_page', 15);
        $perPage = is_numeric($requested) ? (int) $requested : 15;
        $perPage = min(max($perPage, 1), 50);

        $filters = $request->validated();

        $cases = CaseFile::query()
            ->visibleTo($request->user())
            ->when(
                isset($filters['child_id']),
                fn ($query) => $query->where('child_id', $filters['child_id']),
            )
            ->when(
                isset($filters['branch_id']),
                fn ($query) => $query->where('branch_id', $filters['branch_id']),
            )
            ->when(
                isset($filters['specialist_id']),
                fn ($query) => $query->where('specialist_id', $filters['specialist_id']),
            )
            ->when(
                ($filters['unassigned'] ?? null) === 'true',
                fn ($query) => $query->whereNull('specialist_id'),
            )
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage);

        return ApiResponse::success(
            $cases->getCollection()
                ->map(fn (CaseFile $case): array => $this->caseFilePayload($case))
                ->all(),
            'Cases retrieved successfully',
            [
                'current_page' => $cases->currentPage(),
                'last_page' => $cases->lastPage(),
                'per_page' => $cases->perPage(),
                'total' => $cases->total(),
            ],
        );
    }
}
