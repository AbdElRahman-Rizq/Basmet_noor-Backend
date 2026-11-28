<?php

namespace App\Models;

use App\Authorization\PermissionResolver;
use App\Exceptions\CaseAssignmentException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CaseFile extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'cases';

    protected $fillable = [
        'child_id',
        'branch_id',
        'specialist_id',
        'assigned_at',
        'assigned_by_user_id',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
        ];
    }

    public function child(): BelongsTo
    {
        return $this->belongsTo(Child::class);
    }

    public function isAssigned(): bool
    {
        return $this->specialist_id !== null;
    }

    /**
     * Assignment gate for every clinical action (D-024, DATABASE_DESIGN.md §6).
     *
     * Every future plan, goal, progress, report, and homework action MUST call
     * this before touching case data. `status` is deliberately never consulted:
     * its vocabulary is not approved yet (P-05), so it cannot act as a gate.
     *
     * @throws CaseAssignmentException with code CASE_NOT_ASSIGNED.
     */
    public function requireAssigned(): void
    {
        if (! $this->isAssigned()) {
            throw CaseAssignmentException::notAssigned();
        }
    }

    /**
     * Restricts a case query to the rows this actor may see (D-019/D-020).
     *
     * This is an explicit query scope, never a global scope: other queries are
     * unaffected. `cases.view_all` sees everything; `cases.view_assigned` sees
     * only rows assigned to the actor's specialist profile. A user with neither
     * permission sees nothing (the route already rejects them with 403).
     */
    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        $permissions = app(PermissionResolver::class);

        if ($permissions->allows($actor, 'cases.view_all')) {
            return $query;
        }

        if ($permissions->allows($actor, 'cases.view_assigned')) {
            $specialistId = $actor->specialist?->id;

            return $specialistId === null
                ? $query->whereRaw('1 = 0')
                : $query->where('specialist_id', $specialistId);
        }

        return $query->whereRaw('1 = 0');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(Specialist::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function treatmentPlans(): HasMany
    {
        return $this->hasMany(TreatmentPlan::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    public function homework(): HasMany
    {
        return $this->hasMany(Homework::class);
    }
}
