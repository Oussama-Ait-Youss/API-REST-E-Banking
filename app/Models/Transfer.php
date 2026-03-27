<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transfer extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public const STATUSES = ['PENDING', 'COMPLETED', 'FAILED'];

    protected $casts = [
        'amount' => 'decimal:2',
        'executed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function scopeWithStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeBetweenAccounts($query, $fromAccountId, $toAccountId)
    {
        return $query->where(function($q) use ($fromAccountId, $toAccountId) {
            $q->where('from_account_id', $fromAccountId)
              ->orWhere('to_account_id', $toAccountId);
        });
    }

    public function isCompleted(): bool
    {
        return $this->status === 'COMPLETED';
    }

    public function isPending(): bool
    {
        return $this->status === 'PENDING';
    }

    public function isFailed(): bool
    {
        return $this->status === 'FAILED';
    }

    public function getStatusLabel(): string
    {
        return match($this->status) {
            'PENDING' => 'En attente',
            'COMPLETED' => 'Complété',
            'FAILED' => 'Échoué',
            default => 'Inconnu'
        };
    }
}
