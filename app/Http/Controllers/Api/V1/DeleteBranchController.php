<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Models\Branch;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DeleteBranchController
{
    public function __invoke(Request $request, Branch $branch, AuditLogger $audit): JsonResponse
    {
        $actor = $request->user();

        DB::transaction(function () use ($branch, $actor, $request, $audit): void {
            $oldValues = [
                'name' => $branch->name,
                'is_active' => $branch->is_active,
            ];

            // Soft delete only: recorded rows are never physically removed (D-038).
            $branch->delete();

            $audit->log(
                actor: $actor,
                action: 'deleted',
                entityName: 'branches',
                recordId: $branch->id,
                oldValues: $oldValues,
                newValues: ['deleted_at' => $branch->deleted_at?->toIso8601String()],
                request: $request,
            );
        });

        return ApiResponse::success(null, 'Branch deleted successfully');
    }
}
