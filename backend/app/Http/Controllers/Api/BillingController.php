<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingStatement;
use App\Models\PaidUser;
use App\Models\ProformaInvoice;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    public function __construct(private BillingService $billing) {}

    // =====================================================================
    // GET /billing
    // Returns the current plan, current open-period summary, last statements,
    // and recent invoices (used by per_invoice users and as quick overview)
    // =====================================================================
    public function overview()
    {
        $ownerId = $this->getOwnerId();
        $owner   = User::find($ownerId);
        $summary = $this->billing->currentPeriodSummary($owner);

        $statements = $owner->billingStatements()
            ->take(12)
            ->get()
            ->map(fn($s) => $this->formatStatement($s));

        // Collect all poster_ids in this account (owner + employees)
        $accountIds = User::where(function ($q) use ($ownerId) {
            $q->where('id', $ownerId)->orWhere('registered_by', $ownerId);
        })->pluck('id');

        $recentInvoices = ProformaInvoice::with('proforma.brand', 'proforma.poster')
            ->forAccount($accountIds)
            ->orderByDesc('created_at')
            ->take(10)
            ->get()
            ->map(fn($inv) => $this->formatInvoice($inv));

        // Earnings from Etera (commissions). PaidUser rows always land on the
        // owner account even when an employee did the work — attribution is
        // kept via application -> applicationBy.
        $earningsAgg = PaidUser::where('user_id', $ownerId)
            ->where(fn($q) => $q->whereNull('status')->orWhere('status', '!=', 'rejected'))
            ->selectRaw(
                'COUNT(*) as total_count, ' .
                'COALESCE(SUM(amount),0) as total_amount, ' .
                'COALESCE(SUM(CASE WHEN is_paid = 1 THEN amount ELSE 0 END),0) as paid_amount, ' .
                'COALESCE(SUM(CASE WHEN is_paid = 0 OR is_paid IS NULL THEN amount ELSE 0 END),0) as pending_amount'
            )
            ->first();

        $recentEarnings = PaidUser::with([
                'proforma.brand',
                'proforma.poster',
                'application.applicationBy',
            ])
            ->where('user_id', $ownerId)
            ->where(fn($q) => $q->whereNull('status')->orWhere('status', '!=', 'rejected'))
            ->orderByDesc('created_at')
            ->take(10)
            ->get()
            ->map(fn($p) => $this->formatEarning($p));

        return response()->json([
            'success'          => true,
            'billing_plan'     => $owner->billing_plan ?? 'per_invoice',
            'current_period'   => $summary,
            'statements'       => $statements,
            'recent_invoices'  => $recentInvoices,
            'earnings'         => [
                'pending_amount' => (float) $earningsAgg->pending_amount,
                'paid_amount'    => (float) $earningsAgg->paid_amount,
                'total_amount'   => (float) $earningsAgg->total_amount,
                'count'          => (int) $earningsAgg->total_count,
                'recent'         => $recentEarnings,
            ],
        ]);
    }

    // =====================================================================
    // GET /billing/invoices?page=1
    // Paginated list of all ProformaInvoices for this account
    // =====================================================================
    public function invoices(Request $request)
    {
        $ownerId    = $this->getOwnerId();
        $accountIds = User::where(function ($q) use ($ownerId) {
            $q->where('id', $ownerId)->orWhere('registered_by', $ownerId);
        })->pluck('id');

        $invoices = ProformaInvoice::with('proforma.brand', 'proforma.poster')
            ->forAccount($accountIds)
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json([
            'success'    => true,
            'data'       => $invoices->map(fn($inv) => $this->formatInvoice($inv)),
            'pagination' => [
                'current_page' => $invoices->currentPage(),
                'last_page'    => $invoices->lastPage(),
                'per_page'     => $invoices->perPage(),
                'total'        => $invoices->total(),
            ],
        ]);
    }

    // =====================================================================
    // PUT /billing/plan
    // Body: { "plan": "monthly" | "weekly" | "per_invoice" }
    // =====================================================================
    public function updatePlan(Request $request)
    {
        $validated = $request->validate([
            'plan' => ['required', 'in:per_invoice,monthly,weekly'],
        ]);

        $owner = User::find($this->getOwnerId());
        $owner->update(['billing_plan' => $validated['plan']]);

        return response()->json([
            'success' => true,
            'message' => 'Billing plan updated to ' . $validated['plan'],
            'billing_plan' => $validated['plan'],
        ]);
    }

    // =====================================================================
    // GET /billing/statements
    // Paginated list of billing statements for this owner
    // =====================================================================
    public function statements(Request $request)
    {
        $ownerId = $this->getOwnerId();

        $statements = BillingStatement::where('owner_id', $ownerId)
            ->orderBy('period_start', 'desc')
            ->paginate(12);

        return response()->json([
            'success' => true,
            'data'    => $statements->map(fn($s) => $this->formatStatement($s)),
            'pagination' => [
                'current_page' => $statements->currentPage(),
                'last_page'    => $statements->lastPage(),
                'per_page'     => $statements->perPage(),
                'total'        => $statements->total(),
            ],
        ]);
    }

    // =====================================================================
    // GET /billing/statements/{sku}
    // Full statement detail with per-proforma breakdown
    // =====================================================================
    public function statementDetail(string $sku)
    {
        $ownerId   = $this->getOwnerId();
        $statement = BillingStatement::where('sku', $sku)
            ->where('owner_id', $ownerId)
            ->first();

        if (!$statement) {
            return response()->json(['success' => false, 'message' => 'Statement not found'], 404);
        }

        $invoices = $statement->proformaInvoices()
            ->with(['proforma.brand', 'proforma.poster'])
            ->get()
            ->map(fn($inv) => $this->formatInvoice($inv));

        return response()->json([
            'success'   => true,
            'statement' => $this->formatStatement($statement),
            'invoices'  => $invoices,
        ]);
    }

    // =====================================================================
    // ADMIN: GET /admin-mobile/billing/statements?status=pending
    // =====================================================================
    public function adminStatements(Request $request)
    {
        $statements = BillingStatement::with('owner:id,name,phone_number')
            ->when($request->status, fn($q, $s) => $q->where('status', $s))
            ->orderByDesc('period_end')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data'    => $statements->map(fn($s) => $this->formatStatement($s) + [
                'owner_id'    => $s->owner_id,
                'owner_name'  => $s->owner->name ?? null,
                'owner_phone' => $s->owner->phone_number ?? null,
            ]),
            'pagination' => [
                'current_page' => $statements->currentPage(),
                'last_page'    => $statements->lastPage(),
                'total'        => $statements->total(),
            ],
        ]);
    }

    // =====================================================================
    // ADMIN: GET /admin-mobile/billing/statements/{sku}
    // Statement detail + per-proforma breakdown with who posted each file
    // =====================================================================
    public function adminStatementDetail(string $sku)
    {
        $statement = BillingStatement::with('owner:id,name,phone_number')
            ->where('sku', $sku)
            ->first();

        if (!$statement) {
            return response()->json(['success' => false, 'message' => 'Statement not found'], 404);
        }

        $invoices = $statement->proformaInvoices()
            ->with(['proforma.brand', 'proforma.poster'])
            ->get()
            ->map(fn($inv) => $this->formatInvoice($inv));

        return response()->json([
            'success'    => true,
            'statement'  => $this->formatStatement($statement) + [
                'owner_id'    => $statement->owner_id,
                'owner_name'  => $statement->owner->name ?? null,
                'owner_phone' => $statement->owner->phone_number ?? null,
            ],
            'invoices'   => $invoices,
        ]);
    }

    // =====================================================================
    // ADMIN: POST /admin-mobile/billing/statements/{sku}/pay
    // Body (optional): { "payment_method": "...", "payment_reference": "..." }
    // =====================================================================
    public function adminPayStatement(Request $request, string $sku)
    {
        $data = $request->validate([
            'payment_method'    => ['nullable', 'string', 'max:50'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $statement = BillingStatement::where('sku', $sku)->first();
        if (!$statement) {
            return response()->json(['success' => false, 'message' => 'Statement not found'], 404);
        }
        if ($statement->isPaid()) {
            return response()->json(['success' => true, 'message' => 'Statement already paid']);
        }

        $statement->markAsPaid($data['payment_method'] ?? 'manual', $data['payment_reference'] ?? null);

        return response()->json([
            'success'   => true,
            'message'   => 'Statement marked as paid',
            'statement' => $this->formatStatement($statement->fresh()),
        ]);
    }

    // =====================================================================
    // Private helpers
    // =====================================================================

    private function getOwnerId(): int
    {
        $user = auth()->user();
        return $user->registered_by ?? $user->id;
    }

    private function formatStatement(BillingStatement $s): array
    {
        return [
            'sku'            => $s->sku,
            'period_type'    => $s->period_type,
            'period_start'   => $s->period_start->toDateString(),
            'period_end'     => $s->period_end->toDateString(),
            'proforma_count' => $s->proforma_count,
            'subtotal'       => (float) $s->subtotal,
            'vat_amount'     => (float) $s->vat_amount,
            'total_amount'   => (float) $s->total_amount,
            'status'         => $s->status,
            'paid_at'        => $s->paid_at?->toDateTimeString(),
            'payment_method' => $s->payment_method,
            // Chapa field — populated later when payment integration is added
            'checkout_url'   => $s->chapa_checkout_url,
        ];
    }

    private function formatInvoice(ProformaInvoice $inv): array
    {
        $total    = (float) $inv->total_amount;
        $subtotal = round($total / 1.15, 2);
        $vat      = round($total - $subtotal, 2);

        return [
            'sku'          => $inv->sku,
            'proforma_id'  => $inv->proforma_id,
            'file_number'  => $inv->proforma->file_number ?? null,
            'brand'        => $inv->proforma->brand->name ?? null,
            'car_model'    => $inv->proforma->model ?? null,
            'type'         => $inv->type,
            'requested_by'      => $inv->proforma->poster->name ?? null,
            'requested_by_role' => $inv->proforma->poster->role ?? null,
            'subtotal'          => $subtotal,
            'vat_amount'   => $vat,
            'total_amount' => $total,
            'is_paid'      => (bool) $inv->is_paid,
            'created_at'   => $inv->created_at->toDateTimeString(),
            // Chapa-ready: checkout_url populated when payment integration is added
            'checkout_url' => null,
        ];
    }

    private function formatEarning(PaidUser $p): array
    {
        $earner = $p->application?->applicationBy ?? $p->proforma?->poster;

        return [
            'proforma_id'    => $p->proforma_id,
            'file_number'    => $p->proforma->file_number ?? null,
            'brand'          => $p->proforma->brand->name ?? null,
            'car_model'      => $p->proforma->model ?? null,
            'amount'         => (float) $p->amount,
            'is_paid'        => (bool) $p->is_paid,
            'paid_at'        => $p->paid_at?->toDateTimeString(),
            'earned_by'      => $earner->name ?? null,
            'earned_by_role' => $earner->role ?? null,
            'created_at'     => $p->created_at->toDateTimeString(),
        ];
    }
}
