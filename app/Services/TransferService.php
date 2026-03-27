<?php

namespace App\Services;

use App\Models\Account;
use App\Models\MonthlyConfig;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;

class TransferService
{
    public function validateTransfer(Account $fromAccount, Account $toAccount, float $amount, User $user): array
    {
        // Check if user is owner or guardian of from account
        if (!$fromAccount->users->contains($user->id)) {
            if ($fromAccount->type === 'MINEUR' && $fromAccount->guardian_id !== $user->id) {
                return ['valid' => false, 'message' => 'Seul le tuteur peut initier un virement depuis un compte mineur'];
            }
            return ['valid' => false, 'message' => 'Vous n\'êtes pas titulaire de ce compte'];
        }

        // Check account status
        if ($fromAccount->status !== 'ACTIVE') {
            return ['valid' => false, 'message' => 'Le compte émetteur doit être actif'];
        }

        if ($toAccount->status !== 'ACTIVE') {
            return ['valid' => false, 'message' => 'Le compte destinataire doit être actif'];
        }

        // Check sufficient balance (except for current accounts with overdraft)
        $availableBalance = $fromAccount->balance;
        if ($fromAccount->type === 'COURANT') {
            $availableBalance += $fromAccount->overdraft_limit ?? 0;
        }

        if ($amount > $availableBalance) {
            return ['valid' => false, 'message' => 'Solde insuffisant'];
        }

        // Check withdrawal limits for savings accounts
        if ($fromAccount->type === 'EPARGNE') {
            $withdrawalsThisMonth = $this->getWithdrawalCountThisMonth($fromAccount, 'TRANSFER_OUT');
            if ($withdrawalsThisMonth >= 3) {
                return ['valid' => false, 'message' => 'Limite de 3 retraits/mois dépassée pour un compte épargne'];
            }
        }

        // Check withdrawal limits for minor accounts
        if ($fromAccount->type === 'MINEUR') {
            $withdrawalsThisMonth = $this->getWithdrawalCountThisMonth($fromAccount, 'TRANSFER_OUT');
            if ($withdrawalsThisMonth >= 2) {
                return ['valid' => false, 'message' => 'Limite de 2 retraits/mois dépassée pour un compte mineur'];
            }
        }

        // Check daily limit
        $dailyLimit = $this->getDailyLimit();
        $dailyTotal = $this->getDailyTransferTotal($fromAccount);
        if (($dailyTotal + $amount) > $dailyLimit) {
            return ['valid' => false, 'message' => 'Limite journalière de ' . $dailyLimit . ' MAD dépassée'];
        }

        return ['valid' => true];
    }

    private function getWithdrawalCountThisMonth(Account $account, string $transactionType): int
    {
        return $account->transactions()
            ->where('type', $transactionType)
            ->whereMonth('created_at', Carbon::now()->month)
            ->whereYear('created_at', Carbon::now()->year)
            ->count();
    }

    private function getDailyLimit(): float
    {
        $config = MonthlyConfig::where('key', 'daily_transfer_limit')->first();
        return $config ? (float) $config->value : 10000.0;
    }

    private function getDailyTransferTotal(Account $account): float
    {
        return $account->transactions()
            ->where('type', 'TRANSFER_OUT')
            ->whereDate('created_at', Carbon::today())
            ->sum('amount');
    }
}
