<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsAssessmentQuestion;
use App\Http\Requests\Api\V1\CreateAssessmentQuestionRequest;
use App\Models\AssessmentQuestion;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class CreateAssessmentQuestionController
{
    use FormatsAssessmentQuestion;

    public function __invoke(CreateAssessmentQuestionRequest $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        $question = DB::transaction(function () use ($validated, $actor, $request, $audit): AssessmentQuestion {
            $questionType = $validated['question_type'];
            $options = $questionType === 'single_choice' ? array_values($validated['options']) : null;

            $question = AssessmentQuestion::create([
                'section_name' => $validated['section_name'],
                'question_text' => $validated['question_text'],
                'question_type' => $questionType,
                'options' => $options,
                'display_order' => (int) $validated['display_order'],
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $audit->log(
                actor: $actor,
                action: 'created',
                entityName: 'assessment_questions',
                recordId: $question->id,
                newValues: [
                    'section_name' => $question->section_name,
                    'question_text' => $question->question_text,
                    'question_type' => $question->question_type,
                    'options' => $question->options,
                    'display_order' => $question->display_order,
                    'is_active' => $question->is_active,
                ],
                request: $request,
            );

            return $question;
        });

        return ApiResponse::success(
            $this->assessmentQuestionPayload($question),
            'Assessment question created successfully',
            status: 201,
        );
    }
}
