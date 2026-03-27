<?php

namespace App\Services;

use App\Models\Account;
use App\Models\MonthlyConfig;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class AccountService
{
    public function applyMonthlyFees()
    {
        Log::info('Starting monthly fees application');

        $feeAmount = $this->getMonthlyFee();
        $currentAccounts = Account::where('type', 'COURANT')
            ->where('status', 'ACTIVE')
            ->get();

        foreach ($currentAccounts as $account) {
            DB::beginTransaction();
            try {
                if ($account->balance >= $feeAmount) {
                    // Apply fee
                    $account->decrement('balance', $feeAmount);

                    Transaction::create([
                        'reference' => 'FEE' . date('Ym') . str_pad($account->id, 6, '0', STR_PAD_LEFT),
                        'account_id' => $account->id,
                        'type' => 'FEE',
                        'amount' => $feeAmount,
                        'balance_after' => $account->balance - $feeAmount,
                        'description' => 'Frais de tenue de compte mensuels',
                    ]);

                    Log::info("Fee applied to account {$account->id}: {$feeAmount} MAD");
                } else {
                    // Block account and record failed fee
                    $account->update([
                        'status' => 'BLOCKED',
                        'block_reason' => 'Solde insuffisant pour prélever les frais mensuels'
                    ]);

                    Transaction::create([
                        'reference' => 'FAIL' . date('Ym') . str_pad($account->id, 6, '0', STR_PAD_LEFT),
                        'account_id' => $account->id,
                        'type' => 'FEE_FAILED',
                        'amount' => $feeAmount,
                        'balance_after' => $account->balance,
                        'description' => 'Échec du prélèvement des frais mensuels - solde insuffisant',
                    ]);

                    Log::warning("Account {$account->id} blocked due to insufficient balance for fees");
                }

                DB::commit();
            } catch (\Exception $e) {
                DB::rollback();
                Log::error("Error applying fees to account {$account->id}: " . $e->getMessage());
            }
        }

        Log::info('Monthly fees application completed');
    }

    public function applyMonthlyInterests()
    {
        Log::info('Starting monthly interest application');

        $interestAccounts = Account::whereIn('type', ['EPARGNE', 'MINEUR'])
            ->where('status', 'ACTIVE')
            ->get();

        foreach ($interestAccounts as $account) {
            DB::beginTransaction();
            try {
                $interestAmount = $this->calculateInterest($account);
                
                if ($interestAmount > 0) {
                    $account->increment('balance', $interestAmount);

                    Transaction::create([
                        'reference' => 'INT' . date('Ym') . str_pad($account->id, 6, '0', STR_PAD_LEFT),
                        'account_id' => $account->id,
                        'type' => 'INTEREST',
                        'amount' => $interestAmount,
                        'balance_after' => $account->balance + $interestAmount,
                        'description' => 'Intérêts mensuels - Taux: ' . $account->interest_rate . '%',
                    ]);

                    Log::info("Interest applied to account {$account->id}: {$interestAmount} MAD");
                }

                DB::commit();
            } catch (\Exception $e) {
                DB::rollback();
                Log::error("Error applying interest to account {$account->id}: " . $e->getMessage());
            }
        }

        Log::info('Monthly interest application completed');
    }

    private function calculateInterest(Account $account): float
    {
        $annualRate = $account->interest_rate ?? 0;
        $monthlyRate = $annualRate / 12 / 100;
        
        return round($account->balance * $monthlyRate, 2);
    }

    private function getMonthlyFee(): float
    {
        $config = MonthlyConfig::where('key', 'monthly_fee_current_account')->first();
        return $config ? (float) $config->value : 50.0;
    }

    public function canWithdraw(Account $account, float $amount): array
    {
        if ($account->status !== 'ACTIVE') {
            return ['can' => false, 'reason' => 'Le compte doit être actif'];
        }

        // Check sufficient balance (with overdraft for current accounts)
        $availableBalance = $account->balance;
        if ($account->type === 'COURANT') {
            $availableBalance += $account->overdraft_limit ?? 0;
        }

        if ($amount > $availableBalance) {
            return ['can' => false, 'reason' => 'Solde insuffisant'];
        }

        // Check withdrawal limits
        $withdrawalLimit = $this->getWithdrawalLimit($account->type);
        if ($withdrawalLimit > 0) {
            $withdrawalsThisMonth = $this->getWithdrawalCountThisMonth($account);
            if ($withdrawalsThisMonth >= $withdrawalLimit) {
                return ['can' => false, 'reason' => "Limite de {$withdrawalLimit} retraits/mois dépassée"];
            }
        }

        return ['can' => true];
    }

    private function getWithdrawalLimit(string $accountType): int
    {
        switch ($accountType) {
            case 'EPARGNE':
                return 3;
            case 'MINEUR':
                return 2;
            default:
                return 0; // Unlimited for current accounts
        }
    }

    private function getWithdrawalCountThisMonth(Account $account): int
    {
        return $account->transactions()
            ->whereIn('type', ['WITHDRAWAL', 'TRANSFER_OUT'])
            ->whereMonth('created_at', Carbon::now()->month)
            ->whereYear('created_at', Carbon::now()->year)
            ->count();
    }

    public function validateAccountCreation(array $data, User $user): array
    {
        // Check if user is trying to create a minor account for themselves
        if ($data['type'] === 'MINEUR') {
            $userAge = $user->birth_date->age;
            if ($userAge >= 18) {
                return ['valid' => false, 'message' => 'Un majeur ne peut pas créer de compte mineur pour lui-même'];
            }

            // Validate guardian
            if (!isset($data['guardian_id'])) {
                return ['valid' => false, 'message' => 'Un compte mineur nécessite un tuteur'];
            }

            $guardian = User::find($data['guardian_id']);
            if (!$guardian || $guardian->birth_date->age < 18) {
                return ['valid' => false, 'message' => 'Le tuteur doit être majeur'];
            }
        }

        // Validate overdraft limit for current accounts
        if ($data['type'] === 'COURANT' && isset($data['overdraft_limit'])) {
            $maxOverdraft = $this->getMaxOverdraftLimit();
            if ($data['overdraft_limit'] > $maxOverdraft) {
                return ['valid' => false, 'message' => "Le découvert autorisé ne peut pas dépasser {$maxOverdraft} MAD"];
            }
        }

        // Validate interest rate for savings accounts
        if ($data['type'] === 'EPARGNE' && isset($data['interest_rate'])) {
            $maxRate = $this->getMaxInterestRate();
            if ($data['interest_rate'] > $maxRate) {
                return ['valid' => false, 'message' => "Le taux d'intérêt ne peut pas dépasser {$maxRate}%"];
            }
        }

        return ['valid' => true];
    }

    private function getMaxOverdraftLimit(): float
    {
        $config = MonthlyConfig::where('key', 'max_overdraft_limit')->first();
        return $config ? (float) $config->value : 10000.0;
    }

    private function getMaxInterestRate(): float
    {
        $config = MonthlyConfig::where('key', 'max_interest_rate')->first();
        return $config ? (float) $config->value : 5.0;
    }
}
