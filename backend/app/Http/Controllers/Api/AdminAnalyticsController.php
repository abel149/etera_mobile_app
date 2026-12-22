<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\PaidUser;
use App\Models\ProformaInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;

class AdminAnalyticsController extends Controller
{
    /**
     * GET /admin/analytics
     *
     * Returns aggregated analytics per user. Uses SQL aggregates instead
     * of loading every PaidUser/Invoice row (was N+1 × users before).
     */
    public function index()
    {
        $users = User::whereIn('role', ['garage', 'shop', 'insurance', 'operator'])
            ->select('id', 'name', 'email', 'phone_number', 'role', 'store_id', 'approved')
            ->get();

        $userIds = $users->pluck('id');

        // --- PaidUser aggregates in one query ---
        $paidAgg = PaidUser::whereIn('user_id', $userIds)
            ->select(
                'user_id',
                DB::raw('SUM(amount) as total_earned'),
                DB::raw('SUM(CASE WHEN is_paid = 1 THEN amount ELSE 0 END) as total_paid'),
                DB::raw('COUNT(CASE WHEN application_id IS NOT NULL THEN 1 END) as filled_applications'),
                DB::raw('COUNT(CASE WHEN proforma_id IS NOT NULL THEN 1 END) as filled_proformas')
            )
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        // --- Insurance invoice aggregates in one query ---
        $insuranceIds = $users->where('role', 'insurance')->pluck('id');
        $invoiceAgg = collect();
        if ($insuranceIds->isNotEmpty()) {
            $invoiceAgg = ProformaInvoice::join('proformas', 'proforma_invoices.proforma_id', '=', 'proformas.id')
                ->whereIn('proformas.poster_id', $insuranceIds)
                ->where('proformas.insured', true)
                ->select(
                    'proformas.poster_id as user_id',
                    DB::raw('COUNT(*) as invoice_count'),
                    DB::raw('SUM(proforma_invoices.total_amount) as invoice_total'),
                    DB::raw('SUM(CASE WHEN proforma_invoices.is_paid = 1 THEN proforma_invoices.total_amount ELSE 0 END) as invoice_paid')
                )
                ->groupBy('proformas.poster_id')
                ->get()
                ->keyBy('user_id');
        }

        // --- Build response per user (no extra queries) ---
        $processUser = function ($user) use ($paidAgg, $invoiceAgg) {
            $pa = $paidAgg->get($user->id);
            $ia = $invoiceAgg->get($user->id);

            $totalEarned = (float) ($pa->total_earned ?? 0);
            $totalPaid   = (float) ($pa->total_paid ?? 0);

            return [
                'user' => $user,
                'role' => $user->role,
                'filled_applications' => (int) ($pa->filled_applications ?? 0),
                'filled_proformas'    => (int) ($pa->filled_proformas ?? 0),
                'total_earned'        => $totalEarned,
                'total_paid'          => $totalPaid,
                'remaining'           => $totalEarned - $totalPaid,
                'insurance_proforma_count'  => (int) ($ia->invoice_count ?? 0),
                'insurance_proforma_total'  => (float) ($ia->invoice_total ?? 0),
                'insurance_proforma_paid'   => (float) ($ia->invoice_paid ?? 0),
                'insurance_proforma_unpaid' => (float) ($ia->invoice_total ?? 0) - (float) ($ia->invoice_paid ?? 0),
            ];
        };

        $garageShopUsers = $users->whereIn('role', ['garage', 'shop'])->map($processUser)->values();
        $insuranceUsers  = $users->where('role', 'insurance')->map($processUser)->values();
        $operatorUsers   = $users->where('role', 'operator')->map($processUser)->values();

        return response()->json([
            'success' => true,
            'data' => [
                'garageShopUsers' => $garageShopUsers,
                'insuranceUsers'  => $insuranceUsers,
                'operatorUsers'   => $operatorUsers,
            ],
        ]);
    }

    /**
     * POST /admin/analytics/mark-paid/{userId}
     * Bulk-update all unpaid PaidUser rows for a user.
     */
    public function markPaid($userId)
    {
        $count = PaidUser::where('user_id', $userId)
            ->where('is_paid', false)
            ->update(['is_paid' => true, 'paid_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => $count > 0 ? 'Successfully marked as paid' : 'No remaining balance',
        ]);
    }

    /**
     * POST /admin/analytics/receieve/{userId}
     * Bulk-update all unpaid invoices posted by this user (and their employees).
     */
    public function receivePayment($userId)
    {
        // Include employee proformas too
        $accountIds = User::where('id', $userId)
            ->orWhere('registered_by', $userId)
            ->pluck('id');

        $count = ProformaInvoice::whereHas('proforma', fn($q) => $q->whereIn('poster_id', $accountIds))
            ->where('is_paid', false)
            ->update(['is_paid' => true]);

        return response()->json([
            'success' => true,
            'message' => $count > 0 ? 'Payments received' : 'No remaining balance',
        ]);
    }
}
