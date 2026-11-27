<?php

namespace App\Http\Controllers\Api\V1;

use App\Cases\AssignSpecialistAction;
use App\Http\Controllers\Api\V1\Concerns\FormatsCaseFile;
use App\Http\Requests\Api\V1\AssignSpecialistRequest;
use App\Models\CaseFile;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class AssignSpecialistController
{
    use FormatsCaseFile;

    public function __invoke(
        AssignSpecialistRequest $request,
        CaseFile $case,
        AssignSpecialistAction $action,
    ): JsonResponse {
        $case = $action->execute(
            $case,
            $request->validated('specialist_id'),
            $request->user(),
            $request,
        );

        return ApiResponse::success(
            $this->caseFilePayload($case),
            'Specialist assigned successfully',
        );
    }
}
