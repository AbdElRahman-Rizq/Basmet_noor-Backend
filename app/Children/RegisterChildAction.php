<?php

namespace App\Children;

use App\Audit\AuditLogger;
use App\Exceptions\ChildRegistrationException;
use App\Models\Child;
use App\Models\ParentProfile;
use App\Models\User;
use App\Support\ChildCodeGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Registers a child, optionally against an existing parent account, and records
 * the three paper consents in one transaction (DATABASE_DESIGN.md §9 and §10).
 *
 * D-057: a child may be registered before a parent account exists; `parent_id`
 * is then stored as NULL. No parent account is ever created implicitly.
 *
 * The child/parent names are only used to derive the code. They are never
 * written to the database, the audit log, or any response payload.
 */
final class RegisterChildAction
{
    public function __construct(
        private readonly ChildCodeGenerator $codeGenerator,
        private readonly ConsentInputValidator $consentValidator,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated registration payload.
     */
    public function execute(array $data, User $actor, ?Request $request = null): Child
    {
        return DB::transaction(function () use ($data, $actor, $request): Child {
            $parent = null;
            $parentId = $data['parent_id'] ?? null;

            if ($parentId !== null) {
                $parent = ParentProfile::query()
                    ->whereNull('deleted_at')
                    ->find($parentId);

                if ($parent === null) {
                    throw new ChildRegistrationException(
                        'PARENT_NOT_FOUND',
                        'The selected parent account is not available.',
                        ['parent_id' => $parentId],
                    );
                }
            }

            $consents = $this->consentValidator->resolve($data['consents']);
            $code = $this->generateCode($data['child_name'], $data['parent_name']);

            $child = Child::create([
                'parent_id' => $parent?->id,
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
