<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\HasEmployeeManagement;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\PartResource;
use App\Http\Resources\ProformaResource;
use App\Http\Resources\UserResource;
use App\Http\Resources\WithdrawalResource;
use App\Models\CarPart;
use App\Models\Inbox;
use App\Models\PaidUser;
use App\Models\Partial;
use App\Models\Proforma;
use App\Models\ProformaApplication;
use App\Models\ProformaPartPrice;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Notifications\ProformaApplicationReceived;
use App\Services\ProformaClosingService;
use App\Services\ProformaGroupService;
use App\Services\TelegramService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ShopController extends Controller
{
    use HasEmployeeManagement;

    // =========================================================================
    // Resolve the "owner" user ID.
    // An employee of a shop has registered_by = shop owner ID, so all data
    // operations run under the shop owner's account.
    // =========================================================================
    private function getOwnerId(): int
    {
        $user = auth()->user();
        return $user->registered_by ?? $user->id;
    }

    // =========================================================================
    // GET /api/v1/shop/dashboard
    // Application stats + balance + inbox count
    // =========================================================================
    public function dashboard()
    {
        $ownerId = $this->getOwnerId();
        $owner   = User::find($ownerId);

        $applications = ProformaApplication::with('proforma')
            ->where('application_by', $ownerId)
            ->get();

        $inboxCount = Inbox::where('user_id', $ownerId)->count();

        return response()->json([
            'success' => true,
            'data'    => [
                'balance'         => (float) $owner->balance,
                'inbox_count'     => $inboxCount,
                'total'           => $applications->count(),
                'pending'         => $applications->filter(
                    fn($a) => in_array(optional($a->proforma)->status, ['pending', 'opened', 'published'])
                )->count(),
                'completed'       => $applications->filter(
                    fn($a) => optional($a->proforma)->status === 'completed'
                )->count(),
            ],
        ]);
    }

    // =========================================================================
    // GET /api/v1/shop/inbox
    // Proformas directed to this shop (via Inbox)
    // =========================================================================
    public function inbox()
    {
        $ownerId   = $this->getOwnerId();
        $inboxItems = Inbox::where('user_id', $ownerId)
            ->with(['proforma.brand', 'proforma.parts'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'count'   => $inboxItems->count(),
            'data'    => $inboxItems->map(fn($item) => [
                'inbox_id'    => $item->proforma_id,
                'proforma'    => $item->proforma ? new ProformaResource($item->proforma) : null,
                'received_at' => $item->created_at?->toIso8601String(),
            ]),
        ]);
    }

    // =========================================================================
    // GET /api/v1/shop/proformas
    // List published/floated proformas available for this shop to apply.
    // Filtered by the shop's registered brands.
    // =========================================================================
    public function proformas(Request $request)
    {
        $ownerId = $this->getOwnerId();
        $owner   = User::find($ownerId);

        // Brand IDs this shop handles
        $brandIds = $owner ? $owner->brands()->pluck('brands.id')->toArray() : [];

        // Active Partial records for this shop — these unlock "pending" (already
        // closed for full applications) proformas that still need specific parts filled.
        $partialProformaIds = Partial::where('user_id', $ownerId)
            ->where('active', true)
            ->pluck('proforma_id')
            ->toArray();

        $query = Proforma::with(['brand', 'parts', 'poster'])
            ->where(function ($q) use ($partialProformaIds) {
                $q->whereIn('status', ['published', 'opened'])
                  ->orWhere(function ($pq) use ($partialProformaIds) {
                      $pq->where('status', 'pending')
                         ->whereIn('id', $partialProformaIds);
                  });
            })
            ->where(function ($q) use ($brandIds) {
                if (!empty($brandIds)) {
                    $q->whereIn('car_brand_id', $brandIds);
                }
            });

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Exclude proformas this shop already applied to, unless they still have
        // an active Partial record for a different group of the same proforma.
        $appliedProformaIds = ProformaApplication::where('application_by', $ownerId)
            ->pluck('proforma_id')
            ->toArray();

        if (!empty($appliedProformaIds)) {
            $query->where(function ($q) use ($appliedProformaIds, $partialProformaIds) {
                $q->whereNotIn('id', $appliedProformaIds)
                  ->orWhereIn('id', $partialProformaIds);
            });
        }

        $proformas = $query->orderBy('created_at', 'desc')->paginate(15);

        // Preload active Partial rows for the proformas on this page (grouped by proforma_id)
        $partialsByProformaId = Partial::where('user_id', $ownerId)
            ->where('active', true)
            ->whereIn('proforma_id', $proformas->pluck('id'))
            ->get()
            ->groupBy('proforma_id');

        return response()->json([
            'success'    => true,
            'data'       => $proformas->map(function ($p) use ($ownerId, $partialsByProformaId) {
                $myPartials = $partialsByProformaId->get($p->id, collect());
                $isPartial  = $myPartials->isNotEmpty();

                return [
                    'id'              => $p->id,
                    'file_number'     => $p->file_number,
                    'status'          => $p->status,
                    'customer_name'   => $p->customer_name,
                    'brand'           => $p->brand ? ['id' => $p->brand->id, 'name' => $p->brand->name] : null,
                    'model'           => $p->model,
                    'year'            => $p->year,
                    'parts_count'     => $p->parts->count(),
                    'already_applied' => ProformaApplication::where('application_by', $ownerId)
                        ->where('proforma_id', $p->id)->exists(),
                    'is_partial'      => $isPartial,
                    'partial_groups'  => $myPartials->map(fn($pt) => [
                        'inbox_group'  => $pt->inbox_group,
                        'parts_needed' => $pt->parts_needed,
                    ])->values(),
                    'created_at'      => $p->created_at?->toIso8601String(),
                    'proforma'        => new ProformaResource($p),
                ];
            }),
            'pagination' => [
                'current_page' => $proformas->currentPage(),
                'last_page'    => $proformas->lastPage(),
                'per_page'     => $proformas->perPage(),
                'total'        => $proformas->total(),
            ],
        ]);
    }

    // =========================================================================
    // GET /api/v1/shop/proformas/{id}
    // Full proforma detail for a shop to review before applying.
    // Clears inbox entry on view.
    // =========================================================================
    public function proformaDetail($id)
    {
        $ownerId  = $this->getOwnerId();
        $proforma = Proforma::with(['brand', 'parts'])
            ->whereIn('status', ['pending', 'opened', 'published'])
            ->find($id);

        if (!$proforma) {
            return response()->json(['success' => false, 'message' => 'Proforma not found or no longer accepting applications.'], 404);
        }

        // This shop's active Partial records for this proforma (one per group they were invited to)
        $myPartials = Partial::where('proforma_id', $proforma->id)
            ->where('user_id', $ownerId)
            ->where('active', true)
            ->get();

        $alreadyApplied = ProformaApplication::where('application_by', $ownerId)
            ->where('proforma_id', $proforma->id)
            ->exists();

        // Don't clear the inbox entry if this is a pending (partial-only) proforma —
        // the shop still needs to see it in their inbox/list until they submit.
        if ($proforma->status !== 'pending' || $myPartials->isEmpty()) {
            Inbox::where('user_id', $ownerId)->where('proforma_id', $proforma->id)->delete();
        }

        // For each active partial group, report which proforma_part_ids are already
        // locked (priced by another shop in this group) so the mobile UI can grey them out.
        $partialGroups = $myPartials->map(function ($pt) use ($proforma) {
            $lockedPartIds = ProformaPartPrice::where('proforma_id', $proforma->id)
                ->where('inbox_group', $pt->inbox_group)
                ->whereNotNull('proforma_part_id')
                ->where(function ($q) {
                    $q->where('unit_price', '>', 0)
                      ->orWhere('price_is_encrypted', true);
                })
                ->pluck('proforma_part_id')
                ->values();

            return [
                'inbox_group'     => $pt->inbox_group,
                'parts_needed'    => $pt->parts_needed,
                'locked_part_ids' => $lockedPartIds,
            ];
        })->values();

        return response()->json([
            'success'         => true,
            'already_applied' => $alreadyApplied,
            'is_partial'      => $myPartials->isNotEmpty(),
            'partial_groups'  => $partialGroups,
            'data'            => [
                'proforma' => new ProformaResource($proforma),
                'parts'    => PartResource::collection($proforma->parts),
            ],
        ]);
    }

    // =========================================================================
    // POST /api/v1/shop/proformas/{id}/apply
    // Submit a per-part price quote for a proforma. Supports collaborative
    // "partial" filling: when a proforma requires multiple shop slots (groups)
    // and one shop can't price every part, the remaining parts are broadcast
    // to other eligible shops (see ProformaGroupService / Partial model).
    //
    // Payload (plain):
    //   {
    //     "application_mode": "auto" | "full" | "partial",   // optional, default "auto"
    //     "assigned_group": 2,                                // required when application_mode="partial"
    //     "discount": 5,
    //     "parts": [
    //       { "proforma_part_id": 1, "unit_price": 1200 },
    //       { "proforma_part_id": 2, "unit_price": 800 }
    //     ]
    //   }
    //
    // Payload (per-part encrypted — for insurance proformas with group slots):
    //   {
    //     "application_mode": "auto" | "full" | "partial",
    //     "assigned_group": 2,
    //     "discount": 5,
    //     "prices_encrypted": true,
    //     "parts": [
    //       { "proforma_part_id": 1, "encrypted_unit_price": "<base64 RSA-OAEP>" },
    //       { "proforma_part_id": 2, "encrypted_unit_price": "<base64 RSA-OAEP>" }
    //     ],
    //     "encrypted_aes_key": "...",   // optional, for PDF
    //     "encrypted_pdf": "..."        // optional, base64
    //   }
    //
    // Payload (legacy single-amount encrypted — non-group insurance proformas):
    //   {
    //     "prices_encrypted": true,
    //     "encrypted_amount": "<base64 RSA-OAEP>",
    //     "discount": 5
    //   }
    //
    // Quantity is taken from the proforma part itself (not from the client).
    // Amount is auto-calculated server-side for plain submissions; for encrypted
    // submissions the plaintext amount is hidden from the server.
    // =========================================================================
    public function applyProforma(Request $request, $id)
    {
        $ownerId = $this->getOwnerId();

        try {
            return DB::transaction(function () use ($request, $id, $ownerId) {

                // Row-level lock — prevents race conditions on simultaneous submissions
                $proforma = Proforma::where('id', $id)
                    ->whereIn('status', ['pending', 'opened', 'published'])
                    ->lockForUpdate()
                    ->first();

                if (!$proforma) {
                    return response()->json(['success' => false, 'message' => 'Proforma not found or no longer accepting applications.'], 404);
                }

                $requiredShops   = (int) ($proforma->required_number_of_shops ?? 0);
                $requiredGarages = (int) ($proforma->required_number_of_garages ?? 0);
                $isEteraChereta  = ($requiredShops + $requiredGarages) === 0;

                // Duplicate guard — a second application is only allowed if the shop
                // currently has an active Partial record (filling a different group).
                $alreadyApplied = ProformaApplication::where('application_by', $ownerId)
                    ->where('proforma_id', $proforma->id)
                    ->exists();
                $hasActivePartial = Partial::where('proforma_id', $proforma->id)
                    ->where('user_id', $ownerId)
                    ->where('active', true)
                    ->exists();

                if ($alreadyApplied && !$hasActivePartial) {
                    return response()->json(['success' => false, 'message' => 'You have already applied to this proforma.'], 422);
                }

                // Determine whether this proforma requires encrypted submissions
                $posterRequiresEncryption = $proforma->poster
                    && in_array(optional($proforma->poster)->role, ['insurance', 'insurance_agent'])
                    && $proforma->poster->has_encryption;

                $isEncrypted = $request->boolean('prices_encrypted', false);

                // If the poster has encryption enabled, encrypted submission is mandatory
                if ($posterRequiresEncryption && !$isEncrypted) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Encrypted price submission is required for this proforma. Fetch the insurance public key first.',
                    ], 422);
                }

                // ── Group / partial resolution ─────────────────────────────────────
                // Runs for both plain and per-part encrypted submissions when the
                // proforma requires multiple shop slots. The legacy single-amount
                // encrypted path (no `parts` array) skips this and takes no group.
                $groupService          = new ProformaGroupService();
                $isPartialApplication  = false;
                $inboxGroup            = null;
                $hasEncryptedParts     = $isEncrypted && is_iterable($request->input('parts'));

                if ($requiredShops > 0 && (!$isEncrypted || $hasEncryptedParts)) {
                    $applicationMode = $request->input('application_mode', 'auto');
                    $requestedGroup  = $request->integer('assigned_group');

                    if ($applicationMode === 'full') {
                        $inboxGroup = $groupService->autoAssignGroup($proforma);
                        if ($inboxGroup === null) {
                            return response()->json([
                                'success' => false,
                                'message' => 'No empty proforma slot is available. Please use one of the partial proforma cards.',
                            ], 422);
                        }
                    } elseif ($applicationMode === 'partial') {
                        $ownPartial = Partial::where('proforma_id', $proforma->id)
                            ->where('user_id', $ownerId)
                            ->where('inbox_group', $requestedGroup)
                            ->where('active', true)
                            ->first();

                        if (!$ownPartial) {
                            return response()->json(['success' => false, 'message' => 'This partial proforma is no longer available.'], 422);
                        }

                        $inboxGroup           = $ownPartial->inbox_group;
                        $isPartialApplication = true;
                    } else {
                        // auto: prefer own inbox group, else active partial, else a fresh empty slot
                        $ownInbox   = $proforma->inboxes()->where('user_id', $ownerId)->first();
                        $inboxGroup = $ownInbox?->inbox_group;

                        $ownPartial = Partial::where('proforma_id', $proforma->id)
                            ->where('user_id', $ownerId)
                            ->where('active', true)
                            ->first();

                        if ($ownPartial) {
                            $inboxGroup           = $ownPartial->inbox_group;
                            $isPartialApplication = true;
                        } elseif ($inboxGroup === null) {
                            $inboxGroup = $groupService->autoAssignGroup($proforma);

                            if ($inboxGroup === null) {
                                return response()->json([
                                    'success' => false,
                                    'message' => 'All available slots are currently being filled. You may receive a notification if additional pricing is needed.',
                                ], 422);
                            }
                        }
                    }
                }

                // priceGroup is null for non-group proformas (required_number_of_shops = 0)
                // to avoid colliding with the unique constraint on proforma_part_prices.
                // The legacy single-amount encrypted path (no `parts`) also gets null
                // since it doesn't write per-part rows.
                $priceGroup = ($requiredShops > 0 && (!$isEncrypted || $hasEncryptedParts))
                    ? $inboxGroup
                    : null;

                $partsProcessed   = 0;
                $filledPartsCount = 0;
                $totalPartsCount  = $proforma->parts()->count();

                if ($isEncrypted) {
                    if ($hasEncryptedParts) {
                        // ── Per-part encrypted path (group / partial aware) ────────────
                        // Each part's unit price is RSA-OAEP encrypted with the insurance
                        // public key. The server stores the ciphertexts and never sees the
                        // plaintext prices. Group locking, partial tracking, and broadcast
                        // logic mirror the plain path.
                        $validated = $request->validate([
                            'parts'                          => ['required', 'array', 'min:1'],
                            'parts.*.proforma_part_id'        => ['required', 'integer', 'exists:proforma_part,id'],
                            'parts.*.encrypted_unit_price'    => ['required', 'string'],
                            'parts.*.encrypted_part_total'    => ['nullable', 'string'],
                            'discount'                        => ['nullable', 'numeric', 'min:0', 'max:100'],
                            'encrypted_aes_key'               => ['nullable', 'string'],
                            'encrypted_pdf'                   => ['nullable', 'string'],
                        ]);

                        $discount = (float) ($validated['discount'] ?? 0);
                        $priceMap = collect($validated['parts'])->keyBy('proforma_part_id');

                        // Locked parts already priced by another shop in this group.
                        $lockedPartIds = ($priceGroup !== null)
                            ? ProformaPartPrice::where('proforma_id', $proforma->id)
                                ->where('inbox_group', $priceGroup)
                                ->whereNotNull('proforma_part_id')
                                ->where(function ($q) {
                                    $q->where('unit_price', '>', 0)
                                      ->orWhere('price_is_encrypted', true);
                                })
                                ->pluck('proforma_part_id')
                                ->toArray()
                            : [];

                        // Encrypted total is opaque to the server — we store a single
                        // encrypted_amount on the application only if the client provided
                        // one; otherwise it stays null (per-part encrypted only).
                        $appEncryptedAmount = $request->filled('encrypted_amount')
                            ? $request->input('encrypted_amount')
                            : null;

                        $application = ProformaApplication::create([
                            'proforma_id'         => $proforma->id,
                            'application_by'      => $ownerId,
                            'from'                => 'shop',
                            'amount'              => 0, // hidden
                            'discount'            => $discount,
                            'encrypted_amount'    => $appEncryptedAmount,
                            'amount_is_encrypted' => true,
                            'inbox_group'         => $inboxGroup,
                        ]);

                        foreach ($proforma->parts as $part) {
                            if (in_array($part->id, $lockedPartIds)) continue;

                            $entry = $priceMap->get($part->id);
                            if (!$entry || empty($entry['encrypted_unit_price'])) continue;

                            $quantity  = $part->quantity ?? 1;
                            $carPartId = CarPart::firstOrCreate(
                                ['name' => 'ppart_' . $part->id],
                                ['component' => $part->component ?: 'Mechanical Parts']
                            )->id;

                            $application->prices()->create([
                                'car_part_id'          => $carPartId,
                                'proforma_part_id'     => $part->id,
                                'proforma_id'          => $proforma->id,
                                'inbox_group'          => $priceGroup,
                                'quantity'             => $quantity,
                                'unit_price'           => 0, // hidden
                                'part_total'           => 0, // hidden
                                'encrypted_unit_price' => $entry['encrypted_unit_price'],
                                'encrypted_part_total' => $entry['encrypted_part_total'] ?? null,
                                'price_is_encrypted'   => true,
                            ]);

                            $partsProcessed++;
                            $filledPartsCount++;
                        }

                        $application->update([
                            'filled_parts_count' => $filledPartsCount,
                            'total_parts_count'  => $totalPartsCount,
                            'is_partial'         => $filledPartsCount < $totalPartsCount,
                        ]);

                        // Attach encrypted PDF if provided
                        if ($request->filled('encrypted_pdf')) {
                            $encBytes = base64_decode($request->encrypted_pdf);
                            $path     = 'encrypted-pdfs/' . $proforma->id . '-' . $ownerId . '-' . time() . '.enc';
                            \Illuminate\Support\Facades\Storage::put($path, $encBytes);

                            \App\Models\ApplicationPdf::create([
                                'application_id'    => $application->id,
                                'path'              => $path,
                                'storage_type'      => 'encrypted',
                                'encrypted_aes_key' => $request->encrypted_aes_key,
                            ]);
                        }

                        // If this group is now fully priced, close it off.
                        if ($inboxGroup !== null && $groupService->isGroupComplete($proforma, $inboxGroup)) {
                            $proforma->inboxes()
                                ->whereIn('source', ['insurance', 'admin'])
                                ->where('inbox_group', $inboxGroup)
                                ->whereHas('user', fn ($q) => $q->where('role', 'shop'))
                                ->delete();
                            Partial::deactivateGroup($proforma->id, $inboxGroup);
                        }

                        $finalAmount = 0; // hidden
                    } else {
                        // ── Legacy single-amount encrypted path (all-or-nothing) ───────
                        $request->validate([
                            'encrypted_amount'  => ['required', 'string'],
                            'encrypted_aes_key' => ['nullable', 'string'],
                            'encrypted_pdf'     => ['nullable', 'string'],
                            'discount'          => ['nullable', 'numeric', 'min:0', 'max:100'],
                        ]);

                        $discount    = (float) ($request->discount ?? 0);
                        $finalAmount = 0; // Hidden — actual amount is inside encrypted_amount

                        $appData = [
                            'proforma_id'       => $proforma->id,
                            'application_by'    => $ownerId,
                            'from'              => 'shop',
                            'amount'            => $finalAmount,
                            'discount'          => $discount,
                            'encrypted_amount'  => $request->encrypted_amount,
                            'amount_is_encrypted' => true,
                            'inbox_group'       => $inboxGroup,
                            'filled_parts_count'=> $totalPartsCount,
                            'total_parts_count' => $totalPartsCount,
                            'is_partial'        => false,
                        ];

                        $application = ProformaApplication::create($appData);

                        // Attach encrypted PDF if provided
                        if ($request->filled('encrypted_pdf')) {
                            $encBytes = base64_decode($request->encrypted_pdf);
                            $path     = 'encrypted-pdfs/' . $proforma->id . '-' . $ownerId . '-' . time() . '.enc';
                            \Illuminate\Support\Facades\Storage::put($path, $encBytes);

                            \App\Models\ApplicationPdf::create([
                                'application_id'    => $application->id,
                                'path'              => $path,
                                'storage_type'      => 'encrypted',
                                'encrypted_aes_key' => $request->encrypted_aes_key,
                            ]);
                        }
                    }

                } else {
                    // Plain path — validate per-part unit prices
                    $validated = $request->validate([
                        'parts'                    => ['required', 'array', 'min:1'],
                        'parts.*.proforma_part_id' => ['required', 'integer', 'exists:proforma_part,id'],
                        'parts.*.unit_price'       => ['required', 'numeric', 'min:0'],
                        'discount'                 => ['nullable', 'numeric', 'min:0', 'max:100'],
                    ]);

                    $discount = (float) ($validated['discount'] ?? 0);
                    $priceMap = collect($validated['parts'])->keyBy('proforma_part_id');

                    // Parts already priced by another shop in this group must be skipped
                    // (locked) — prevents double-pricing and unique constraint violations.
                    $lockedPartIds = ($priceGroup !== null)
                        ? ProformaPartPrice::where('proforma_id', $proforma->id)
                            ->where('inbox_group', $priceGroup)
                            ->whereNotNull('proforma_part_id')
                            ->where(function ($q) {
                                $q->where('unit_price', '>', 0)
                                  ->orWhere('price_is_encrypted', true);
                            })
                            ->pluck('proforma_part_id')
                            ->toArray()
                        : [];

                    $totalAmount = 0;
                    foreach ($proforma->parts as $part) {
                        if (in_array($part->id, $lockedPartIds)) continue;
                        $unitPrice = (float) ($priceMap[$part->id]['unit_price'] ?? 0);
                        if ($unitPrice > 0) {
                            $totalAmount += $unitPrice * ($part->quantity ?? 1);
                        }
                    }

                    $discountAmount = ($totalAmount * $discount) / 100;
                    $finalAmount    = max($totalAmount - $discountAmount, 1);

                    $application = ProformaApplication::create([
                        'proforma_id'    => $proforma->id,
                        'application_by' => $ownerId,
                        'from'           => 'shop',
                        'amount'         => $finalAmount,
                        'discount'       => $discount,
                        'inbox_group'    => $inboxGroup,
                    ]);

                    // Save per-part price rows, skipping locked parts and blank/zero entries.
                    foreach ($proforma->parts as $part) {
                        if (in_array($part->id, $lockedPartIds)) continue;

                        $unitPrice = (float) ($priceMap[$part->id]['unit_price'] ?? 0);
                        if ($unitPrice <= 0) continue;

                        $quantity  = $part->quantity ?? 1;
                        $carPartId = CarPart::firstOrCreate(
                            ['name' => 'ppart_' . $part->id],
                            ['component' => $part->component ?: 'Mechanical Parts']
                        )->id;

                        $application->prices()->create([
                            'car_part_id'      => $carPartId,
                            'proforma_part_id' => $part->id,
                            'proforma_id'      => $proforma->id,
                            'inbox_group'      => $priceGroup,
                            'quantity'         => $quantity,
                            'unit_price'       => $unitPrice,
                            'part_total'       => $unitPrice * $quantity,
                        ]);

                        $partsProcessed++;
                        $filledPartsCount++;
                    }

                    $application->update([
                        'filled_parts_count' => $filledPartsCount,
                        'total_parts_count'  => $totalPartsCount,
                        'is_partial'         => $filledPartsCount < $totalPartsCount,
                    ]);

                    // If this group is now fully priced, close it off: remove any remaining
                    // inbox invites for the group and deactivate its Partial broadcasts.
                    if ($inboxGroup !== null && $groupService->isGroupComplete($proforma, $inboxGroup)) {
                        $proforma->inboxes()
                            ->whereIn('source', ['insurance', 'admin'])
                            ->where('inbox_group', $inboxGroup)
                            ->whereHas('user', fn ($q) => $q->where('role', 'shop'))
                            ->delete();
                        Partial::deactivateGroup($proforma->id, $inboxGroup);
                    }
                }

                // Clear this shop's own inbox entry for the proforma
                Inbox::where('user_id', $ownerId)->where('proforma_id', $proforma->id)->delete();

                // One-submission rule: clear any remaining Partial records for this shop
                Partial::clearForUser($proforma->id, $ownerId);

                // Progress counts for notification content
                $totalRequired = $requiredShops + $requiredGarages;
                $currentCount  = $proforma->applications()->count();

                // Telegram notification to poster
                try {
                    if ($proforma->poster && !empty($proforma->poster->telegram_chat_id)) {
                        (new TelegramService())->sendApplicationReceivedNotification(
                            $proforma->poster->telegram_chat_id,
                            $proforma,
                            'shop'
                        );
                    }
                } catch (\Throwable $e) {
                    Log::warning('Shop apply: Telegram notification failed', [
                        'proforma_id' => $proforma->id,
                        'error'       => $e->getMessage(),
                    ]);
                }

                // Database notification to poster (with correct progress counts)
                $applicant = auth()->user();
                if ($proforma->poster && $proforma->poster->id !== $ownerId) {
                    $proforma->poster->notify(
                        new ProformaApplicationReceived($proforma, $application, $applicant, $currentCount, $totalRequired)
                    );
                }

                // Auto-close: for group-based shop proformas, "shop requirement met" means
                // enough GROUPS are fully priced (not just enough application rows).
                // Applies to plain AND per-part encrypted submissions — the legacy
                // single-amount encrypted path has no per-part rows so it falls through
                // to the application-count branch.
                $garageCount = $proforma->applications()->where('from', 'garage')->count();
                $garageRequirementMet = $requiredGarages === 0 || $garageCount >= $requiredGarages;

                $useGroupClosing = $requiredShops > 0 && !$isEteraChereta && (!$isEncrypted || $hasEncryptedParts);

                if ($useGroupClosing) {
                    $completePriceGroups = $totalPartsCount > 0
                        ? ProformaPartPrice::where('proforma_id', $proforma->id)
                            ->whereNotNull('inbox_group')
                            ->select('inbox_group')
                            ->groupBy('inbox_group')
                            ->havingRaw('COUNT(DISTINCT proforma_part_id) >= ?', [$totalPartsCount])
                            ->pluck('inbox_group')
                        : collect();
                    $shopRequirementMet = $completePriceGroups->count() >= $requiredShops;
                } else {
                    $shopCount = $proforma->applications()->where('from', 'shop')->count();
                    $shopRequirementMet = $requiredShops === 0 || $shopCount >= $requiredShops;
                }

                if (!$isEteraChereta && $garageRequirementMet && $shopRequirementMet) {
                    (new ProformaClosingService())->closeProforma($proforma, $ownerId);
                } elseif ((!$isEncrypted || $hasEncryptedParts) && $inboxGroup !== null && !$groupService->isGroupComplete($proforma, $inboxGroup)) {
                    // This group was only partially filled and no other shop is inboxed for
                    // it anymore — broadcast the remaining parts to other eligible shops.
                    $groupService->checkAndTriggerPartials($proforma, $inboxGroup);
                }

                Log::info('Shop apply proforma: completed', [
                    'proforma_id'      => $proforma->id,
                    'application_id'   => $application->id,
                    'parts_saved'      => $partsProcessed,
                    'final_amount'     => $finalAmount,
                    'inbox_group'      => $inboxGroup,
                    'is_partial'       => $isPartialApplication,
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Price quote submitted successfully.',
                    'data'    => [
                        'application_id'      => $application->id,
                        'amount'              => $isEncrypted ? null : round($finalAmount, 2),
                        'amount_is_encrypted' => $isEncrypted,
                        'discount'            => $discount,
                        'parts_processed'     => $partsProcessed,
                        'inbox_group'         => $inboxGroup,
                        'is_partial'          => $isPartialApplication,
                        'proforma_status'     => $proforma->fresh()->status,
                    ],
                ], 201);
            });

        } catch (\Throwable $e) {
            Log::error('Shop apply proforma failed', [
                'proforma_id' => $id,
                'user_id'     => auth()->id(),
                'error'       => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Failed to submit quote. Please try again.'], 500);
        }
    }

    // =========================================================================
    // GET /api/v1/shop/my-applications
    // All applications submitted by this shop, paginated.
    // =========================================================================
    public function myApplications(Request $request)
    {
        $ownerId      = $this->getOwnerId();
        $applications = ProformaApplication::with(['proforma.brand', 'proforma.parts', 'prices'])
            ->where('application_by', $ownerId)
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return response()->json([
            'success'    => true,
            'data'       => $applications->map(fn($app) => [
                'application_id' => $app->id,
                'amount'         => (float) $app->amount,
                'discount'       => (float) ($app->discount ?? 0),
                'submitted_at'   => $app->created_at?->toIso8601String(),
                'parts_pricing'  => $app->prices->map(fn($p) => [
                    'part_id'    => $p->car_part_id,
                    'unit_price' => (float) $p->unit_price,
                    'quantity'   => (int) $p->quantity,
                    'part_total' => (float) $p->part_total,
                ]),
                'proforma'       => $app->proforma ? new ProformaResource($app->proforma) : null,
            ]),
            'pagination' => [
                'current_page' => $applications->currentPage(),
                'last_page'    => $applications->lastPage(),
                'per_page'     => $applications->perPage(),
                'total'        => $applications->total(),
            ],
        ]);
    }

    // =========================================================================
    // GET /api/v1/shop/balance
    // Commissions earned from Etera. Shops have no outgoing invoices.
    // =========================================================================
    public function balance()
    {
        $owner = User::find($this->getOwnerId());

        $commissions = PaidUser::where('user_id', $owner->id)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn($p) => [
                'date'      => $p->created_at->toIso8601String(),
                'type'      => 'commission',
                'reference' => 'Commission from Etera',
                'amount'    => abs((float) $p->amount),
                'is_paid'   => (bool) $p->is_paid,
            ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'balance'              => (float) $owner->balance,
                'pending_commissions'  => $commissions->where('is_paid', false)->sum('amount'),
                'paid_commissions'     => $commissions->where('is_paid', true)->sum('amount'),
                'total_commissions'    => $commissions->sum('amount'),
                'withdrawal_requests'  => WithdrawalResource::collection(
                    $owner->withdrawalRequests()->orderBy('created_at', 'desc')->get()
                ),
                'transactions'         => $commissions->values(),
            ],
        ]);
    }

    // =========================================================================
    // POST /api/v1/shop/withdraw
    // Request a withdrawal. Amount must not exceed balance.
    // Body: { "amount": 500, "bank_name": "CBE", "account_number": "1000123456" }
    // =========================================================================
    public function submitWithdrawal(Request $request)
    {
        $owner = User::find($this->getOwnerId());

        $validated = $request->validate([
            'amount'         => ['required', 'numeric', 'min:1', 'max:' . $owner->balance],
            'bank_name'      => ['required', 'string', 'in:CBE,Abyssiniya,Awash,Dashen,Enat,Wegagen,Tsedey'],
            'account_number' => ['required', 'string'],
        ]);

        $withdrawal = WithdrawalRequest::create([
            'from'           => $owner->id,
            'amount'         => $validated['amount'],
            'bank_name'      => $validated['bank_name'],
            'account_number' => $validated['account_number'],
            'status'         => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Withdrawal request submitted successfully.',
            'data'    => new WithdrawalResource($withdrawal),
        ], 201);
    }

    // =========================================================================
    // GET /api/v1/shop/employees
    // List all employees registered under this shop.
    // =========================================================================
    // Employee management (listEmployees / createEmployee / deleteEmployee)
    // provided by HasEmployeeManagement trait
    // =========================================================================

    /**
     * shop management for the admin side
     */
     
        /**
     * Store a newly created resource in storage.
     */
