<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Models\User;
use App\Modules\Finance\Models\Hold;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PlatformRevenue;
use App\Modules\Finance\Models\Transaction;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Services\WalletService;
use Illuminate\Http\Request;

/** Supervision des fonds par l'administrateur : comptes, mouvements, séquestres et recharges manuelles. */
class AdminFinanceController extends Controller
{
    private const PER_PAGE = 20;

    /** GET /v1/admin/finance/summary — Totaux de la plateforme (XAF). */
    public function summary()
    {
        $moved = fn (string $type, string $source) => (float) Transaction::where('type', $type)
            ->whereRaw("meta->>'source' " . $source)->sum(Transaction::raw('ABS(amount)'));
        $withdrawals = Payment::whereNotNull('payee_id')->whereNull('payer_id')->where('status', 'pending');

        return response()->json(['data' => [
            'currency' => 'XAF',
            'balances' => (float) Wallet::xaf()->sum('balance'),
            'held' => (float) Hold::where('status', 'held')->sum('amount'),
            // Entrées et sorties réelles : les virements entre comptes de l'application n'en font pas partie.
            'recharges' => $moved('credit', "IN ('gateway_callback', 'confirmation', 'recharge')"),
            'admin_credits' => $moved('credit', "= '" . WalletService::ADMIN_CREDIT . "'"),
            'withdrawals' => $moved('debit', "= 'withdrawal_approved'"),
            'commissions' => (float) PlatformRevenue::sum('amount'),
            'pending_withdrawals' => ['count' => $withdrawals->count(), 'amount' => (float) $withdrawals->sum('amount')],
        ]]);
    }

