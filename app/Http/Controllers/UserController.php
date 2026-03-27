<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    public function me()
    {
        $user = Auth::guard('api')->user();
        
        // Load user's accounts with relationships
        $user->load(['accounts' => function($query) {
            $query->with(['users', 'guardian'])->where('status', '!=', 'CLOSED');
        }, 'guardedAccounts', 'initiatedTransfers' => function($query) {
            $query->latest()->limit(5);
        }]);

        // Calculate user's age
        $user->age = $user->birth_date->age;

        return response()->json($user);
    }

    public function update(Request $request)
    {
        $user = Auth::guard('api')->user();

        $validator = Validator::make($request->all(), [
            'first_name' => 'sometimes|required|string|max:255',
            'last_name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|string|email|max:255|unique:users,email,' . $user->id,
            'birth_date' => 'sometimes|required|date|before:today',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $updateData = $request->only(['first_name', 'last_name', 'email', 'birth_date']);

        // If email is being updated, verify it's not already taken
        if (isset($updateData['email']) && $updateData['email'] !== $user->email) {
            $existingUser = User::where('email', $updateData['email'])->first();
            if ($existingUser) {
                return response()->json(['error' => 'Cet email est déjà utilisé'], 422);
            }
        }

        // If birth date is being updated, validate age constraints for accounts
        if (isset($updateData['birth_date'])) {
            $newAge = \Carbon\Carbon::parse($updateData['birth_date'])->age;
            $currentAge = $user->birth_date->age;

            // Check if user is turning from minor to adult or vice versa
            if (($currentAge < 18 && $newAge >= 18) || ($currentAge >= 18 && $newAge < 18)) {
                // This could affect account types and permissions
                // For now, we'll allow it but in production you might want additional checks
            }
        }

        $user->update($updateData);

        return response()->json([
            'message' => 'Profil mis à jour avec succès',
            'user' => $user
        ]);
    }

    public function updatePassword(Request $request)
    {
        $user = Auth::guard('api')->user();

        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Verify current password
        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json(['error' => 'Mot de passe actuel incorrect'], 422);
        }

        // Update password
        $user->update([
            'password' => Hash::make($request->new_password)
        ]);

        return response()->json(['message' => 'Mot de passe mis à jour avec succès']);
    }

    public function accounts()
    {
        $user = Auth::guard('api')->user();
        
        $accounts = $user->accounts()
            ->with(['users', 'guardian', 'transactions' => function($query) {
                $query->latest()->limit(5);
            }])
            ->where('status', '!=', 'CLOSED')
            ->get();

        return response()->json($accounts);
    }

    public function transactions(Request $request)
    {
        $user = Auth::guard('api')->user();
        
        $query = \App\Models\Transaction::whereIn('account_id', $user->accounts->pluck('id'));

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

        $transactions = $query->with('account')->latest()->paginate(20);

        return response()->json($transactions);
    }

    public function transfers(Request $request)
    {
        $user = Auth::guard('api')->user();
        
        $accountIds = $user->accounts->pluck('id');
        
        $query = \App\Models\Transfer::where(function($q) use ($accountIds) {
            $q->whereIn('from_account_id', $accountIds)
              ->orWhereIn('to_account_id', $accountIds);
        });

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->has('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $transfers = $query->with(['fromAccount', 'toAccount', 'initiatedBy'])
            ->latest()
            ->paginate(20);

        return response()->json($transfers);
    }

    public function statistics()
    {
        $user = Auth::guard('api')->user();
        
        $accountIds = $user->accounts->pluck('id');
        
        $stats = [
            'total_accounts' => $user->accounts()->where('status', '!=', 'CLOSED')->count(),
            'total_balance' => $user->accounts()->where('status', 'ACTIVE')->sum('balance'),
            'current_accounts' => $user->accounts()->where('type', 'COURANT')->where('status', 'ACTIVE')->count(),
            'savings_accounts' => $user->accounts()->where('type', 'EPARGNE')->where('status', 'ACTIVE')->count(),
            'minor_accounts' => $user->accounts()->where('type', 'MINEUR')->where('status', 'ACTIVE')->count(),
            'guarded_accounts' => $user->guardedAccounts()->where('status', 'ACTIVE')->count(),
            'transactions_this_month' => \App\Models\Transaction::whereIn('account_id', $accountIds)
                ->whereMonth('created_at', now()->month)
                ->count(),
            'transfers_sent_this_month' => \App\Models\Transfer::whereIn('from_account_id', $accountIds)
                ->whereMonth('created_at', now()->month)
                ->count(),
            'transfers_received_this_month' => \App\Models\Transfer::whereIn('to_account_id', $accountIds)
                ->whereMonth('created_at', now()->month)
                ->count(),
        ];

        return response()->json($stats);
    }
}
