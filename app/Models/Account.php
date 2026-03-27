<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public const TYPES = ['COURANT', 'EPARGNE', 'MINEUR'];
    public const STATUSES = ['ACTIVE', 'BLOCKED', 'CLOSED'];

    protected $casts = [
        'balance' => 'decimal:2',
        'overdraft_limit' => 'decimal:2',
        'interest_rate' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
                    ->using(AccountUser::class)
                    ->withPivot('accepted_closure')
                    ->withTimestamps();
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
    
    public function blocks(): HasMany
    {
        return $this->hasMany(BlockedAccount::class);
    }

    public function sentTransfers(): HasMany
    {
        return $this->hasMany(Transfer::class, 'from_account_id');
    }

    public function receivedTransfers(): HasMany
    {
        return $this->hasMany(Transfer::class, 'to_account_id');
    }

    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    public function scopeWithStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'ACTIVE');
    }

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE';
    }

    public function isBlocked(): bool
    {
        return $this->status === 'BLOCKED';
    }

    public function isClosed(): bool
    {
        return $this->status === 'CLOSED';
    }

    public function canWithdraw(): bool
    {
        return $this->isActive();
    }

    public function canReceiveTransfer(): bool
    {
        return $this->isActive();
    }

    public function getAvailableBalance(): float
    {
        $balance = $this->balance;
        if ($this->type === 'COURANT') {
            $balance += $this->overdraft_limit ?? 0;
        }
        return $balance;
    }

    public function getTypeLabel(): string
    {
        return match($this->type) {
            'COURANT' => 'Compte courant',
            'EPARGNE' => 'Compte épargne',
            'MINEUR' => 'Compte mineur',
            default => 'Inconnu'
        };
    }

    public function getStatusLabel(): string
    {
        return match($this->status) {
            'ACTIVE' => 'Actif',
            'BLOCKED' => 'Bloqué',
            'CLOSED' => 'Clôturé',
            default => 'Inconnu'
        };
    }

    public function hasOverdraft(): bool
    {
        return $this->type === 'COURANT' && ($this->overdraft_limit ?? 0) > 0;
    }

    public function isMinorAccount(): bool
    {
        return $this->type === 'MINEUR';
    }

    public function isSavingsAccount(): bool
    {
        return $this->type === 'EPARGNE';
    }

    public function getCurrentMonthWithdrawals(): int
    {
        return $this->transactions()
            ->whereIn('type', ['WITHDRAWAL', 'TRANSFER_OUT'])
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->count();
    }

    public function getCurrentMonthWithdrawalTotal(): float
    {
        return $this->transactions()
            ->whereIn('type', ['WITHDRAWAL', 'TRANSFER_OUT'])
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->sum('amount');
    }
}