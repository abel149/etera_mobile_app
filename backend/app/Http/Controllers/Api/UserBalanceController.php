<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaidUser;
use App\Models\Proforma;
use App\Models\ProformaInvoice;
use App\Models\WithdrawalRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UserBalanceController extends Controller
{
    /**
     * GET /api/v1/garage/balance
     * GET /api/v1/shop/balance
     *
     * Returns balance summary + transaction history + pending withdrawals.
     * Format mirrors InsuranceController::balance() for consistency.
     */
    public function index(Request $request)
    {
        $user    = Auth::user();
        $ownerId = $user->registered_by ?? $user->id;
        $owner   = \App\Models\User::find($ownerId);

        // ── SQL aggregates for commissions (no full-table load) ──────
        $commissionSummary = PaidUser::where('user_id', $ownerId)
            ->selectRaw('SUM(amount) as total_earned')
            ->selectRaw('SUM(CASE WHEN is_paid = 1 THEN amount ELSE 0 END) as total_paid')
            ->selectRaw('SUM(CASE WHEN is_paid = 0 THEN amount ELSE 0 END) as total_pending')
            ->first();

        // ── SQL aggregates for invoices (garage only) ────────────────
        $invoiceSummary = (object) ['total' => 0, 'paid' => 0, 'pending' => 0];
        if (in_array($user->role, ['garage', 'business_owner'])) {
            $invoiceSummary = ProformaInvoice::whereHas('proforma', fn($q) => $q->where('poster_id', $ownerId))
                ->selectRaw('SUM(total_amount) as total')
                ->selectRaw('SUM(CASE WHEN is_paid = 1 THEN total_amount ELSE 0 END) as paid')
                ->selectRaw('SUM(CASE WHEN is_paid = 0 THEN total_amount ELSE 0 END) as pending')
                ->first() ?? $invoiceSummary;
        }

        // ── Paginated recent transactions (commissions + invoices combined) ──
        $commissions = PaidUser::where('user_id', $ownerId)
            ->orderByDesc('created_at')
            ->take(50)
            ->get()
            ->map(fn ($p) => [
                'date'      => $p->created_at->toIso8601String(),
                'type'      => 'commission',
                'reference' => 'Commission from Etera',
                'amount'    => abs((float) $p->amount),
                'is_paid'   => (bool) $p->is_paid,
                'flow'      => 'in',
            ]);

        $invoices = collect();
        if (in_array($user->role, ['garage', 'business_owner'])) {
            $proformaIds = Proforma::where('poster_id', $ownerId)->pluck('id');
            $invoices = ProformaInvoice::whereIn('proforma_id', $proformaIds)
                ->orderByDesc('created_at')
                ->take(50)
                ->get()
                ->map(fn ($inv) => [
                    'date'      => $inv->created_at->toIso8601String(),
                    'type'      => 'invoice',
                    'reference' => 'Invoice to Etera',
                    'amount'    => abs((float) $inv->total_amount),
                    'is_paid'   => (bool) $inv->is_paid,
                    'flow'      => 'out',
                ]);
        }

        $transactions = $commissions->merge($invoices)->sortByDesc('date')->values()->take(50);

        // ── Pending withdrawal requests (limited) ─────────────────────
        $withdrawals = WithdrawalRequest::where('from', $ownerId)
            ->orderByDesc('created_at')
            ->take(20)
            ->get()
            ->map(fn ($w) => [
                'id'             => $w->id,
                'amount'         => (float) $w->amount,
                'bank_name'      => $w->bank_name,
                'account_number' => $w->account_number,
                'status'         => $w->status,
                'created_at'     => $w->created_at->toIso8601String(),
            ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'balance'             => (float) ($owner->balance ?? 0),
                'summary'             => [
                    'pending_from_etera'      => (float) ($commissionSummary->total_pending ?? 0),
                    'paid_from_etera'         => (float) ($commissionSummary->total_paid ?? 0),
                    'total_earned_from_etera' => (float) ($commissionSummary->total_earned ?? 0),
                    'pending_to_etera'        => (float) ($invoiceSummary->pending ?? 0),
                    'paid_to_etera'           => (float) ($invoiceSummary->paid ?? 0),
                    'total_paid_to_etera'     => (float) ($invoiceSummary->total ?? 0),
                ],
                'transactions'        => $transactions,
                'withdrawal_requests' => $withdrawals,
            ],
        ]);
    }
}