    /** GET /v1/admin/finance/accounts — Tous les comptes hors administrateurs, avec solde et cumuls. */
    public function accounts(Request $request)
    {
        $request->validate(['search' => 'nullable|string|max:100', 'role' => 'nullable|in:client,technicien,agence']);

        $wallet = fn () => Wallet::xaf()->whereColumn('wallets.user_id', 'users.id');
        $moved = fn (string $type) => Transaction::join('wallets', 'wallets.id', '=', 'transactions.wallet_id')
            ->where('wallets.currency', 'XAF')->whereColumn('wallets.user_id', 'users.id')
            ->where('transactions.type', $type)->selectRaw('COALESCE(SUM(ABS(transactions.amount)), 0)');

        $page = User::query()->select('users.*')
            ->with('roles')
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'admin'))
            ->when($request->role, fn ($q, $role) => $q->role($role))
            ->when($request->search, fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('name', 'ilike', "%{$s}%")->orWhere('email', 'ilike', "%{$s}%")->orWhere('phone', 'ilike', "%{$s}%")))
            ->selectSub($wallet()->select('balance')->limit(1), 'wallet_balance')
            ->selectSub(Hold::join('wallets', 'wallets.id', '=', 'holds.wallet_id')
                ->whereColumn('wallets.user_id', 'users.id')->where('wallets.currency', 'XAF')
                ->where('holds.status', 'held')->selectRaw('COALESCE(SUM(holds.amount), 0)'), 'wallet_held')
            ->selectSub($moved('credit'), 'total_in')
            ->selectSub($moved('debit'), 'total_out')
            ->orderByRaw('wallet_balance DESC NULLS LAST')->orderBy('name')->orderBy('users.id')
            ->paginate(self::PER_PAGE);

        return $this->page($page, fn (User $u) => [
            ...$this->person($u),
            'phone' => $u->phone,
            'role' => $u->roles->first()?->name,
            'is_active' => (bool) $u->is_active,
            'balance' => (float) $u->wallet_balance,
            'held' => (float) $u->wallet_held,
            'available' => (float) $u->wallet_balance - (float) $u->wallet_held,
            'total_in' => (float) $u->total_in,
            'total_out' => (float) $u->total_out,
        ]);
    }

    /** GET /v1/admin/finance/movements — Journal des mouvements, tous comptes confondus. */
    public function movements(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|uuid',
            'type' => 'nullable|in:credit,debit',
            'source' => 'nullable|string|max:50',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        $page = Transaction::with(['wallet.user', 'payment.payer', 'payment.payee'])
            ->when($request->user_id, fn ($q, $id) => $q->whereHas('wallet', fn ($w) => $w->where('user_id', $id)))
            ->when($request->type, fn ($q, $type) => $q->where('type', $type))
            ->when($request->source, fn ($q, $source) => $q->whereRaw("meta->>'source' = ?", [$source]))
            ->when($request->from, fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($request->to, fn ($q, $to) => $q->whereDate('created_at', '<=', $to))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        $admins = User::whereIn('id', $page->getCollection()->map(fn ($t) => $t->meta['credited_by'] ?? $t->meta['approved_by'] ?? null)->filter()->unique())
            ->pluck('name', 'id');

        return $this->page($page, function (Transaction $t) use ($admins) {
            $owner = $t->wallet?->user;
            $payment = $t->payment;
            $other = $payment?->payer_id === $owner?->id ? $payment?->payee : $payment?->payer;
            $source = $t->meta['source'] ?? ($payment ? 'mission' : null);
            // Le client paie le montant brut : la commission est retenue sur la part du bénéficiaire.
            $feesHere = $t->type === 'credit' || $source === 'withdrawal_approved';

            return [
                'id' => $t->id,
                'account' => $owner ? $this->person($owner) : null,
                'counterpart' => $other ? $this->person($other) : null,
                'type' => $t->type,
                'source' => $source,
                'method' => $payment?->method,
                'amount' => abs((float) $t->amount),
                'fees' => $feesHere ? (float) ($payment?->metadata['fees'] ?? 0) : 0.0,
                'balance_after' => (float) $t->balance_after,
                'currency' => $t->wallet?->currency,
                'reason' => $t->meta['reason'] ?? null,
                'admin' => $admins[$t->meta['credited_by'] ?? $t->meta['approved_by'] ?? ''] ?? null,
                'created_at' => $t->created_at,
            ];
        });
    }

    /** GET /v1/admin/finance/holds — Fonds actuellement bloqués. */
    public function holds()
    {
        $page = Hold::with('wallet.user')->where('status', 'held')
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(self::PER_PAGE);

        return $this->page($page, fn (Hold $h) => [
            'id' => $h->id,
            'account' => $h->wallet?->user ? $this->person($h->wallet->user) : null,
            'kind' => strtok((string) $h->reason, ':'),
            'amount' => (float) $h->amount,
            'created_at' => $h->created_at,
        ]);
    }

    /** POST /v1/admin/finance/accounts/{id}/credit — Recharge manuelle d'un compte. */
    public function credit(Request $request, string $id, WalletService $wallets)
    {
        $data = $request->validate([
            'amount' => 'required|integer|min:100|max:' . config('reliance.admin_credit_max'),
            'reason' => 'required|string|min:3|max:255',
            // Une même saisie envoyée deux fois ne crédite qu'une fois.
            'operation_id' => 'required|uuid',
        ]);
        $user = User::findOrFail($id);
        if ($user->hasRole('admin')) {
            return response()->json(['message' => 'Un administrateur ne possède pas de portefeuille.'], 422);
        }
        if (!$user->is_active) {
            return response()->json(['message' => 'Ce compte est désactivé.'], 422);
        }

        $transaction = $wallets->creditByAdmin($user, $request->user(), (int) $data['amount'], trim($data['reason']), $data['operation_id']);

        return response()->json([
            'message' => 'Compte rechargé',
            'data' => ['transaction_id' => $transaction->id, 'amount' => (float) $transaction->amount, 'balance' => (float) $transaction->balance_after],
        ], $transaction->wasRecentlyCreated ? 201 : 200);
    }

    private function person(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }

    private function page($paginator, callable $map)
    {
        return response()->json([
            'data' => $paginator->getCollection()->map($map)->values(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ]);
    }
}
