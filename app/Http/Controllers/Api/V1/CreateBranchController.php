<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsBranch;
use App\Http\Requests\Api\V1\CreateBranchRequest;
use App\Models\Branch;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class CreateBranchController
{
    use FormatsBranch;

    public function __invoke(CreateBranchRequest $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        $branch = DB::transaction(function () use ($validated, $actor, $request, $audit): Branch {
            $branch = Branch::create([
                'name' => $validated['name'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $audit->log(
                actor: $actor,
                action: 'created',
                entityName: 'branches',
                recordId: $branch->id,
                newValues: [
                    'name' => $branch->name,
                    'is_active' => $branch->is_active,
                ],
                request: $request,
            );

            return $branch;
        });

        return ApiResponse::success(
            $this->branchPayload($branch),
            'Branch created successfully',
            status: 201,
        );
    }
}