public function createShop(Request $request)
{
    $request->validate([
        'name' => 'required',
        'email' => 'nullable|email|unique:users,email',
        'phone_number' => 'required|unique:users,phone_number',
        'location' => 'required',

        // Password is optional; if null, default will be applied
        'password' => 'nullable|min:6|max:6|confirmed',

        'tin_number' => 'required|unique:users,tin_number',
        'brands' => 'required',
        'brands.*' => 'required|exists:brands,id',

        'license_image' => 'required|file|image',
        'stamp_image' => 'required|file|image',
    ]);

    // Use provided password or generate a secure random one
    $plainPassword = $request->filled('password') ? $request->password : Str::random(10);

    // Generate UNIQUE store_id
    do {
        $lastNumber = User::whereNotNull('store_id')
            ->selectRaw("MAX(CAST(SUBSTRING(store_id, 4) AS UNSIGNED)) as max_id")
            ->value('max_id');

        $newStoreId = 'ES-' . str_pad(($lastNumber + 1), 4, '0', STR_PAD_LEFT);

    } while (User::where('store_id', $newStoreId)->exists());

    // Upload images
    $licenseImagePath = $request->file('license_image')->store('public/licenses');
    $stampImagePath = $request->file('stamp_image')->store('public/stamps');

    // Create the shop user
    $user = User::create([
        'name' => $request->name,
        'email' => $request->email,
        'phone_number' => $request->phone_number,
        'password' => Hash::make($plainPassword),
        'location' => $request->location,
        'role' => 'shop',
        'tin_number' => $request->tin_number,
        'registered_by' => auth()->user()->id,
        'license_image' => $licenseImagePath,
        'stamp_image' => $stampImagePath,
        'store_id' => $newStoreId,
    ]);

    // Attach brands
    foreach ($request->brands as $brand) {
        BrandUser::create([
            'brand_id' => $brand,
            'user_id' => $user->id,
        ]);
    }

    return response()->json([
        'success' => true,
        'message' => 'Shop created successfully.',
        'data'    => [
            'user'          => $user,
            'temp_password' => $request->filled('password') ? null : $plainPassword,
        ],
    ]);
}

