<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class WithdrawalRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'from',
        'amount',
        'bank_name',
        'account_number',
        'status',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'from');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Approve the withdrawal — atomically deducts balance.
     * Returns true on success, throws on insufficient balance.
     */
    public function approve(): bool
    {
        return DB::transaction(function () {
            $owner = User::where('id', $this->from)->lockForUpdate()->first();

            if (!$owner || $owner->balance < $this->amount) {
                throw new \RuntimeException('Insufficient balance to approve this withdrawal request');
            }

            $owner->decrement('balance', $this->amount);
            $this->update(['status' => 'approved']);

            return true;
        });
    }

    public function reject(): void
    {
        $this->update(['status' => 'rejected']);
    }
}
