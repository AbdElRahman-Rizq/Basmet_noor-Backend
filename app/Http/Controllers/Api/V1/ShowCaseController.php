<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsCaseFile;
use App\Models\CaseFile;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Case detail (T-3.12).
 *
 * The route requires `CaseFilePolicy::viewAny`; `CaseFilePolicy::view` then
 * decides whether this actor may see this specific case. A denial is rendered
 * as 404, not 403, so an actor without access cannot confirm existence.
 */
final class ShowCaseController
{
    use FormatsCaseFile;

    public function __invoke(Request $request, CaseFile $case): JsonResponse
    {
        if (Gate::forUser($request->user())->denies('view', $case)) {
            abort(404);
        }

        return ApiResponse::success(
            $this->caseFilePayload($case),
            'Case retrieved successfully',
        );
    }
}
