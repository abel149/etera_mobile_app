<?php

namespace App\Services;

use App\Models\{
    Proforma,
    Cost,
    Commission,
    ProformaApplication,
    ProformaInvoice,
    ProformaSelection,
    PaidUser,
    User
};
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProformaVerificationService
{
    private const VAT_RATE = 0.15;

    public function verify(Proforma $proforma)
    {
        Log::info('Verification started', ['proforma_id' => $proforma->id]);

        // --- Fetch lookup data before the transaction (read-only) ---
        $latestCost = Cost::latest()->first();
        if (!$latestCost) {
            Log::error('No cost data available');
            throw new \Exception('No cost data available');
        }

        $commissions = Commission::first();

        // --- All writes happen inside a single transaction ---
        DB::transaction(function () use ($proforma, $latestCost, $commissions) {

        // Lock the proforma row to prevent concurrent verify attempts
        $proforma = Proforma::where('id', $proforma->id)->lockForUpdate()->first();
        if (!$proforma || $proforma->status === 'completed') {
            Log::info('Verification skipped — already completed or missing', ['proforma_id' => $proforma?->id]);
            return;
        }

        $vatRate = self::VAT_RATE;
        $rows = [];

        // Invoices are born paid only for per_invoice accounts
        $billingOwner = $proforma->poster && $proforma->poster->registered_by
            ? (User::find($proforma->poster->registered_by) ?? $proforma->poster)
            : $proforma->poster;
        $bornPaid = ($billingOwner->billing_plan ?? 'per_invoice') === 'per_invoice';

        // Determine proforma type
        $requiredShops   = (int) ($proforma->required_number_of_shops ?? 0);
        $requiredGarages = (int) ($proforma->required_number_of_garages ?? 0);

        // Explicit insurance subtypes always use insurance billing
        if ($proforma->proforma_type && str_starts_with($proforma->proforma_type, 'insurance_')) {
            $type = 'insurance';
        } elseif ($requiredShops > 0 && $requiredGarages == 0) {
            $type = 'regular';
        } elseif ($requiredShops == 3 && $requiredGarages == 3) {
            $type = 'insurance';
        } elseif (($requiredShops + $requiredGarages) == 0) {
            $type = 'etera_chereta';
        } else {
            $type = 'unknown';
        }

        Log::info('Proforma type determined', ['type' => $type]);

        $shopPay = $commissions?->shopPay ?? 0;
        $garagePay = $commissions?->garagePay ?? 0;
        $operatorPay = $commissions?->operatorPay ?? 0;
        $othersPay = $commissions?->othersPay ?? 0;

        Log::info('Commission rates loaded', [
            'shopPay' => $shopPay,
            'garagePay' => $garagePay,
            'operatorPay' => $operatorPay,
            'othersPay' => $othersPay
        ]);

        // Fetch applications (eager-load user to avoid N+1)
        $applications = ProformaApplication::where('proforma_id', $proforma->id)
            ->with('applicationBy')
            ->get();
        $count = $applications->count();
        Log::info('Proforma applications fetched', ['count' => $count]);

        // -------------------
        // REGULAR PROFORMA
        // -------------------
        if ($type === 'regular') {
            $field = "{$count}_proforma_cost";
            $total = (float) ($latestCost->$field ?? 0);
            $base = $total / (1 + $vatRate);
            $vat = $total - $base;

            $rows[] = [
                'proforma_id'     => $proforma->id,
                'type'            => 'regular',
                'requested_count' => $count,
                'unit_price'      => $base,
                'vat_rate'        => 15,
                'vat_amount'      => $vat,
                'total_amount'    => $total,
                'is_paid'         => $bornPaid,
                'created_by'      => Auth::id(),
                'created_at'      => now(),
                'updated_at'      => now(),
            ];

            Log::info('Regular proforma invoice row created', ['total' => $total]);
        }

        // -------------------
        // INSURANCE PROFORMA
        // -------------------
        elseif ($type === 'insurance') {
            $total = (float) ($proforma->insured ? 0 : ($latestCost->insurance_proforma ?? 0));
            $base = $total / (1 + $vatRate);
            $vat = $total - $base;

            $rows[] = [
                'proforma_id'     => $proforma->id,
                'type'            => 'insurance',
                'requested_count' => ($requiredShops + $requiredGarages) ?: 6,
                'unit_price'      => $base,
                'vat_rate'        => 15,
                'vat_amount'      => $vat,
                'total_amount'    => $total,
                'is_paid'         => !$proforma->insured,
                'created_by'      => Auth::id(),
                'created_at'      => now(),
                'updated_at'      => now(),
            ];

            Log::info('Insurance proforma invoice row created', ['total' => $total]);

            // Commission for shops/garages (POSITIVE - they earned money)
            $totalPartsCount = $proforma->parts()->count(); // hoist outside loop
            foreach ($applications as $app) {
                $user = $app->applicationBy;
                if (!$user) continue;

                $role = $app->from ?? ($user->role ?? 'unknown');
                $amount = 0;

                if ($role === 'garage') {
                    $amount = $garagePay;
                } elseif ($role === 'shop') {
                    // Pro-rata: scale by parts filled / total parts (collaborative filling)
                    $totalParts  = (int) ($app->total_parts_count ?? 0);
                    $filledParts = (int) ($app->filled_parts_count ?? 0);

                    // Fall back to actual data if the tracked counters are missing (0)
                    if ($totalParts <= 0) {
                        $totalParts = $totalPartsCount;
                    }

                    if ($filledParts <= 0 && $totalParts > 0) {
                        $filledParts = $app->prices()
                            ->where(function ($q) {
                                $q->where('unit_price', '>', 0)
                                  ->orWhere('price_is_encrypted', true);
                            })
                            ->count();
                    }

                    if ($totalParts > 0 && $filledParts > 0) {
                        $amount = round($shopPay * ($filledParts / $totalParts), 2);
                    } elseif ($totalParts > 0) {
                        $amount = 0; // Recorded no actual part prices, no commission
                    } else {
                        $amount = $shopPay; // Legacy record: no parts/pro-rata data — full pay
                    }
                }

                if ($amount > 0) {
                    $this->createCommissionRecord($user, $amount, $proforma, $app, ucfirst($role) . ' commission');
                }
            }
        }

        // -------------------
        // ETERA CHERETA PROFORMA
        // -------------------
        elseif ($type === 'etera_chereta') {
            $total = (float) ($latestCost->etera_chereta_cost ?? 0);
            $base = $total / (1 + $vatRate);
            $vat = $total - $base;

            $rows[] = [
                'proforma_id'  => $proforma->id,
                'type'         => 'etera_chereta',
                'hourly_price' => $base,
                'hours'        => 1,
                'vat_rate'     => 15,
                'vat_amount'   => $vat,
                'total_amount' => $total,
                'is_paid'      => $bornPaid,
                'created_by'   => Auth::id(),
                'created_at'   => now(),
                'updated_at'   => now(),
            ];

            Log::info('Etera Chereta invoice row created', ['total' => $total]);
        }

        // -------------------
        // OTHERS/BUSINESS-OWNER COMMISSION (ALL TYPES EXCEPT INSURANCE)
        // -------------------
        if ($type !== 'insurance' && $proforma->poster && in_array($billingOwner->role ?? $proforma->poster->role, ['others', 'individual', 'garage']) && $othersPay > 0) {
            $this->createCommissionRecord($proforma->poster, $othersPay, $proforma, null, 'Others commission');
        }
        // -------------------
        // OPERATOR COMMISSION (POSITIVE - they earned money)
        // -------------------
        $selection = ProformaSelection::where('proforma_id', $proforma->id)
            ->where('active', true)
            ->first();

        if ($selection && $selection->employee_id) {
            $operator = User::find($selection->employee_id);
            if ($operator && $operatorPay > 0) {
                // Commission is POSITIVE (user earned money)
                $this->createCommissionRecord($operator, $operatorPay, $proforma, null, 'Operator commission');
                $selection->update(['commission_earned' => $operatorPay]);
            } else {
                Log::warning('Operator user not found or commission zero', [
                    'employee_id' => $selection->employee_id,
                    'operatorPay' => $operatorPay
                ]);
            }
        } else {
            Log::info('No active operator assigned for this proforma', ['proforma_id' => $proforma->id]);
        }

        // -------------------
        // SAVE INVOICE ROWS
        // -------------------
        ProformaInvoice::where('proforma_id', $proforma->id)->delete();
        $savedInvoices = [];
        foreach ($rows as $row) {
            $savedInvoices[] = ProformaInvoice::create($row);
        }
        Log::info('Proforma invoice saved', ['rows' => count($savedInvoices)]);

        // Email is sent after commit — see sendInvoiceEmail()

        // -------------------
        // WALLET TRANSACTION FOR POSTER (Customer pays — DEBIT)
        // -------------------
        $invoiceTotal = collect($rows)->sum('total_amount');

        // Idempotency: skip wallet debit if an invoice transaction already exists
        $alreadyDebited = \App\Models\Transaction::where('reference_type', Proforma::class)
            ->where('reference_id', $proforma->id)
            ->where('type', 'invoice')
            ->exists();

        if ($invoiceTotal > 0 && $billingOwner && !$alreadyDebited) {
            // WalletService convention: negative = debit, positive = credit.
            // Debits land on the company account (owner), not the employee
            // who posted the proforma — attribution stays via poster_id.
            app(WalletService::class)->processTransaction(
                $billingOwner,
                -$invoiceTotal,     // NEGATIVE — customer is charged
                'invoice',
                'Invoice for Proforma #' . $proforma->id,
                $proforma
            );
            Log::info('Invoice wallet transaction processed for poster', [
                'poster_id' => $proforma->poster->id,
                'billed_to' => $billingOwner->id,
                'total' => $invoiceTotal,
            ]);
        }

        $proforma->update(['status' => 'completed']);
        $proforma->verify();

        Log::info('Verification completed', ['proforma_id' => $proforma->id]);

        }); // end DB::transaction

        // --- After-commit work: send email (non-critical) ---
        $this->sendInvoiceEmail($proforma);
    }

    /**
     * Send the invoice-link email after verification (outside the DB transaction).
     */
    private function sendInvoiceEmail(Proforma $proforma): void
    {
        $invoice = ProformaInvoice::where('proforma_id', $proforma->id)->first();
        if (!$invoice) {
            return;
        }

        $recipientEmail = $proforma->customer_email ?? $proforma->poster?->email;
        if (!$recipientEmail || !\App\Models\EmailSetting::isEnabled('proforma_completed')) {
            return;
        }

        try {
            $invoiceUrl = url("/transaction/{$invoice->sku}");

            \Illuminate\Support\Facades\Mail::raw(
                "etera – Your Proforma is Complete!\n\n" .
                "Dear Customer,\n\n" .
                "Your proforma #{$proforma->file_number} has been completed successfully.\n\n" .
                "Your invoice (SKU: {$invoice->sku}) is now available.\n" .
                "View your full invoice here: {$invoiceUrl}\n\n" .
                "Thank you for using etera!",
                function ($message) use ($proforma, $recipientEmail, $invoice) {
                    $message->to($recipientEmail)
                            ->subject("etera – Invoice for Proforma #{$proforma->file_number} (SKU: {$invoice->sku})");
                }
            );

            \App\Models\SentEmail::log(
                'proforma_completed',
                $recipientEmail,
                $proforma->customer_name,
                $proforma->poster?->id,
                $proforma->id,
                "ETERA – Invoice for Proforma #{$proforma->file_number}",
                'sent'
            );
        } catch (\Throwable $emailEx) {
            Log::warning('Failed to send invoice link email', [
                'proforma_id' => $proforma->id,
                'error' => $emailEx->getMessage(),
            ]);
        }
    }

    /**
     * Create commission record (PaidUser) and wallet transaction
     * 
     * Commission Flow:
     * 1. PaidUser record tracks if commission is paid out or not
     * 2. User gets POSITIVE transaction (credit - they earned money)
     * 3. Admin gets commission_expense recorded (for tracking purposes)
     */
    private function createCommissionRecord(User $user, float $amount, Proforma $proforma, ?ProformaApplication $app, string $description)
    {
        try {
            // Commissions land on the company account: when an employee did
            // the work the money is paid to their owner. Attribution to the
            // actual earner stays via application_id -> applicationBy.
            $payee = $user;
            if ($user->registered_by) {
                $payee = User::find($user->registered_by) ?? $user;
            }

            // 0. Idempotency guard: never create the same commission twice.
            // verify() can run more than once per proforma (re-approval), and
            // duplicated PaidUser rows inflate balances and analytics totals.
            $alreadyExists = PaidUser::where('user_id', $payee->id)
                ->where('proforma_id', $proforma->id)
                ->when(
                    $app,
                    fn($q) => $q->where('application_id', $app->id),
                    fn($q) => $q->whereNull('application_id')
                )
                ->exists();

            if ($alreadyExists) {
                Log::info("Skipped duplicate {$description}", [
                    'user_id' => $payee->id,
                    'earner_id' => $user->id,
                    'proforma_id' => $proforma->id,
                    'application_id' => $app->id ?? null,
                ]);
                return;
            }

            // 1. Create PaidUser record (tracks payment status)
            $paid = PaidUser::create([
                'user_id' => $payee->id,
                'proforma_id' => $proforma->id,
                'application_id' => $app->id ?? null,
                'amount' => $amount,  // Always positive
                'is_paid' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Log::info("PaidUser created for {$description}", [
                'user_id' => $payee->id,
                'earner_id' => $user->id,
                'amount' => $amount,
                'paiduser_id' => $paid->id
            ]);

            // 2. User Transaction: Commission is CREDIT (positive = money they earned)
            app(WalletService::class)->processTransaction(
                $payee,
                $amount,   // POSITIVE — credit to their wallet
                'commission',
                "{$description} for Proforma #{$proforma->id}",
                $paid
            );

            Log::info("Commission (credit) transaction for user", [
                'user_id' => $payee->id,
                'earner_id' => $user->id,
                'amount' => $amount
            ]);

            // 3. Admin MIRROR: Record as future liability (commission to be paid)
           
        } catch (\Exception $e) {
            Log::error("Failed to process {$description}", [
                'user_id' => $user->id,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);
        }
    }
}

