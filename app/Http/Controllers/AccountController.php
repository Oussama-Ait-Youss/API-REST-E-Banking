<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AccountController extends Controller
{
    public function index()
    {
        $user = Auth::guard('api')->user();
        $accounts = $user->accounts()->with(['users', 'guardian'])->get();
        
        return response()->json($accounts);
    }

    public function store(Request $request)
    {
        $request->validate([
            'type' => 'required|in:COURANT,EPARGNE,MINEUR',
            'overdraft_limit' => 'nullable|numeric|min:0',
            'interest_rate' => 'nullable|numeric|min:0|max:100',
            'guardian_id' => 'required_if:type,MINEUR|exists:users,id',
        ]);

        $user = Auth::guard('api')->user();

        if ($request->type === 'MINEUR') {
            $guardian = User::find($request->guardian_id);
            $guardianAge = $guardian->birth_date->age;
            if ($guardianAge < 18) {
                return response()->json(['error' => 'Le tuteur doit être majeur'], 422);
            }
        }

        DB::beginTransaction();
        try {
            $account = Account::create([
                'account_number' => 'MA' . str_pad(Account::count() + 1, 8, '0', STR_PAD_LEFT),
                'type' => $request->type,
                'status' => 'ACTIVE',
                'balance' => 0,
                'overdraft_limit' => $request->overdraft_limit ?? ($request->type === 'COURANT' ? 5000 : 0),
                'interest_rate' => $request->interest_rate ?? ($request->type === 'EPARGNE' ? 3.5 : 2.0),
                'guardian_id' => $request->type === 'MINEUR' ? $request->guardian_id : null,
            ]);

            $account->users()->attach($user->id);

            DB::commit();
            return response()->json($account->load(['users', 'guardian']), 201);
        } catch (\Exception $e) {
                DB::rollback();
                return response()->json([
                    'error' => 'Erreur lors de la création du compte',
                    'real_message' => $e->getMessage(), 
                    'line' => $e->getLine(),
                    'file' => $e->getFile()
                ], 500);
        }
    }

    public function show($id)
    {
        $user = Auth::guard('api')->user();
        $account = Account::with(['users', 'guardian', 'transactions' => function($query) {
            $query->latest()->limit(10);
        }])->findOrFail($id);

        if (!$account->users->contains($user->id) && $user->role !== 'admin') {
            return response()->json(['error' => 'Accès non autorisé'], 403);
        }

        return response()->json($account);
    }

    public function addCoOwner(Request $request, $id)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $user = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if (!$account->users->contains($user->id)) {
            return response()->json(['error' => 'Vous n\'êtes pas titulaire de ce compte'], 403);
        }

        if ($account->status !== 'ACTIVE') {
            return response()->json(['error' => 'Le compte doit être actif'], 422);
        }

        $newOwner = User::findOrFail($request->user_id);
        if ($newOwner->birth_date->age < 18) {
            return response()->json(['error' => 'Le co-titulaire doit être majeur'], 422);
        }

        if ($account->users->contains($request->user_id)) {
            return response()->json(['error' => 'Cet utilisateur est déjà titulaire'], 422);
        }

        $account->users()->attach($request->user_id);

        return response()->json($account->load('users'));
    }

    public function removeCoOwner($id, $userId)
    {
        $user = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if (!$account->users->contains($user->id)) {
            return response()->json(['error' => 'Vous n\'êtes pas titulaire de ce compte'], 403);
        }

        if ($account->status !== 'ACTIVE') {
            return response()->json(['error' => 'Le compte doit être actif'], 422);
        }

        if ($account->users()->count() <= 1) {
            return response()->json(['error' => 'Un compte doit avoir au moins un titulaire'], 422);
        }

        $account->users()->detach($userId);

        return response()->json($account->load('users'));
    }

    public function assignGuardian(Request $request, $id)
    {
        $request->validate([
            'guardian_id' => 'required|exists:users,id',
        ]);

        $user = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if (!$account->users->contains($user->id)) {
            return response()->json(['error' => 'Vous n\'êtes pas titulaire de ce compte'], 403);
        }

        if ($account->type !== 'MINEUR') {
            return response()->json(['error' => 'Seul un compte mineur peut avoir un tuteur'], 422);
        }

        $guardian = User::findOrFail($request->guardian_id);
        if ($guardian->birth_date->age < 18) {
            return response()->json(['error' => 'Le tuteur doit être majeur'], 422);
        }

        $account->update(['guardian_id' => $request->guardian_id]);

        return response()->json($account->load('guardian'));
    }

    public function convert(Request $request, $id)
    {
        $user = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if ($account->type !== 'MINEUR') {
            return response()->json(['error' => 'Seul un compte mineur peut être converti'], 422);
        }

        $accountHolder = $account->users->first();
        if ($accountHolder->birth_date->age < 18) {
            return response()->json(['error' => 'Le titulaire doit être majeur pour convertir le compte'], 422);
        }

        if ($account->guardian && !$request->guardian_approval) {
            return response()->json(['error' => 'L\'approbation du tuteur est requise'], 422);
        }

        $account->update([
            'type' => 'COURANT',
            'guardian_id' => null,
        ]);

        return response()->json($account);
    }

    public function requestClosure($id)
    {
        $user = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if (!$account->users->contains($user->id)) {
            return response()->json(['error' => 'Vous n\'êtes pas titulaire de ce compte'], 403);
        }

        if ($account->balance != 0) {
            return response()->json(['error' => 'Le solde doit être à zéro pour clôturer le compte'], 422);
        }

        $account->users()->updateExistingPivot($user->id, ['accepted_closure' => true]);

        $allOwnersAccepted = $account->users()->wherePivot('accepted_closure', true)->count() === $account->users()->count();

        if ($allOwnersAccepted) {
            $account->update(['status' => 'CLOSED']);
            return response()->json(['message' => 'Compte clôturé avec succès']);
        }

        return response()->json(['message' => 'Demande de clôture enregistrée, en attente de l\'accord des autres co-titulaires']);
    }

    public function transactions($id)
    {
        $user = Auth::guard('api')->user();
        $account = Account::findOrFail($id);

        if (!$account->users->contains($user->id) && $user->role !== 'admin') {
            return response()->json(['error' => 'Accès non autorisé'], 403);
        }

        $request = request();
        $query = $account->transactions();

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        if ($request->has('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->has('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $transactions = $query->latest()->paginate(20);

        return response()->json($transactions);
    }

    public function transactionDetail($id)
    {
        $user = Auth::guard('api')->user();
        $transaction = Transaction::with('account')->findOrFail($id);

        if (!$transaction->account->users->contains($user->id) && $user->role !== 'admin') {
            return response()->json(['error' => 'Accès non autorisé'], 403);
        }

        return response()->json($transaction);
    }
}
