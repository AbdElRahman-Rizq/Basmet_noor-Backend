<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsAssessmentQuestion;
use App\Models\AssessmentQuestion;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ShowAssessmentQuestionController
{
    use FormatsAssessmentQuestion;

    public function __invoke(AssessmentQuestion $question): JsonResponse
    {
        return ApiResponse::success(
            $this->assessmentQuestionPayload($question),
            'Assessment question retrieved successfully',
        );
    }
}
