<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /** Mirrors the DB default so new in-memory users are not treated as inactive. */
    protected $attributes = ['is_active' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'tours_seen' => 'array',
        ];
    }

    /** Roles that use the Filament admin back-office (/admin). */
    public const ADMIN_PANEL_ROLES = ['super_admin', 'superadmin', 'manager'];

    /**
     * Panel gate, checked by Filament on every request. Filament is only the
     * admin back-office (/admin): super admins and managers. Collectors, legal,
     * finance and schools do all their work in the web app (/app, /portal).
     * Without this, Filament lets everyone in locally and nobody in production.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin'
            && $this->is_active
            && ! $this->isSchoolScoped()
            && $this->hasAnyRole(self::ADMIN_PANEL_ROLES);
    }

    /** Guided tour of a page (route name) already seen: then it no longer opens by itself. */
    public function hasSeenTour(string $page): bool
    {
        return in_array($page, $this->tours_seen ?? [], true);
    }

    public function markTourSeen(string $page): void
    {
        if (! $this->hasSeenTour($page)) {
            $this->forceFill(['tours_seen' => [...($this->tours_seen ?? []), $page]])->save();
        }
    }

    /**
     * Schools assigned to this user (for school-scoped roles like school_viewer).
     */
    public function schools(): BelongsToMany
    {
        return $this->belongsToMany(School::class)->withTimestamps();
    }

    public function debtAssignments(): HasMany
    {
        return $this->hasMany(DebtAssignment::class, 'collector_id');
    }

    public function activeDebtAssignments(): HasMany
    {
        return $this->hasMany(DebtAssignment::class, 'collector_id')->whereNull('ended_at');
    }

    public function collectionActions(): HasMany
    {
        return $this->hasMany(CollectionAction::class, 'user_id');
    }

    public function collectionTasks(): HasMany
    {
        return $this->hasMany(CollectionTask::class, 'assigned_to');
    }

    /**
     * Determine whether the user is restricted to their assigned schools.
     */
    public function isSchoolScoped(): bool
    {
        return $this->hasRole('school_viewer')
            && ! $this->hasAnyRole(['super_admin', 'superadmin', 'manager']);
    }

    /**
     * Determine whether the user operates strictly as a collector (not manager/admin).
     */
    public function isCollectorOnly(): bool
    {
        return $this->hasRole('collector')
            && ! $this->hasAnyRole(['super_admin', 'superadmin', 'manager']);
    }

    /**
     * Determine whether the user can access the given school.
     */
    public function canAccessSchool(School $school): bool
    {
        return $this->canAccessSchoolId((int) $school->getKey());
    }

    public function canAccessSchoolId(int $schoolId): bool
    {
        if (! $this->isSchoolScoped()) {
            return true;
        }

        return $this->schools()->whereKey($schoolId)->exists();
    }
}
