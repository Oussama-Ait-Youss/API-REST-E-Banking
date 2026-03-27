<?php

namespace App\Services;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

class MonthlyService
{
    protected $accountService;

    public function __construct(AccountService $accountService)
    {
        $this->accountService = $accountService;
    }

    public function scheduleMonthlyOperations(Schedule $schedule)
    {
        // Schedule monthly fees and interests for the 1st of each month at 00:00
        $schedule->call(function () {
            $this->runMonthlyOperations();
        })->monthlyOn(1, '00:00')->description('Apply monthly fees and interests');
    }

    public function runMonthlyOperations()
    {
        Log::info('Starting monthly operations');

        try {
            // Apply monthly fees for current accounts
            $this->accountService->applyMonthlyFees();

            // Apply monthly interests for savings and minor accounts
            $this->accountService->applyMonthlyInterests();

            Log::info('Monthly operations completed successfully');
        } catch (\Exception $e) {
            Log::error('Error during monthly operations: ' . $e->getMessage());
            throw $e;
        }
    }

    public function initializeDefaultConfigs()
    {
        $defaultConfigs = [
            [
                'key' => 'daily_transfer_limit',
                'value' => 10000,
                'description' => 'Limite journalière de virement en MAD'
            ],
            [
                'key' => 'monthly_fee_current_account',
                'value' => 50,
                'description' => 'Frais mensuels pour comptes courants en MAD'
            ],
            [
                'key' => 'max_overdraft_limit',
                'value' => 10000,
                'description' => 'Limite maximale de découvert autorisé en MAD'
            ],
            [
                'key' => 'max_interest_rate',
                'value' => 5.0,
                'description' => 'Taux d\'intérêt maximal en pourcentage'
            ],
            [
                'key' => 'default_savings_rate',
                'value' => 3.5,
                'description' => 'Taux d\'intérêt par défaut pour comptes épargne'
            ],
            [
                'key' => 'default_minor_rate',
                'value' => 2.0,
                'description' => 'Taux d\'intérêt par défaut pour comptes mineurs'
            ],
        ];

        foreach ($defaultConfigs as $config) {
            \App\Models\MonthlyConfig::updateOrCreate(
                ['key' => $config['key']],
                [
                    'value' => $config['value'],
                    'description' => $config['description']
                ]
            );
        }

        Log::info('Default monthly configurations initialized');
    }
}
