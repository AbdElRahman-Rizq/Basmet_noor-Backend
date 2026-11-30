<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Specialist extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'user_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The single eligibility rule for case assignment (T-3.13 / D2.10).
     *
     * A specialist can be assigned only when the specialists row is not
     * soft-deleted and its user is an active, non-deleted SPECIALIST. The
     * assign action and the picker list both build on this scope, so the two
     * definitions cannot drift apart.
     *
     * @param  Builder<Specialist>  $query
     * @return Builder<Specialist>
     */
    public function scopeEligibleForAssignment(Builder $query): Builder
    {
        return $query->whereHas('user', function (Builder $user): void {
            $user->where('is_active', true)
                ->whereHas('role', fn (Builder $role) => $role->where('name', Role::SPECIALIST));
        });
    }

    public function cases(): HasMany
    {
        return $this->hasMany(CaseFile::class);
    }

    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(TreatmentPlan::class, 'plan_specialists', 'specialist_id', 'plan_id');
    }
}
