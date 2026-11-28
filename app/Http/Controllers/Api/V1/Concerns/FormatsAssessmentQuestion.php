<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\AssessmentQuestion;

trait FormatsAssessmentQuestion
{
    /**
     * @return array<string, mixed>
     */
    protected function assessmentQuestionPayload(AssessmentQuestion $question): array
    {
        return [
            'id' => $question->id,
            'section_name' => $question->section_name,
            'question_text' => $question->question_text,
            'question_type' => $question->question_type,
            'options' => $question->options,
            'display_order' => $question->display_order,
            'is_active' => $question->is_active,
            'created_at' => $question->created_at?->toIso8601String(),
            'updated_at' => $question->updated_at?->toIso8601String(),
        ];
    }
}
