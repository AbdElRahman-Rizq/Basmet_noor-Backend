<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsAssessmentQuestion;
use App\Http\Requests\Api\V1\ListAssessmentQuestionsRequest;
use App\Models\AssessmentQuestion;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ListAssessmentQuestionsController
{
    use FormatsAssessmentQuestion;

    public function __invoke(ListAssessmentQuestionsRequest $request): JsonResponse
    {
        $requested = $request->query('per_page', 15);
        $perPage = is_numeric($requested) ? (int) $requested : 15;
        $perPage = min(max($perPage, 1), 50);

        $filters = $request->validated();

        $questions = AssessmentQuestion::query()
            ->when(
                isset($filters['section_name']),
                fn ($query) => $query->where('section_name', $filters['section_name']),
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
            $questions->getCollection()
                ->map(fn (AssessmentQuestion $question): array => $this->assessmentQuestionPayload($question))
                ->all(),
            'Assessment questions retrieved successfully',
            [
                'current_page' => $questions->currentPage(),
                'last_page' => $questions->lastPage(),
                'per_page' => $questions->perPage(),
                'total' => $questions->total(),
            ],
        );
    }
}
