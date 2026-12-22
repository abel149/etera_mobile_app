<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use App\Models\Transaction;
use App\Models\PaidUser;
use App\Models\ProformaInvoice;
use App\Http\Controllers\Controller;

class TransactionController extends Controller
{
    /**
     * GET /admin/transactions?page=1
     *
     * Paginated, with batch-resolved is_paid status (no N+1).
     */
    public function index(Request $request)
    {
        $paginated = Transaction::with('user:id,name,role')
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 50));

        $items = collect($paginated->items());

        // Batch-fetch PaidUser is_paid for commission transactions
        $paidUserIds = $items
            ->where('reference_type', PaidUser::class)
            ->pluck('reference_id')
            ->unique()
            ->values();

        $paidUserStatuses = $paidUserIds->isNotEmpty()
            ? PaidUser::whereIn('id', $paidUserIds)->pluck('is_paid', 'id')
            : collect();

        // Batch-fetch invoice is_paid for proforma transactions
        $proformaIds = $items
            ->where('reference_type', \App\Models\Proforma::class)
            ->pluck('reference_id')
            ->unique()
            ->values();

        $invoiceStatuses = collect();
        if ($proformaIds->isNotEmpty()) {
            // Latest invoice per proforma
            $invoiceStatuses = ProformaInvoice::whereIn('proforma_id', $proformaIds)
                ->select('proforma_id', 'is_paid')
                ->orderByDesc('created_at')
                ->get()
                ->unique('proforma_id')
                ->pluck('is_paid', 'proforma_id');
        }

        $mapped = $items->map(function ($t) use ($paidUserStatuses, $invoiceStatuses) {
            $isPaid = null;

            if ($t->reference_type === PaidUser::class) {
                $isPaid = $paidUserStatuses->get($t->reference_id);
            } elseif ($t->reference_type === \App\Models\Proforma::class) {
                $isPaid = $invoiceStatuses->get($t->reference_id);
            }

            return [
                'date'          => $t->created_at,
                'type'          => strtolower($t->type),
                'user'          => $t->user->name ?? 'N/A',
                'user_role'     => $t->user->role ?? null,
                'amount'        => (float) $t->amount,
                'reference'     => $t->description,
                'balance_after' => (float) $t->balance_after,
                'is_paid'       => $isPaid,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'transactions'  => $mapped,
                'current_page'  => $paginated->currentPage(),
                'last_page'     => $paginated->lastPage(),
                'per_page'      => $paginated->perPage(),
                'total'         => $paginated->total(),
            ],
        ]);
    }
}
