<?php

namespace App\Children;

use App\Audit\AuditLogger;
use App\Models\Child;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Applies the approved administrative child update (D-064).
 *
 * Only age, nationality, and neighborhood are written. Sending age always
 * re-stamps age_recorded_at with today's date (D-046); the client can never
 * set it. The child code and the sequence number are never touched.
 *
 * A request that changes nothing still succeeds but writes no audit row, so
 * the audit trail never claims an update that did not happen. Only genuinely
 * dirty columns appear in the old/new audit payload.
 */
final class UpdateChildAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  Validated update payload.
     */
    public function execute(Child $child, array $data, User $actor, ?Request $request = null): Child
    {
        return DB::transaction(function () use ($child, $data, $actor, $request): Child {
            $child->fill(Arr::only($data, ['age', 'nationality', 'neighborhood']));

            if (array_key_exists('age', $data)) {
                $child->age_recorded_at = now()->toDateString();
            }

            $changes = $child->getDirty();

            if ($changes === []) {
                return $child;
            }

            $oldValues = [];
            $newValues = [];

            foreach (array_keys($changes) as $attribute) {
                $oldValues[$attribute] = $this->auditValue($attribute, $child->getOriginal($attribute));
                $newValues[$attribute] = $this->auditValue($attribute, $changes[$attribute]);
            }

            $child->save();

            $this->audit->log(
                actor: $actor,
                action: 'updated',
                entityName: 'children',
                recordId: $child->id,
                oldValues: $oldValues,
                newValues: $newValues,
                request: $request,
            );

            return $child;
        });
    }

    /**
     * Keeps date columns in the same Y-m-d form in both audit sides.
     */
    private function auditValue(string $attribute, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return $attribute === 'age_recorded_at'
            ? CarbonImmutable::parse($value)->toDateString()
            : $value;
    }
}
