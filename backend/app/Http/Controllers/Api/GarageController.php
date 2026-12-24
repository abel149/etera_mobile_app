<?php

namespace App\Http\Controllers\Api;

use App\Events\ProformaCreated;
use App\Http\Controllers\Controller;
use App\Traits\HasEmployeeManagement;
use App\Notifications\ProformaApplicationReceived;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\PartResource;
use App\Http\Resources\ProformaResource;
use App\Http\Resources\UserResource;
use App\Http\Resources\WithdrawalResource;
use App\Jobs\AutoSelectProformaOffers;
use App\Models\Inbox;
use App\Models\Proforma;
use App\Models\ProformaApplication;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GarageController extends Controller
{
    use HasEmployeeManagement;

    /** Company scope: the garage account (balance, inbox feed, billing). */
    private function getOwnerId(): int
    {
        $user = auth()->user();
        return $user->registered_by ?? $user->id;
    }

    /** Personal scope: the logged-in user's own work (owner or employee). */
    private function personalId(): int
    {
        return (int) auth()->id();
    }

    /** All account ids under this garage (owner + employees). */
    private function companyIds(): array
    {
        $ownerId = $this->getOwnerId();
        return User::where('id', $ownerId)
            ->orWhere('registered_by', $ownerId)
            ->pluck('id')
            ->all();
    }

    /** The logged-in account's own inbox rows, limited to files still open for bids. */
    private function openInbox()
    {
        return Inbox::where('user_id', $this->personalId())
            ->whereIn('proforma_id', Proforma::select('id')->whereIn('status', ['pending', 'opened', 'published']));
    }

    public function dashboard()
    {
        $ownerId = $this->getOwnerId();
        $owner   = User::find($ownerId);

        // Own applications only — employees see their own work, not the owner's
        $applications = ProformaApplication::with('proforma')
            ->where('application_by', $this->personalId())
            ->get();

        // Own inbox (owner and each employee have separate inbox rows)
        $inboxCount = $this->openInbox()->count();

        return response()->json([
            'success' => true,
            'data'    => [
                'balance'         => (float) $owner->balance,
                'inbox_count'     => $inboxCount,
                'total'           => $applications->count(),
                'pending_count'   => $applications->filter(
                    fn($a) => in_array(optional($a->proforma)->status, ['pending', 'opened', 'published'])
                )->count(),
                'closed_count'    => $applications->filter(
                    fn($a) => optional($a->proforma)->status === 'closed'
                )->count(),
                'completed_count' => $applications->filter(
                    fn($a) => optional($a->proforma)->status === 'completed'
                )->count(),
            ],
        ]);
    }

    public function myApplications()
    {
        $applications = ProformaApplication::with(['proforma.brand', 'proforma.parts'])
            ->where('application_by', $this->personalId())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $applications->map(function ($app) {
                $encrypted = (bool) $app->amount_is_encrypted;
                $proforma  = $app->proforma;

                return [
                    'application_id'      => $app->id,
                    'amount_is_encrypted' => $encrypted,
                    'amount'              => $encrypted ? null : (float) $app->amount,
                    'discount'            => (float) ($app->discount ?? 0),
                    'submitted_at'        => $app->created_at?->toIso8601String(),
                    'proforma'            => $proforma ? new ProformaResource($proforma) : null,
                    'parts_count'         => $proforma ? $proforma->parts->count() : 0,
                    'parts'               => $proforma ? PartResource::collection($proforma->parts) : [],
                ];
            }),
        ]);
    }

    /**
     * Browse: proformas open for garage bids that this garage has not bid on yet.
     * Open = published/opened, or pending but sent directly to this garage's inbox.
     */
    public function proformas()
    {
        $ownerId    = $this->personalId(); // own inbox rows (employees are separate accounts)
        $companyIds = $this->companyIds();

        $proformas = Proforma::with('brand')
            ->withCount('parts')
            ->where('required_number_of_garages', '>', 0)
            ->where(function ($q) use ($ownerId) {
                $q->whereIn('status', ['published', 'opened'])
                  ->orWhere(function ($p) use ($ownerId) {
                      $p->where('status', 'pending')
                        ->whereIn('id', DB::table('inboxes')->select('proforma_id')->where('user_id', $ownerId));
                  });
            })
            ->whereNotIn('id', ProformaApplication::select('proforma_id')->whereIn('application_by', $companyIds))
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json([
            'success'    => true,
            'data'       => $proformas->map(fn($p) => (new ProformaResource($p))->resolve() + [
                'parts_count' => $p->parts_count,
            ]),
            'pagination' => [
                'current_page' => $proformas->currentPage(),
                'last_page'    => $proformas->lastPage(),
                'per_page'     => $proformas->perPage(),
                'total'        => $proformas->total(),
            ],
        ]);
    }

    public function inbox()
    {
        $inboxItems = $this->openInbox()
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

    public function proformaDetail($id)
    {
        $proforma = Proforma::with(['brand', 'parts'])
            ->whereIn('status', ['pending', 'opened', 'published'])
            ->find($id);

        if (!$proforma) {
            return response()->json(['success' => false, 'message' => 'Proforma not found'], 404);
        }

        // Viewing never removes the inbox row; it is removed only when the garage applies.

        // Company-wide: if anyone from this garage already applied, show as applied
        $alreadyApplied = ProformaApplication::whereIn('application_by', $this->companyIds())
            ->where('proforma_id', $proforma->id)
            ->exists();

        return response()->json([
            'success'         => true,
            'already_applied' => $alreadyApplied,
            'data'            => [
                'proforma' => new ProformaResource($proforma),
                'parts'    => \App\Http\Resources\PartResource::collection($proforma->parts),
            ],
        ]);
    }

    public function applyProforma(Request $request, $id)
    {
        $user    = auth()->user();
        $ownerId = $this->getOwnerId();

        $proforma = Proforma::whereIn('status', ['pending', 'opened', 'published'])->find($id);

        if (!$proforma) {
            return response()->json(['success' => false, 'message' => 'Proforma not found or no longer accepting applications'], 404);
        }

        // Company-wide duplicate check — one bid per garage, whoever submits it
        $alreadyApplied = ProformaApplication::whereIn('application_by', $this->companyIds())
            ->where('proforma_id', $proforma->id)
            ->exists();

        if ($alreadyApplied) {
            return response()->json(['success' => false, 'message' => 'Your garage has already applied to this proforma'], 422);
        }

        // Determine whether this proforma requires encrypted submissions
        $posterRequiresEncryption = $proforma->poster
            && in_array(optional($proforma->poster)->role, ['insurance', 'insurance_agent'])
            && $proforma->poster->has_encryption;

        $isEncrypted = $request->boolean('prices_encrypted', false);

        if ($posterRequiresEncryption && !$isEncrypted) {
            return response()->json([
                'success' => false,
                'message' => 'Encrypted price submission is required for this proforma. Fetch the insurance public key first.',
            ], 422);
        }

        $owner    = User::find($ownerId);
        $fromRole = in_array($owner->role, ['shop']) ? 'shop' : 'garage';

        DB::beginTransaction();
        try {
            if ($isEncrypted) {
                // Encrypted path
                $request->validate([
                    'encrypted_amount'  => ['required', 'string'],
                    'encrypted_aes_key' => ['nullable', 'string'],
                    'encrypted_pdf'     => ['nullable', 'string'],
                    'discount'          => ['nullable', 'numeric', 'min:0', 'max:100'],
                ]);

                $discount    = (float) ($request->discount ?? 0);
                $finalAmount = 0;

                $application = ProformaApplication::create([
                    'proforma_id'         => $proforma->id,
                    'application_by'      => $this->personalId(),
                    'from'                => $fromRole,
                    'amount'              => $finalAmount,
                    'discount'            => $discount,
                    'encrypted_amount'    => $request->encrypted_amount,
                    'amount_is_encrypted' => true,
                ]);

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

            } else {
                // Plain path
                $validated = $request->validate([
                    'amount'   => ['required', 'numeric', 'min:1'],
                    'discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
                ]);

                $discount    = (float) ($validated['discount'] ?? 0);
                $finalAmount = max($validated['amount'] - ($validated['amount'] * $discount / 100), 1);

                $application = ProformaApplication::create([
                    'proforma_id'    => $proforma->id,
                    'application_by' => $this->personalId(),
                    'from'           => $fromRole,
                    'amount'         => $finalAmount,
                    'discount'       => $discount,
                ]);
            }

            // One bid per garage: the file leaves the inbox of the owner and all employees.
            DB::table('inboxes')->where('proforma_id', $proforma->id)->whereIn('user_id', $this->companyIds())->delete();

            // Notify poster of application progress (status only — no prices;
            // prices stay hidden until admin sends results).
            if ($proforma->poster && $proforma->poster->id !== $ownerId) {
                $totalRequired = (int) ($proforma->required_number_of_shops ?? 0) + (int) ($proforma->required_number_of_garages ?? 0);
                $proforma->poster->notify(
                    new ProformaApplicationReceived($proforma, $application, $user, $proforma->applications()->count(), $totalRequired)
                );
            }

            $requiredGarages = (int) ($proforma->required_number_of_garages ?? 0);
            $requiredShops   = (int) ($proforma->required_number_of_shops ?? 0);
            $isEteraChereta  = ($requiredGarages + $requiredShops) === 0;

            if (!$isEteraChereta) {
                $garageCount = $proforma->applications()->where('from', 'garage')->count();
                $shopCount   = $proforma->applications()->where('from', 'shop')->count();
                $garageMet   = $requiredGarages === 0 || $garageCount >= $requiredGarages;
                $shopMet     = $requiredShops === 0 || $shopCount >= $requiredShops;

                if ($garageMet && $shopMet && ($requiredGarages > 0 || $requiredShops > 0)) {
                    $proforma->update(['status' => 'closed']);
                    $proforma->inboxes()->delete();

                    // Poster is notified when the admin sends results (send-to-owner),
                    // not on auto-close.
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Price quote submitted successfully.',
                'data'    => [
                    'application_id'      => $application->id,
                    'amount'              => $isEncrypted ? null : (float) $application->amount,
                    'amount_is_encrypted' => $isEncrypted,
                    'discount'            => (float) $application->discount,
                    'proforma_status'     => $proforma->fresh()->status,
                ],
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Garage apply proforma failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Failed to submit quote. Please try again.'], 500);
        }
    }

    public function myFiles()
    {
        $proformas = Proforma::with('brand')
            ->where('poster_id', $this->personalId())
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => ProformaResource::collection($proformas),
        ]);
    }

    public function createProforma(Request $request)
    {
        $validated = $request->validate([
            'number_of_proformas'   => ['required', 'integer', 'min:-1', 'max:4'],
            'etera_chereta_hours'   => ['nullable', 'integer', 'in:4,8,12,24,48,72'],
            'brand_id'              => ['required', 'integer', 'exists:brands,id'],
            'car_type'              => ['required', 'in:ICE,EV,Hybrid,Others'],
            'model'                 => ['required', 'string', 'max:255'],
            'year'                  => ['required', 'regex:/^(#N\/A|19\d{2}|20\d{2})$/'],
            'customer_phone_number' => ['required', 'string'],
            'chassis_number'        => ['nullable', 'string'],
            'parts'                 => ['required', 'array', 'min:1'],
            'parts.*.number'        => ['required', 'string'],
            'parts.*.name'          => ['required', 'string'],
            'parts.*.component'     => ['required', 'string', 'in:Body Parts,Mechanical Parts'],
            'parts.*.condition'     => ['required', 'string', 'in:New,Used,Refurbished'],
            'parts.*.grade'         => ['required', 'string'],
            'parts.*.country'       => ['required', 'string'],
            'parts.*.quantity'      => ['required', 'integer', 'min:1'],
            'parts.*.photo_paths'   => ['nullable', 'array'],
            'parts.*.photo_paths.*' => ['nullable', 'string'],
            'voice_note'            => ['nullable', 'string'],
        ]);

        $personalId = $this->personalId();
        $owner      = auth()->user();

        DB::beginTransaction();
        try {
            $isEteraChereta = (int) $validated['number_of_proformas'] === -1;
            $eteraHours     = (int) ($validated['etera_chereta_hours'] ?? 24);
            $requiredShops  = $isEteraChereta ? 0 : (int) $validated['number_of_proformas'];
            $timerMinutes   = $isEteraChereta ? $eteraHours * 60 : null;
            $timerExpiresAt = $isEteraChereta ? now()->addMinutes($timerMinutes) : null;

            $proforma = Proforma::create([
                'poster_id'                  => $personalId,
                'file_number'                => 'GR' .'-'. $personalId,
                'car_brand_id'               => $validated['brand_id'],
                'car_type'                   => $validated['car_type'],
                'customer_name'              => $owner->name,
                'customer_phone_number'      => $validated['customer_phone_number'],
                'chassis_number'             => $validated['chassis_number'] ?? null,
                'year'                       => $validated['year'],
                'model'                      => $validated['model'],
                'required_number_of_shops'   => $requiredShops,
                'required_number_of_garages' => 0,
                'timer_duration'             => $timerMinutes,
                'timer_expires_at'           => $timerExpiresAt,
            ]);

            foreach ($validated['parts'] as $partData) {
                $part = $proforma->parts()->create([
                    'name'      => $partData['name'],
                    'number'    => $partData['number'],
                    'grade'     => $partData['grade'],
                    'country'   => $partData['country'],
                    'quantity'  => $partData['quantity'],
                    'condition' => $partData['condition'],
                    'component' => $partData['component'],
                ]);

                foreach ($partData['photo_paths'] ?? [] as $photoPath) {
                    if (!empty($photoPath) && str_contains($photoPath, 'uploads/temp/')) {
                        $finalPath = 'uploads/part-images/' . basename($photoPath);
                        if (Storage::disk('public')->exists($photoPath)) {
                            Storage::disk('public')->move($photoPath, $finalPath);
                            \App\Models\PartsImage::create([
                                'proforma_part_id' => $part->id,
                                'image_path'       => $finalPath,
                            ]);
                        }
                    }
                }
            }

            if (!empty($validated['voice_note'])) {
                $base64 = $validated['voice_note'];
                preg_match('#^data:audio/([^;,]+)#i', $base64, $matches);
                $extension = $matches[1] ?? 'webm';
                $audioData = base64_decode(preg_replace('#^data:audio/[^;]+[^,]*,#i', '', $base64));

                if ($audioData !== false) {
                    $filename = 'voice_note_' . time() . '_' . uniqid() . '.' . $extension;
                    Storage::disk('public')->put('voice_notes/' . $filename, $audioData);
                    $proforma->update(['voice_note_path' => 'voice_notes/' . $filename]);
                }
            }

            DB::commit();

            event(new ProformaCreated($proforma));

            if ($isEteraChereta) {
                AutoSelectProformaOffers::dispatch($proforma->id)->delay(now()->addMinutes($timerMinutes));
            }

            return response()->json([
                'success' => true,
                'message' => 'Proforma created successfully',
                'data'    => new ProformaResource($proforma->load('brand')),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Garage create proforma failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Failed to create proforma. Please try again.'], 500);
        }
    }

    public function requestClose($id)
    {
        $proforma = Proforma::where('id', $id)->where('poster_id', $this->personalId())->first();

        if (!$proforma) {
            return response()->json(['success' => false, 'message' => 'Proforma not found'], 404);
        }

        if ($proforma->close_request) {
            return response()->json(['success' => false, 'message' => 'Close request already submitted'], 422);
        }

        $proforma->update(['close_request' => true]);

        return response()->json(['success' => true, 'message' => 'Close request submitted successfully']);
    }

    public function receivedProformas()
    {
        $proformas = Proforma::with('brand')
            ->where('poster_id', $this->personalId())
            ->where('status', 'completed')
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return response()->json([
            'success'    => true,
            'data'       => ProformaResource::collection($proformas),
            'pagination' => [
                'current_page' => $proformas->currentPage(),
                'last_page'    => $proformas->lastPage(),
                'per_page'     => $proformas->perPage(),
                'total'        => $proformas->total(),
            ],
        ]);
    }

    public function balance()
    {
        $owner = User::find($this->getOwnerId());

        return response()->json([
            'success' => true,
            'data'    => [
                'balance'             => (float) $owner->balance,
                'withdrawal_requests' => WithdrawalResource::collection(
                    $owner->withdrawalRequests()->orderBy('created_at', 'desc')->get()
                ),
            ],
        ]);
    }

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
            'message' => 'Withdrawal request submitted',
            'data'    => new WithdrawalResource($withdrawal),
        ], 201);
    }

    // Employee management (listEmployees / createEmployee / deleteEmployee)
    // provided by HasEmployeeManagement trait

    public function showMyFile($id)
    {
        $ownerId  = $this->getOwnerId();
        $proforma = Proforma::with([
            'brand',
            'parts',
            'proformaInvoice',
            'applications.prices',
            'applications.applicationBy',
        ])->where('poster_id', $ownerId)->find($id);

        if (!$proforma) {
            return response()->json(['success' => false, 'message' => 'Proforma not found'], 404);
        }

        $allApplications = $proforma->applications->map(function ($app) {
            $subtotal         = $app->prices->sum('part_total');
            $discount         = (float) ($app->discount ?? 0);
            $app->final_price = $subtotal > 0
                ? $subtotal - ($subtotal * $discount / 100)
                : (float) ($app->amount ?? 0);
            return $app;
        });

        $requiredShops   = (int) ($proforma->required_number_of_shops ?? 0);
        $requiredGarages = (int) ($proforma->required_number_of_garages ?? 0);

        $shops   = $allApplications->where('from', 'shop')->sortBy('final_price')->values();
        $garages = $allApplications->where('from', 'garage')->sortBy('final_price')->values();

        if ($requiredShops > 0)   $shops   = $shops->take($requiredShops);
        if ($requiredGarages > 0) $garages = $garages->take($requiredGarages);
        if ($requiredShops === 0 && $requiredGarages === 0) {
            $shops   = $shops->take(5);
            $garages = $garages->take(5);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'proforma' => new ProformaResource($proforma),
                'parts'    => PartResource::collection($proforma->parts),
                'invoice'  => $proforma->proformaInvoice ? [
                    'sku'          => $proforma->proformaInvoice->sku,
                    'type'         => $proforma->proformaInvoice->type,
                    'subtotal'     => round((float) $proforma->proformaInvoice->total_amount / 1.15, 2),
                    'vat_amount'   => round((float) $proforma->proformaInvoice->vat_amount, 2),
                    'total_amount' => (float) $proforma->proformaInvoice->total_amount,
                    'is_paid'      => (bool) $proforma->proformaInvoice->is_paid,
                    'created_at'   => $proforma->proformaInvoice->created_at?->toDateTimeString(),
                    'url'          => url('/transaction/' . $proforma->proformaInvoice->sku),
                ] : null,
                'shops'   => ApplicationResource::collection($shops),
                'garages' => ApplicationResource::collection($garages),
            ],
        ]);
    }





    // garage management from the admin side
    /**
     * Store a newly created resource in garage.
     */
  public function createGarage(Request $request)
{
    // Validate the input
    $request->validate([
        'name' => 'required',
        'email' => 'nullable|email|unique:users,email',
        'phone_number' => 'required|unique:users,phone_number',
        'location' => 'required',
        'password' => 'nullable|min:6|confirmed', // password can be null
        'tin_number' => 'required|unique:users,tin_number',
        'license_image' => 'required|file|image',
        'stamp_image' => 'required|file|image',
    ]);

    // Use provided password or generate a secure random one
    $plainPassword = $request->filled('password') ? $request->password : Str::random(10);

    // Store the images
    $licenseImagePath = $request->file('license_image')->store('public/licenses');
    $stampImagePath = $request->file('stamp_image')->store('public/stamps');

    // Create a new user with the additional fields
    $user = User::create([
        'name' => $request->name,
        'email' => $request->email,
        'phone_number' => $request->phone_number,
        'password' => Hash::make($plainPassword),
        'role' => 'garage',  // Set role to garage
        'location' => $request->location,
        'tin_number' => $request->tin_number,
        'registered_by' => auth()->user()->id,
        'license_image' => $licenseImagePath,
        'stamp_image' => $stampImagePath,
    ]);

    return response()->json([
        'success' => true,
        'message' => 'Garage created successfully.',
        'data'    => [
            'user'          => $user,
            'temp_password' => $request->filled('password') ? null : $plainPassword,
        ],
    ]);
}



    

    // Other methods remain unchanged (index, show, edit, etc.)
    public function editGarage($id)
    {
        // Check if the authenticated user is an admin or marketer
        if (!Auth::check() || !in_array(Auth::user()->role, ['admin', 'marketer'])) {
            return redirect()->back()->with('error', 'Unauthorized access');
        }
    
        // Find the garage by ID
        $garage = User::findOrFail($id);
    
        // Return different views based on the user role
        return response()->json([
        'success'=> true,
        'data'=> [
            'garage' =>$garage
        ]
       ]);
    }

    public function update(Request $request, $id)
{
    $request->validate([
        'name' => 'required|string|max:255',
        'phone_number' => 'required|string|max:255',
        'tin_number' => 'required|string|max:255',
        'location' => 'required|string|max:255',
        'business_license_number' => 'nullable|string|max:255',
        'license_expire_date' => 'nullable|date',
        'email' => 'nullable|email|max:255',
        'license_image' => 'nullable|file|image',
        'stamp_image' => 'nullable|file|image',
    ]);

    $garage = User::findOrFail($id);

    $data = $request->only([
        'name', 'phone_number', 'tin_number', 'location',
        'business_license_number', 'license_expire_date', 'email'
    ]);

    // Handle license image upload
    if ($request->hasFile('license_image')) {
        $licenseImagePath = $request->file('license_image')->store('public/licenses');
        $data['license_image'] = $licenseImagePath;
    }

    // Handle stamp image upload
    if ($request->hasFile('stamp_image')) {
        $stampImagePath = $request->file('stamp_image')->store('public/stamps');
        $data['stamp_image'] = $stampImagePath;
    }

    $garage->update($data);

     return response()->json([
    'success'=> true,
    'message' => 'successfully updated',
   
   ]);
}



    public function destroy($id)
    {
        $garage = User::findOrFail($id); // Get the insurance by ID
        $garage->delete(); // Delete the insurance record

         return response()->json([
        'success'=> true,
        'message' => 'successfully deleted',
        
    ]);
    }








}