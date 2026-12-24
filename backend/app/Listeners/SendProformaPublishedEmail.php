<?php

namespace App\Listeners;

use App\Events\ProformaPublished;
use App\Mail\ProformaFloatedMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class SendProformaPublishedEmail
{
    /**
     * Handle the event.
     */
    public function handle(ProformaPublished $event): void
    {
        $proforma = $event->proforma;
        $isTest   = $proforma->poster ? ($proforma->poster->is_test ?? false) : false;

        // Files that need garage bids go to every approved garage (inbox + in-app
        // notification). Independent of the shop email setting and brand.
        if ($proforma->isGarageOnlyInsurance() || $proforma->isShopGarageInsurance()) {
            try {
                $garages = \App\Models\User::where('role', 'garage')
                    ->where('approved', true)
                    ->where(fn($q) => $isTest
                        ? $q->where('is_test', true)
                        : $q->where('is_test', false)->orWhereNull('is_test'))
                    ->get(['id', 'role']);

                app(\App\Services\InboxNotificationService::class)
                    ->distribute($proforma, $garages, 'admin');
            } catch (\Throwable $e) {
                Log::warning('Failed to distribute proforma to garages', ['proforma_id' => $proforma->id, 'error' => $e->getMessage()]);
            }
        }

        // Garage-only files never go to shops
        if ($proforma->isGarageOnlyInsurance()) {
            return;
        }

        // Must have a brand to notify relevant shops
        if (!$proforma->car_brand_id) {
            return;
        }

        if (!\App\Models\EmailSetting::isEnabled('proforma_floated')) {
            return;
        }

        $subject = 'Proforma #' . $proforma->file_number . ' Published';

        // Notify shops (brand-filtered + is_test matched)
        $shopQuery = \App\Models\User::where('role', 'shop')
            ->where(function ($q) use ($isTest) {
                if ($isTest) {
                    $q->where('is_test', true);
                } else {
                    $q->where(fn($q2) => $q2->where('is_test', false)->orWhereNull('is_test'));
                }
            })
            ->whereHas('brands', function ($q) use ($proforma) {
                $q->where('brand_id', $proforma->car_brand_id);
            });

        // For insurance_shop_garage type, only notify users with shop_garage = 1
        if ($proforma->proforma_type === 'insurance_shop_garage') {
            $shopQuery->where('shop_garage', 1);
        }

        foreach ($shopQuery->distinct()->get() as $user) {
            if (empty($user->email)) {
                continue;
            }

            try {
                Mail::to($user->email)->queue(new ProformaFloatedMail($proforma));
                \App\Models\SentEmail::log('proforma_floated', $user->email, $user->name, $user->id, $proforma->id, $subject, 'sent');
            } catch (\Throwable $e) {
                Log::warning('Failed to send proforma float email', ['user_id' => $user->id, 'proforma_id' => $proforma->id, 'error' => $e->getMessage()]);
                \App\Models\SentEmail::log('proforma_floated', $user->email, $user->name, $user->id, $proforma->id, $subject, 'failed', $e->getMessage());
            }
        }
    }
}
