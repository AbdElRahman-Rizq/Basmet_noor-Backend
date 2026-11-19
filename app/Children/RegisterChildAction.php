<?php

namespace App\Children;

use App\Audit\AuditLogger;
use App\Exceptions\ChildRegistrationException;
use App\Models\Child;
use App\Models\ConsentType;
use App\Models\ParentProfile;
use App\Models\User;
use App\Support\ChildCodeGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Registers a child against an existing parent account and records the three
 * paper consents in one transaction (DATABASE_DESIGN.md §9 and §10).
 *
 * The child/parent names are only used to derive the code. They are never
 * written to the database, the audit log, or any response payload.
 */
final class RegisterChildAction
{
    public function __construct(
        private readonly ChildCodeGenerator $codeGenerator,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated registration payload.
     */
    public function execute(array $data, User $actor, ?Request $request = null): Child
    {
        return DB::transaction(function () use ($data, $actor, $request): Child {
            $parent = ParentProfile::query()
                ->whereNull('deleted_at')
                ->find($data['parent_id']);

            if ($parent === null) {
                throw new ChildRegistrationException(
                    'PARENT_NOT_FOUND',
                    'The selected parent account is not available.',
                    ['parent_id' => $data['parent_id']],
                );
            }

            $consents = $this->resolveConsents($data['consents']);
            $code = $this->generateCode($data['child_name'], $data['parent_name']);

            $child = Child::create([
                'parent_id' => $parent->id,
                'child_code' => $code['child_code'],
                'sequence_number' => $code['sequence_number'],
                'age' => $data['age'],
                'age_recorded_at' => $data['age_recorded_at'] ?? now()->toDateString(),
                'nationality' => $data['nationality'],
                'neighborhood' => $data['neighborhood'],
                'initial_problem' => $data['initial_problem'],
                'knowledge_source_id' => $data['knowledge_source_id'] ?? null,
                'identity_verified' => $data['identity_verified'] ?? false,
            ]);

            $recordedConsents = [];

            foreach ($consents as $consent) {
                $child->consents()->create([
                    'consent_type_id' => $consent['consent_type_id'],
                    'accepted_at' => $consent['accepted_at'],
                    'accepted_by_user_id' => null,
                    'recorded_by_user_id' => $actor->id,
                    'consent_version' => $consent['consent_version'],
                    'consent_text_snapshot' => $consent['consent_text_snapshot'],
                ]);

                $recordedConsents[] = [
                    'consent_type_id' => $consent['consent_type_id'],
                    'consent_version' => $consent['consent_version'],
                    'accepted_at' => $consent['accepted_at']->toIso8601String(),
                ];
            }

            $this->audit->log(
                actor: $actor,
                action: 'created',
                entityName: 'children',
                recordId: $child->id,
                newValues: [
                    'parent_id' => $child->parent_id,
                    'child_code' => $child->child_code,
                    'sequence_number' => $child->sequence_number,
                    'age' => $child->age,
                    'age_recorded_at' => $child->age_recorded_at?->toDateString(),
                    'nationality' => $child->nationality,
                    'neighborhood' => $child->neighborhood,
                    'initial_problem' => $child->initial_problem,
                    'knowledge_source_id' => $child->knowledge_source_id,
                    'identity_verified' => $child->identity_verified,
                    'consents' => $recordedConsents,
                ],
                request: $request,
            );

            return $child->load('consents');
        });
    }

    /**
     * Resolve and validate the supplied consents against the currently
     * required, active consent types.
     *
     * @param  array<int, array<string, mixed>>  $provided
     * @return array<int, array{consent_type_id: string, consent_version: string, consent_text_snapshot: string, accepted_at: CarbonImmutable}>
     */
    private function resolveConsents(array $provided): array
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

    /**
     * @return array{child_code: string, sequence_number: int}
     */
    private function generateCode(string $childName, string $parentName): array
    {
        try {
            return $this->codeGenerator->generate($childName, $parentName);
        } catch (InvalidArgumentException) {
            // P-03 fallback is not decided: reject safely, never echo names.
            throw new ChildRegistrationException(
                'CHILD_NAME_UNCONFIRMABLE',
                'The provided names do not meet the approved child-code requirements.',
                ['fields' => ['child_name', 'parent_name']],
            );
        }
    }
}
