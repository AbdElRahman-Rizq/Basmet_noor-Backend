<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsBranch;
use App\Models\Branch;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ShowBranchController
{
    use FormatsBranch;

    public function __invoke(Branch $branch): JsonResponse
    {
        return ApiResponse::success(
            $this->branchPayload($branch),
            'Branch retrieved successfully',
        );
    }
}
