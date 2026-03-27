<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BlockedAccount;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    public function accounts()
    {
        $accounts = Account::with(['users', 'guardian'])->latest()->paginate(20);
        return response()->json($accounts);
    }

    public function block(Request $request, $id)
    {
        $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $admin = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if ($account->status === 'CLOSED') {
            return response()->json(['error' => 'Impossible de bloquer un compte clôturé'], 422);
        }

        if ($account->status === 'BLOCKED') {
            return response()->json(['error' => 'Ce compte est déjà bloqué'], 422);
        }

        DB::beginTransaction();
        try {
            $account->update([
                'status' => 'BLOCKED',
                'block_reason' => $request->reason,
            ]);

            BlockedAccount::create([
                'account_id' => $account->id,
                'admin_id' => $admin->id,
                'reason' => $request->reason,
            ]);

            DB::commit();
            return response()->json([
                'message' => 'Compte bloqué avec succès',
                'account' => $account->load(['users', 'guardian', 'blocks'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json(['error' => 'Erreur lors du blocage du compte'], 500);
        }
    }

    public function unblock($id)
    {
        $admin = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if ($account->status !== 'BLOCKED') {
            return response()->json(['error' => 'Ce compte n\'est pas bloqué'], 422);
        }

        DB::beginTransaction();
        try {
            $account->update([
                'status' => 'ACTIVE',
                'block_reason' => null,
            ]);

            DB::commit();
            return response()->json([
                'message' => 'Compte débloqué avec succès',
                'account' => $account->load(['users', 'guardian'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json(['error' => 'Erreur lors du déblocage du compte'], 500);
        }
    }

    public function close($id)
    {
        $admin = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if ($account->status === 'CLOSED') {
            return response()->json(['error' => 'Ce compte est déjà clôturé'], 422);
        }

        if ($account->balance != 0) {
            return response()->json(['error' => 'Le solde doit être à zéro pour clôturer le compte'], 422);
        }

        if ($account->type === 'MINEUR' && $account->guardian) {
            // For minor accounts, guardian approval is still required
            return response()->json(['error' => 'L\'accord du tuteur est requis pour clôturer un compte mineur'], 422);
        }

        DB::beginTransaction();
        try {
            $account->update(['status' => 'CLOSED']);

            DB::commit();
            return response()->json([
                'message' => 'Compte clôturé avec succès',
                'account' => $account->load(['users', 'guardian'])
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json(['error' => 'Erreur lors de la clôture du compte'], 500);
        }
    }

    public function statistics()
    {
        $stats = [
            'total_accounts' => Account::count(),
            'active_accounts' => Account::where('status', 'ACTIVE')->count(),
            'blocked_accounts' => Account::where('status', 'BLOCKED')->count(),
            'closed_accounts' => Account::where('status', 'CLOSED')->count(),
            'total_balance' => Account::where('status', 'ACTIVE')->sum('balance'),
            'current_accounts' => Account::where('type', 'COURANT')->where('status', 'ACTIVE')->count(),
            'savings_accounts' => Account::where('type', 'EPARGNE')->where('status', 'ACTIVE')->count(),
            'minor_accounts' => Account::where('type', 'MINEUR')->where('status', 'ACTIVE')->count(),
            'transactions_today' => Transaction::whereDate('created_at', today())->count(),
            'transfers_today' => Transaction::whereIn('type', ['TRANSFER_IN', 'TRANSFER_OUT'])
                ->whereDate('created_at', today())->count(),
        ];

        return response()->json($stats);
    }

    public function transactions(Request $request)
    {
        $query = Transaction::with(['account.users', 'transfer']);

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        if ($request->has('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->has('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->has('account_id')) {
            $query->where('account_id', $request->account_id);
        }

        $transactions = $query->latest()->paginate(50);

        return response()->json($transactions);
    }

    public function users(Request $request)
    {
        $query = \App\Models\User::with(['accounts']);

        if ($request->has('role')) {
            $query->where('role', $request->role);
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->latest()->paginate(20);

        return response()->json($users);
    }
}
