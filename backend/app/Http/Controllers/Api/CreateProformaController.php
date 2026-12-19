<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Events\ProformaCreated;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\ProformaResource;
use App\Http\Resources\WithdrawalResource;
use App\Jobs\AutoSelectProformaOffers;
use App\Models\Proforma;
use App\Models\WithdrawalRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CreateProformaController extends Controller
{

    public function store(Request $request){

            // Normalize mobile payload: parts may arrive as a list of objects
            // ([{name, condition, ...}]) — transpose to the parallel-arrays
            // format (parts[name][i]) that the rules below expect.
            $partsInput = $request->input('parts');
            if (is_array($partsInput) && array_is_list($partsInput) && isset($partsInput[0]) && is_array($partsInput[0])) {
                $transposed = [];
                foreach ($partsInput as $index => $part) {
                    foreach ((array) $part as $key => $value) {
                        // Mobile sends photo_paths; the attach loop below expects photo
                        $transposed[$key === 'photo_paths' ? 'photo' : $key][$index] = $value;
                    }
                }
                $request->merge(['parts' => $transposed]);
            }

            // 🔹 Step 1 — Validate input
            try {
                $validatedData = $request->validate([
                    'number_of_proformas' => ['required', 'integer', 'min:-1', 'max:4'],
                    'etera_chereta_hours' => ['nullable', 'integer', 'in:4,8,12,24,48,72'],
                    'brand_id' => ['required', 'integer', 'exists:brands,id'],
                    'car_type' => 'required|in:ICE,EV,Hybrid,Others',

                    'model' => ['required', 'string', 'max:255'],
                    'year' => ['required', 'regex:/^(#N\/A|19\d{2}|20\d{2})$/'],
                    'customer_phone_number' => ['required', 'string'],
                    'chassis_number' => ['nullable', 'string'],
                    'license_plate_number' => ['nullable', 'string', 'max:50'],
                    'parts.condition' => ['required', 'array', 'min:1'],
                    'parts.condition.*' => ['required', 'string', 'in:New,Used'],
                    'parts.number' => ['required', 'array', 'min:1'],
                    'parts.name' => ['required', 'array', 'min:1'],
                    'parts.name.*' => ['required', 'string'],
                    'parts.number.*' => ['required', 'string'],
                    'parts.grade' => ['required', 'array', 'min:1'],
                    'parts.grade.*' => ['required', 'string'],
                    'parts.country' => ['required', 'array'],
                    'parts.country.*' => ['required', 'string'],
                    'parts.quantity' => ['required', 'array'],
                    'parts.quantity.*' => ['required', 'integer'],
                    'parts.component' => ['required', 'array', 'min:1'],
                    'parts.component.*' => ['required', 'string', 'in:Body Parts,Mechanical Parts'],
                    // ⚠️ FilePond now sends uploaded paths, not actual image files
                    'parts.photo' => ['nullable', 'array'],
                    'parts.photo.*' => ['nullable', 'array'],
                    'parts.photo.*.*' => ['nullable', 'string'],
                    'voice_note' => ['nullable', 'string'],
                ]);

                Log::info('✅ Validation passed successfully for others');
            } catch (\Illuminate\Validation\ValidationException $e) {
                Log::error('❌ Validation failed for others', [
                    'errors' => $e->errors(),
                    'input_data' => $request->except(['parts.photo', 'voice_note'])
                ]);
                return response()->json([
                'success' => false,
                'message' => 'validation failed',
                'errors' => $e->errors(),
            ], 422);
            }
            // 🔹 Step 2 — Process transaction
            try {

                DB::beginTransaction();

                $isEteraChereta = (int) $request->input('number_of_proformas') === -1;
                $eteraHours = (int) $request->input('etera_chereta_hours', 24);
                $requiredShops = $isEteraChereta ? 0 : (int) $request->input('number_of_proformas', 3);
                $timerMinutes = $isEteraChereta ? $eteraHours * 60 : null;
                $timerExpiresAt = $isEteraChereta ? now()->addMinutes($timerMinutes) : null;

                $proforma = Proforma::create([
                    'poster_id' => auth()->id(),
                    'file_number' => 'ID' .'-'. auth()->id(),
                    'car_brand_id' => $request->brand_id,
                    'car_type' => $request->input('car_type', 'ICE'),

                    'customer_name' => auth()->user()->name,
                    'customer_phone_number' => $request->customer_phone_number,
                    'chassis_number' => $request->chassis_number,
                    'license_plate_number' => $request->license_plate_number ?? '',
                    'year' => $request->year,
                    'model' => $request->model,
                    'required_number_of_shops' => $requiredShops,
                    'required_number_of_garages' => 0,
                    'timer_duration' => $timerMinutes,
                    'timer_expires_at' => $timerExpiresAt,
                ]);

                Log::info('✅ Proforma created for others', ['proforma_id' => $proforma->id]);
            
                // 🔹 Step 3 — Handle spare parts with FilePond image handling
                $partsData = $request->input('parts');

                foreach ($partsData['condition'] as $index => $condition) {
                    $part = $proforma->parts()->create([
                        'name'      => $partsData['name'][$index],
                        'number'    => $partsData['number'][$index] ?? null,
                        'grade'     => $partsData['grade'][$index] ?? null,
                        'country'   => $partsData['country'][$index] ?? null,
                        'quantity'  => $partsData['quantity'][$index] ?? 1,
                        'condition' => $condition,
                        'component' => $partsData['component'][$index] ?? null,
                    ]);

                    Log::info('✅ Proforma part created for others', [
                        'part_id' => $part->id, 
                        'index' => $index,
                        'part_number' => $part->number
                    ]);

                    // 🔹 Move temp images and attach them (FilePond async uploads)
                    if (isset($partsData['photo'][$index]) && is_array($partsData['photo'][$index])) {
                        foreach ($partsData['photo'][$index] as $photoPath) {
                            if (!empty($photoPath) && str_contains($photoPath, 'uploads/temp/')) {
                                $tempPath = $photoPath;
                                $filename = basename($tempPath);
                                $finalPath = 'uploads/part-images/' . $filename;

                                // Move the file from temp to permanent location
                                if (Storage::disk('public')->exists($tempPath)) {
                                    Storage::disk('public')->move($tempPath, $finalPath);

                                    \App\Models\PartsImage::create([
                                        'proforma_part_id' => $part->id,
                                        'image_path' => $finalPath,
                                    ]);

                                    Log::info('✅ Temp image moved and saved for others', [
                                        'from' => $tempPath,
                                        'to' => $finalPath,
                                        'proforma_part_id' => $part->id,
                                    ]);
                                } else {
                                    Log::warning('⚠️ Temp image not found for others', ['path' => $tempPath]);
                                }
                            }
                        }
                    } else {
                        Log::info('ℹ️ No images found for part in others request', ['index' => $index]);
                    }
                }

                // 🔹 Step 4 — Voice note (optional)
                if ($request->filled('voice_note')) {
                    try {
                        $base64 = $request->voice_note;
                        
                        // Extract the extension from the MIME type (handles codecs like audio/webm;codecs=opus)
                        if (preg_match('#^data:audio/([^;,]+)#i', $base64, $matches)) {
                            $extension = $matches[1]; // e.g. webm, mp3, wav
                        } else {
                            $extension = 'webm'; // default
                        }
                        
                        // Remove the entire data URI prefix including any codec specifications
                        $audioData = base64_decode(preg_replace('#^data:audio/[^;]+[^,]*,#i', '', $base64));
                        
                        if ($audioData === false) {
                            Log::error('❌ Voice note base64 decoding failed for others');
                        } else {
                            $filename = 'voice_note_' . time() . '_' . uniqid() . '.' . $extension;
                            Storage::disk('public')->put('voice_notes/' . $filename, $audioData);
                            $proforma->update(['voice_note_path' => 'voice_notes/' . $filename]);
                            Log::info('🎤 Voice note saved for others', ['filename' => $filename, 'size' => strlen($audioData)]);
                        }
                    } catch (\Exception $e) {
                        Log::error('❌ Error saving voice note for others', [
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                DB::commit();

                // 🔔 Broadcast to admin dashboard in real-time
                event(new ProformaCreated($proforma));

                // 🔹 Step 5 — Schedule Etera-Chereta AutoSelect
                if ($isEteraChereta) {
                    AutoSelectProformaOffers::dispatch($proforma->id)->delay(now()->addMinutes($timerMinutes));
                    Log::info('⏰ Etera-Chereta scheduled for others', [
                        'proforma_id' => $proforma->id,
                        'delay_minutes' => $timerMinutes
                    ]);
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Proforma created successfully.',
                ], 201);
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('Proforma creation failed for others', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Proforma request failed. Please try again.',
                ], 500);
            }
    }

    public function index(Request $request)
    {
        $user = auth()->user();

        $query = Proforma::with('brand')
            ->where('poster_id', $user->id);

        // Optional filters: ?status=pending  or  ?status=completed&verified=1
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('verified')) {
            $query->where('verified', (bool) $request->verified);
        }

        $proformas = $query->orderBy('updated_at', 'desc')->paginate(10);

        return response()->json([
            'success' => true,
            'data' => ProformaResource::collection($proformas),
            'pagination' => [
                'current_page' => $proformas->currentPage(),
                'last_page'    => $proformas->lastPage(),
                'per_page'     => $proformas->perPage(),
                'total'        => $proformas->total(),
            ],
        ]);
    }
    public function dashboard()
    {
        $user = auth()->user();

        $proformas = $user->proformas()
            ->with(['brand', 'applications'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'total_proformas' => $proformas->count(),
            'data' => ProformaResource::collection($proformas),
        ]);
    }
    public function receivedProformas()
    {
        $user = auth()->user();

        $proformas = Proforma::with('brand')
            ->where('poster_id', $user->id)
            ->whereIn('status', ['completed', 'closed'])
            ->orderBy('updated_at', 'desc')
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

    public function requestClose($id)
    {
        $user = auth()->user();
        $proforma = Proforma::where('id', $id)
            ->where('poster_id', $user->id)
            ->first();

        if (!$proforma) {
            return response()->json([
                'success' => false,
                'message' => 'Proforma not found'
            ], 404);
        }

        $applicationsCount = $proforma->applications()->count();

        if (
            $proforma->status === 'published' &&
            !$proforma->close_request &&
            $applicationsCount > 0
        ) {
            $proforma->update(['close_request' => true]);

            return response()->json([
                'success' => true,
                'message' => 'Close request submitted successfully'
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Action not allowed'
        ], 400);
    }

    /**
     * GET /api/v1/proformas/{id}
     * Proforma details with applications, prices, parts, invoice
     */
    public function show($id)
    {
        $user = auth()->user();
        $proforma = Proforma::with(['brand', 'parts', 'proformaInvoice', 'applications.prices', 'applications.applicationBy'])
            ->where('poster_id', $user->id)
            ->find($id);

        if (!$proforma) {
            return response()->json([
                'success' => false,
                'message' => 'Proforma not found'
            ], 404);
        }

        // Calculate final price per application (same logic as web)
        $allApplications = $proforma->applications->map(function ($application) {
            if ($application->from === 'shop' && $application->prices->isNotEmpty()) {
                $subtotal = $application->prices->sum('part_total');
                $discount = (float) ($application->discount ?? 0);
                $application->final_price = $subtotal - ($subtotal * $discount / 100);
            } else {
                $application->final_price = (float) ($application->amount ?? 0);
            }
            return $application;
        })->sortBy('final_price')->values();

        // Apply limits (same as web)
        $requiredShops = (int) ($proforma->required_number_of_shops ?? 0);
        $requiredGarages = (int) ($proforma->required_number_of_garages ?? 0);

        $shops = $allApplications->where('from', 'shop')->sortBy('final_price')->values();
        $garages = $allApplications->where('from', 'garage')->sortBy('final_price')->values();

        if ($requiredShops > 0) $shops = $shops->take($requiredShops);
        if ($requiredGarages > 0) $garages = $garages->take($requiredGarages);
        if ($requiredShops === 0 && $requiredGarages === 0) {
            $shops = $shops->take(5);
            $garages = $garages->take(5);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'proforma' => new ProformaResource($proforma),
                'parts'    => \App\Http\Resources\PartResource::collection($proforma->parts),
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
                // Quotes are revealed only after the admin sends results
                'shops'   => $proforma->status === 'completed' ? ApplicationResource::collection($shops) : [],
                'garages' => $proforma->status === 'completed' ? ApplicationResource::collection($garages) : [],
            ],
        ]);
    }

   
}
