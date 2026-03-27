<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Carbon\Carbon;

class User extends Authenticatable implements JWTSubject
{
    use HasFactory, Notifiable;

    protected $guarded = ['id'];

    public const ROLES = ['client', 'admin'];

    protected $casts = [
        'birth_date' => 'date',
        'password' => 'hashed',
        'birth_date' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['age', 'full_name'];

    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class)
                    ->using(AccountUser::class)
                    ->withPivot('accepted_closure')
                    ->withTimestamps();
    }

    public function guardedAccounts(): HasMany
    {
        return $this->hasMany(Account::class, 'guardian_id');
    }

    public function initiatedTransfers(): HasMany
    {
        return $this->hasMany(Transfer::class, 'initiated_by');
    }

    public function blockedAccounts(): HasMany
    {
        return $this->hasMany(BlockedAccount::class, 'admin_id');
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [
            'role' => $this->role
        ];
    }

        public function getAgeAttribute(): ?int
    {
        if (!$this->birth_date) {
            return null;
        }
        
        return $this->birth_date->age;
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function isAdult(): bool
    {
        return $this->age >= 18;
    }

    public function isMinor(): bool
    {
        return $this->age < 18;
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isClient(): bool
    {
        return $this->role === 'client';
    }

    public function hasAccount(Account $account): bool
    {
        return $this->accounts()->where('account_id', $account->id)->exists();
    }

    public function isGuardianOf(Account $account): bool
    {
        return $account->guardian_id === $this->id;
    }

    public function canAccessAccount(Account $account): bool
    {
        return $this->hasAccount($account) || $this->isGuardianOf($account) || $this->isAdmin();
    }

    public function canInitiateTransferFrom(Account $account): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if ($this->hasAccount($account)) {
            if ($account->type === 'MINEUR') {
                return false; // Only guardian can initiate transfers from minor accounts
            }
            return true;
        }

        if ($this->isGuardianOf($account) && $account->type === 'MINEUR') {
            return true;
        }

        return false;
    }

    public function scopeAdults($query)
    {
        return $query->whereDate('birth_date', '<=', Carbon::now()->subYears(18));
    }

    public function scopeMinors($query)
    {
        return $query->whereDate('birth_date', '>', Carbon::now()->subYears(18));
    }

    public function scopeWithRole($query, $role)
    {
        return $query->where('role', $role);
    }

    public function getActiveAccounts()
    {
        return $this->accounts()->where('status', 'ACTIVE')->get();
    }

    public function getTotalBalance(): float
    {
        return $this->getActiveAccounts()->sum('balance');
    }

    public function getAccountByType(string $type)
    {
        return $this->accounts()->where('type', $type)->where('status', 'ACTIVE')->get();
    }
}