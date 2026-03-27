<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transaction extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public const TYPES = [
        'DEPOSIT',
        'WITHDRAWAL',
        'TRANSFER_IN',
        'TRANSFER_OUT',
        'FEE',
        'FEE_FAILED',
        'INTEREST'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'balance_after' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    public function scopeForAccount($query, $accountId)
    {
        return $query->where('account_id', $accountId);
    }

    public function scopeBetweenDates($query, $startDate, $endDate)
    {
        return $query->whereBetween('created_at', [$startDate, $endDate]);
    }

    public function isDebit(): bool
    {
        return in_array($this->type, ['WITHDRAWAL', 'TRANSFER_OUT', 'FEE', 'FEE_FAILED']);
    }

    public function isCredit(): bool
    {
        return in_array($this->type, ['DEPOSIT', 'TRANSFER_IN', 'INTEREST']);
    }

    public function getTypeLabel(): string
    {
        return match($this->type) {
            'DEPOSIT' => 'Dépôt',
            'WITHDRAWAL' => 'Retrait',
            'TRANSFER_IN' => 'Virement reçu',
            'TRANSFER_OUT' => 'Virement émis',
            'FEE' => 'Frais',
            'FEE_FAILED' => 'Frais échoués',
            'INTEREST' => 'Intérêts',
            default => 'Inconnu'
        };
    }
}