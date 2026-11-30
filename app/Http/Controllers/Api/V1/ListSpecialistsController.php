<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Specialist;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Read-only picker data for the assign-specialist screen (T-3.13 follow-up).
 *
 * Eligibility comes from Specialist::eligibleForAssignment() — the same scope
 * the assign action uses — so the picker can never offer someone the endpoint
 * would reject.
 *
 * Not paginated on purpose: the complete eligible set is required for the
 * picker to work, it is bounded by the number of staff accounts, and a
 * paginated list would silently hide assignable specialists.
 */
final class ListSpecialistsController
{
    public function __invoke(): JsonResponse
    {
        $specialists = Specialist::query()
            ->eligibleForAssignment()
            ->with('user:id,name')
            ->orderBy(
                User::query()->select('name')->whereColumn('users.id', 'specialists.user_id'),
            )
            ->orderBy('specialists.id')
            ->get()
            ->map(fn (Specialist $specialist): array => [
                'id' => $specialist->id,
                'name' => $specialist->user->name,
            ])
            ->all();

        return ApiResponse::success($specialists, 'Specialists retrieved successfully');
    }
}