public function editShop(string $id)
{

     // Check if the authenticated user is an admin or marketer
     if (!Auth::check() || !in_array(Auth::user()->role, ['admin', 'marketer'])) {
        return redirect()->back()->with('error', 'Unauthorized access');
    }


    // Find the shop by ID
    $shop = User::findOrFail($id);

    // Fetch the brands associated with the shop (user)
    $brands = BrandUser::where('user_id', $id)->pluck('brand_id')->toArray();

    // Fetch all available brands to display in the form (optional)
    $allBrands = \App\Models\Brand::latest()->get();

   return response()->json([
        'success' => true,
        'data' => [
            'shop' => $shop,
            'brands' => $brands,
            'allBrands' => $allBrands
        ]
    ]);




}

      /**
     * Update the specified resource in storage.
     */
    public function updateShop(Request $request, string $id)
    {


        
        $request->validate([
            'name' => 'required',
            'email' => 'nullable|email|unique:users,email,' . $id,
            'phone_number' => 'required|unique:users,phone_number,' . $id,
            'location' => 'required',
            // 'business_license_number' => 'required|unique:users,business_license_number,' . $id,
            // 'license_expire_date' => 'required|date',
            'tin_number' => 'required|unique:users,tin_number,' . $id,
            'brands' => 'required',
            'brands.*' => 'required|exists:brands,id', // Ensure the brand exists
            'license_image' => 'nullable|file|image',
            'stamp_image' => 'nullable|file|image',


        ]);
    
        // Find the shop to update
        $shop = User::findOrFail($id);
    
    
        // Handle image update if a new image is uploaded
        if ($request->hasFile('license_image')) {
            // Delete the old image if it exists
            if ($shop->license_image && Storage::exists('public/licenses/' . $shop->license_image)) {
                Storage::delete('public/licenses/' . $shop->license_image);
            }
            // Store the new license image
            $shop->license_image = $request->file('license_image')->store('licenses', 'public');
        }
    
        if ($request->hasFile('stamp_image')) {
            // Delete the old image if it exists
            if ($shop->stamp_image && Storage::exists('public/stamps/' . $shop->stamp_image)) {
                Storage::delete('public/stamps/' . $shop->stamp_image);
            }
            // Store the new stamp image
            $shop->stamp_image = $request->file('stamp_image')->store('stamps', 'public');
        }
    
        // Update other fields
        $shop->name = $request->name;
        $shop->email = $request->email;
        $shop->phone_number = $request->phone_number;
        $shop->location = $request->location;
        // $shop->business_license_number = $request->business_license_number;
        // $shop->license_expire_date = $request->license_expire_date;
        $shop->tin_number = $request->tin_number;


        // Save the updated shop
        $shop->save();
    
        // Remove existing brands and add new ones
        BrandUser::where('user_id', $id)->delete();
        foreach ($request->brands as $brand) {
            BrandUser::create([
                'brand_id' => $brand,
                'user_id' => $shop->id,
            ]);
        }
    
     return response()->json([
        'success' => true,
        'message' => 'shop updated successfully'
        
    ]);
    }
    
    
    /**
     * Remove the specified resource from storage.
     */
    public function destroyShop(string $id)
    {
        // Find the shop by ID
        $shop = User::findOrFail($id);
    
        // Delete the shop's associated brands
        BrandUser::where('user_id', $id)->delete();
    
        // Delete the shop's images if they exist
        if ($shop->license_image && Storage::exists('public/licenses/' . $shop->license_image)) {
            Storage::delete('public/licenses/' . $shop->license_image);
        }
        if ($shop->stamp_image && Storage::exists('public/stamps/' . $shop->stamp_image)) {
            Storage::delete('public/stamps/' . $shop->stamp_image);
        }
    
        // Delete the shop
        $shop->delete();
    
        // Redirect with a success message
        return response()->json([
            'success' => true,
            'message' => 'shop deleted successfully'
        ]);

   
    }
}
