<?php

namespace App\Children;

use App\Exceptions\ChildRegistrationException;
use App\Models\ConsentType;
use Carbon\CarbonImmutable;

/**
 * Validates and resolves the consents supplied for a paper-based registration.
 *
 * Shared by the direct registration workflow and the workbook importer so both
 * paths enforce exactly the same rules (D-050): no digital acceptance, the
 * approved version + text snapshot are required, and each required type is
 * recorded once with a non-future acceptance date.
 */
final class ConsentInputValidator
{
    /**
     * @param  array<int, array<string, mixed>>  $provided
     * @return array<int, array{consent_type_id: string, consent_version: string, consent_text_snapshot: string, accepted_at: CarbonImmutable}>
     *
     * @throws ChildRegistrationException
     */
    public function resolve(array $provided): array
    {
        $requiredTypes = ConsentType::query()
            ->where('is_required', true)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->get();

        if ($requiredTypes->isEmpty()) {
            throw new ChildRegistrationException(
                'CONSENT_TYPES_NOT_CONFIGURED',
                'No approved required consent types are configured.',
            );
        }

        $providedIds = array_values(array_map(
            fn (array $consent): string => (string) $consent['consent_type_id'],
            $provided,
        ));

        if (count($providedIds) !== count(array_unique($providedIds))) {
            throw new ChildRegistrationException(
                'CONSENT_DUPLICATE',
                'Each consent type may be recorded only once.',
            );
        }

        $knownTypes = ConsentType::query()
            ->whereIn('id', $providedIds)
            ->get()
            ->keyBy('id');

        $unknownIds = array_values(array_filter(
            $providedIds,
            fn (string $id): bool => ! $knownTypes->has($id),
        ));

        if ($unknownIds !== []) {
            throw new ChildRegistrationException(
                'CONSENT_TYPE_INVALID',
                'One or more consents do not match an approved consent type.',
                ['consent_type_ids' => $unknownIds],
            );
        }

        $requiredIds = $requiredTypes->pluck('id')->all();
        $missingIds = array_values(array_diff($requiredIds, $providedIds));

        if ($missingIds !== []) {
            throw new ChildRegistrationException(
                'CONSENTS_INCOMPLETE',
                'All required consents must be recorded.',
                ['missing_consent_type_ids' => $missingIds],
            );
        }

        // V1 has no optional consent types: supplying an active but
        // non-required type is rejected until P-12 defines that policy.
        $extraIds = array_values(array_diff($providedIds, $requiredIds));

        if ($extraIds !== []) {
            throw new ChildRegistrationException(
                'CONSENT_TYPE_INVALID',
                'One or more consents do not match an approved required consent type.',
                ['consent_type_ids' => $extraIds],
            );
        }

        $now = CarbonImmutable::now();
        $resolved = [];

        foreach ($provided as $index => $consent) {
            $acceptedAt = isset($consent['accepted_at'])
                ? CarbonImmutable::parse($consent['accepted_at'])
                : $now;

            if ($acceptedAt->greaterThan($now)) {
                throw new ChildRegistrationException(
                    'CONSENT_DATE_INVALID',
                    'Consent acceptance dates cannot be in the future.',
                    ['consent_indexes' => [$index]],
                );
            }

            $resolved[] = [
                'consent_type_id' => (string) $consent['consent_type_id'],
                'consent_version' => (string) $consent['consent_version'],
                'consent_text_snapshot' => (string) $consent['consent_text_snapshot'],
                'accepted_at' => $acceptedAt,
            ];
        }

        return $resolved;
    }
}
