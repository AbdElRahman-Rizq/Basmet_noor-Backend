<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsBranch;
use App\Models\Branch;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ListBranchesController
{
    use FormatsBranch;

    public function __invoke(): JsonResponse
    {
        // Soft-deleted branches are excluded by the model's global scope.
        $branches = Branch::query()->orderBy('name')->get();

        return ApiResponse::success(
            $branches->map(fn (Branch $branch): array => $this->branchPayload($branch))->all(),
            'Branches retrieved successfully',
        );
    }
}
