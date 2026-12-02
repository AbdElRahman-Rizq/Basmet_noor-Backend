<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\FormatsConsentType;
use App\Models\ConsentType;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Lists the consent types a child registration must record.
 *
 * Only active types are returned, ordered by display_order: an inactive type
 * cannot be recorded, and the validator requires exactly the active required
 * set (ConsentInputValidator). The payload flags `is_required` so the form
 * can tell mandatory types apart from optional ones.
 */
final class ListConsentTypesController
{
    use FormatsConsentType;

    public function __invoke(): JsonResponse
    {
        $types = ConsentType::query()
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        return ApiResponse::success(
            $types->map(fn (ConsentType $type): array => $this->consentTypePayload($type))->all(),
            'Consent types retrieved successfully',
        );
    }
}
