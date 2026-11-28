<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\AuditLogger;
use App\Http\Controllers\Api\V1\Concerns\FormatsAssessmentQuestion;
use App\Http\Requests\Api\V1\UpdateAssessmentQuestionRequest;
use App\Models\AssessmentQuestion;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class UpdateAssessmentQuestionController
{
    use FormatsAssessmentQuestion;

    public function __invoke(
        UpdateAssessmentQuestionRequest $request,
        AssessmentQuestion $question,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validated();
        $actor = $request->user();

        if (isset($validated['question_type']) && $validated['question_type'] !== 'single_choice') {
            $validated['options'] = null;
        } elseif (isset($validated['options']) && is_array($validated['options'])) {
            $validated['options'] = array_values($validated['options']);
        }

        DB::transaction(function () use ($question, $validated, $actor, $request, $audit): void {
            $question->fill($validated);

            $changes = $question->getDirty();

            if ($changes === []) {
                return;
            }

            $oldValues = [];
            $newValues = [];

            foreach (array_keys($changes) as $attribute) {
                $oldValues[$attribute] = $question->getOriginal($attribute);
                $newValues[$attribute] = $question->getAttribute($attribute);
            }

            $wasDeactivated = ($oldValues['is_active'] ?? null) === true
                && ($newValues['is_active'] ?? null) === false;

            $question->save();

            $audit->log(
                actor: $actor,
                action: $wasDeactivated ? 'deactivated' : 'updated',
                entityName: 'assessment_questions',
                recordId: $question->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );
        });

        return ApiResponse::success(
            $this->assessmentQuestionPayload($question),
            'Assessment question updated successfully',
        );
    }
}
