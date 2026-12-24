<?php

namespace App\Services;

use App\Models\Proforma;
use App\Models\User;
use App\Models\Inbox;
use App\Notifications\InboxNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class InboxNotificationService
{
    /**
     * Put a proforma in many users' inboxes and notify them (in-app bell).
     * One lookup + one bulk insert; notifications use sendNow so they are
     * delivered immediately even when no queue worker is running.
     * Users who already have the proforma in their inbox are skipped.
     *
     * @param  \Illuminate\Support\Collection<int, User>|array  $users
     * @return int  number of users newly inboxed
     */
    public function distribute(Proforma $proforma, $users, string $source = 'admin'): int
    {
        $users = collect($users)->unique('id')->values();
        if ($users->isEmpty()) {
            return 0;
        }

        // Employees are separate accounts of their garage: whoever a garage is
        // inboxed to, each of its employees gets their own inbox row + notification.
        $garageIds = $users->filter(fn ($u) => ($u->role ?? 'garage') === 'garage')->pluck('id');
        if ($garageIds->isNotEmpty()) {
            $employees = User::whereIn('registered_by', $garageIds)
                ->where('role', 'employee')
                ->get(['id']);
            $users = $users->concat($employees)->unique('id')->values();
        }

        $existing = DB::table('inboxes')
            ->where('proforma_id', $proforma->id)
            ->whereIn('user_id', $users->pluck('id'))
            ->pluck('user_id');

        $fresh = $users->reject(fn ($u) => $existing->contains($u->id))->values();
        if ($fresh->isEmpty()) {
            return 0;
        }

        $now = now();
        DB::table('inboxes')->insert($fresh->map(fn ($u) => [
            'proforma_id' => $proforma->id,
            'user_id'     => $u->id,
            'source'      => $source,
            'created_at'  => $now,
            'updated_at'  => $now,
        ])->all());

        $proforma->loadMissing('brand');
        Notification::sendNow($fresh, new InboxNotification($proforma));

        return $fresh->count();
    }

    /**
     * Send proforma to spare-part users and notify them
     */
    public function sendToSparePartUsers(Proforma $proforma, array $userIds = [])
    {
        try {
            // If no specific users provided, get all spare-part users
            if (empty($userIds)) {
                $sparePartUsers = User::where('role', 'shop')->get();
            } else {
                $sparePartUsers = User::whereIn('id', $userIds)
                    ->where('role', 'shop')
                    ->get();
            }

            foreach ($sparePartUsers as $user) {
                // Create inbox record (idempotent)
                Inbox::firstOrCreate([
                    'proforma_id' => $proforma->id,
                    'user_id' => $user->id,
                ]);

                // Send notification
                $user->notify(new InboxNotification($proforma));
            }

            Log::info("Inbox notifications sent to " . $sparePartUsers->count() . " spare-part users for proforma {$proforma->id}");

            return [
                'success' => true,
                'message' => 'Inbox notifications sent successfully',
                'count' => $sparePartUsers->count()
            ];

        } catch (\Exception $e) {
            Log::error("Error sending inbox notifications: " . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Error sending inbox notifications: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Send proforma to garage users and notify them
     */
    public function sendToGarageUsers(Proforma $proforma, array $userIds = [])
    {
        try {
            // If no specific users provided, get all garage users
            if (empty($userIds)) {
                $garageUsers = User::where('role', 'garage')->get();
            } else {
                $garageUsers = User::whereIn('id', $userIds)
                    ->where('role', 'garage')
                    ->get();
            }

            $this->distribute($proforma, $garageUsers, 'admin');

            Log::info("Inbox notifications sent to " . $garageUsers->count() . " garage users for proforma {$proforma->id}");

            return [
                'success' => true,
                'message' => 'Inbox notifications sent successfully',
                'count' => $garageUsers->count()
            ];

        } catch (\Exception $e) {
            Log::error("Error sending inbox notifications: " . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Error sending inbox notifications: ' . $e->getMessage()
            ];
        }
    }
}
