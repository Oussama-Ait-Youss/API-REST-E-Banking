<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\MonthlyConfig;
use App\Services\TransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class TransferController extends Controller
{
    protected $transferService;

    public function __construct(TransferService $transferService)
    {
        $this->transferService = $transferService;
    }

    public function store(Request $request)
    {
        $request->validate([
            'from_account_id' => 'required|exists:accounts,id',
            'to_account_id' => 'required|exists:accounts,id|different:from_account_id',
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'nullable|string|max:255',
        ]);

        $user = Auth::guard('api')->user();
        $fromAccount = Account::findOrFail($request->from_account_id);
        $toAccount = Account::findOrFail($request->to_account_id);

        // Business rules validation
        $validationResult = $this->transferService->validateTransfer($fromAccount, $toAccount, $request->amount, $user);
        if (!$validationResult['valid']) {
            return response()->json(['error' => $validationResult['message']], 422);
        }

        DB::beginTransaction();
        try {
            $transfer = Transfer::create([
                'reference' => 'TR' . str_pad(Transfer::count() + 1, 8, '0', STR_PAD_LEFT),
                'from_account_id' => $fromAccount->id,
                'to_account_id' => $toAccount->id,
                'amount' => $request->amount,
                'reason' => $request->reason,
                'status' => 'COMPLETED',
                'initiated_by' => $user->id,
                'executed_at' => now(),
            ]);

            // Create debit transaction
            $debitTransaction = Transaction::create([
                'reference' => 'TX' . str_pad(Transaction::count() + 1, '0', STR_PAD_LEFT),
                'account_id' => $fromAccount->id,
                'type' => 'TRANSFER_OUT',
                'amount' => $request->amount,
                'balance_after' => $fromAccount->balance - $request->amount,
                'description' => 'Virement vers ' . $toAccount->account_number . ' - ' . ($request->reason ?? 'Sans motif'),
                'transfer_id' => $transfer->id,
            ]);

            // Create credit transaction
            $creditTransaction = Transaction::create([
                'reference' => 'TX' . str_pad(Transaction::count() + 1, '0', STR_PAD_LEFT),
                'account_id' => $toAccount->id,
                'type' => 'TRANSFER_IN',
                'amount' => $request->amount,
                'balance_after' => $toAccount->balance + $request->amount,
                'description' => 'Virement de ' . $fromAccount->account_number . ' - ' . ($request->reason ?? 'Sans motif'),
                'transfer_id' => $transfer->id,
            ]);

            // Update account balances
            $fromAccount->decrement('balance', $request->amount);
            $toAccount->increment('balance', $request->amount);

            DB::commit();
            return response()->json($transfer->load(['fromAccount', 'toAccount', 'initiatedBy']), 201);
        } catch (\Exception $e) {
            DB::rollback();
            
            // Mark transfer as failed
            $transfer->update(['status' => 'FAILED']);
            
            return response()->json(['error' => 'Erreur lors du virement'], 500);
        }
    }

    public function show($id)
    {
        $user = Auth::guard('api')->user();
        $transfer = Transfer::with(['fromAccount.users', 'toAccount.users', 'initiatedBy'])->findOrFail($id);

        // Check if user has access to this transfer
        $hasAccess = $transfer->fromAccount->users->contains($user->id) || 
                    $transfer->toAccount->users->contains($user->id) || 
                    $user->role === 'admin';

        if (!$hasAccess) {
            return response()->json(['error' => 'Accès non autorisé'], 403);
        }

        return response()->json($transfer);
    }

    private function validateTransferRules($fromAccount, $toAccount, $amount, $user)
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
            $withdrawalsThisMonth = $fromAccount->transactions()
                ->where('type', 'TRANSFER_OUT')
                ->whereMonth('created_at', Carbon::now()->month)
                ->whereYear('created_at', Carbon::now()->year)
                ->count();

            if ($withdrawalsThisMonth >= 3) {
                return ['valid' => false, 'message' => 'Limite de 3 retraits/mois dépassée pour un compte épargne'];
            }
        }

        // Check withdrawal limits for minor accounts
        if ($fromAccount->type === 'MINEUR') {
            $withdrawalsThisMonth = $fromAccount->transactions()
                ->where('type', 'TRANSFER_OUT')
                ->whereMonth('created_at', Carbon::now()->month)
                ->whereYear('created_at', Carbon::now()->year)
                ->count();

            if ($withdrawalsThisMonth >= 2) {
                return ['valid' => false, 'message' => 'Limite de 2 retraits/mois dépassée pour un compte mineur'];
            }
        }

        // Check daily limit (10,000 MAD by default, configurable)
        $dailyLimit = $this->getDailyLimit();
        $dailyTotal = $fromAccount->transactions()
            ->where('type', 'TRANSFER_OUT')
            ->whereDate('created_at', Carbon::today())
            ->sum('amount');

        if (($dailyTotal + $amount) > $dailyLimit) {
            return ['valid' => false, 'message' => 'Limite journalière de ' . $dailyLimit . ' MAD dépassée'];
        }

        return ['valid' => true];
    }

    private function getDailyLimit()
    {
        $config = MonthlyConfig::where('key', 'daily_transfer_limit')->first();
        return $config ? $config->value : 10000;
    }
}
