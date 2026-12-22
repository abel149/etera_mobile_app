<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use App\Models\BillingStatement;

class BillingStatementGenerated extends Notification
{
    use Queueable;

    protected $statement;

    public function __construct(BillingStatement $statement)
    {
        $this->statement = $statement;
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $period = ucfirst($this->statement->period_type);

        return [
            'statement_sku' => $this->statement->sku,
            'period_type'   => $this->statement->period_type,
            'period_start'  => $this->statement->period_start->toDateString(),
            'period_end'    => $this->statement->period_end->toDateString(),
            'proforma_count' => $this->statement->proforma_count,
            'total_amount'  => (float) $this->statement->total_amount,
            'message'       => "Your {$period} billing statement ({$this->statement->period_start->toDateString()} – {$this->statement->period_end->toDateString()}) is ready: ETB {$this->statement->total_amount} for {$this->statement->proforma_count} proforma(s). Open the Billing tab to review.",
            'type'          => 'billing_statement_generated',
            'created_at'    => now()->toISOString(),
        ];
    }
}
