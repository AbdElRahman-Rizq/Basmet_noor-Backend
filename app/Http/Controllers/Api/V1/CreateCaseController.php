<?php

namespace App\Http\Controllers\Api\V1;

use App\Cases\CreateCaseAction;
use App\Http\Controllers\Api\V1\Concerns\FormatsCaseFile;
use App\Http\Requests\Api\V1\CreateCaseRequest;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class CreateCaseController
{
    use FormatsCaseFile;

    public function __invoke(CreateCaseRequest $request, CreateCaseAction $action): JsonResponse
    {
        $case = $action->execute($request->validated(), $request->user(), $request);

        return ApiResponse::success(
            $this->caseFilePayload($case),
            'Case created successfully',
            status: 201,
        );
    }
}
