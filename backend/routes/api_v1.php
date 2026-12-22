<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BusinessOwnerController;
use App\Http\Controllers\Api\CreateProformaController;
use App\Http\Controllers\Api\RegisterController;
use App\Http\Controllers\Api\GarageController;
use App\Http\Controllers\Api\InsuranceController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\MarketerController;
use App\Http\Controllers\Api\UserReviewController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\AdminAnalyticsController;
use App\Http\Controllers\Api\AdminMobileController;
use App\Http\Controllers\Api\UserBalanceController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminSettingsController;
use App\Http\Controllers\Api\EncryptionController;
use Illuminate\Http\Request;
/*
|--------------------------------------------------------------------------
| ETERA Mobile API v1 Routes
|--------------------------------------------------------------------------
|
| Base URL : {APP_URL}/api/v1
|
| PUBLIC (no token)
|   POST   /api/v1/auth/login
|   GET    /api/v1/brands
|   GET    /api/v1/parts
|   POST   /api/v1/register
|   POST   /api/v1/register/individual
|   POST   /api/v1/register/business-owner
|   POST   /api/v1/register/garage-shop
|
| PROTECTED (Authorization: Bearer {token})
|   POST   /api/v1/auth/logout
|   GET    /api/v1/auth/me
|   GET    /api/v1/dashboard
|   POST   /api/v1/create-file
|   GET    /api/v1/proformas
|   GET    /api/v1/proformas/{id}
|   POST   /api/v1/proformas/{id}/request-close
|   GET    /api/v1/profile
|   PUT    /api/v1/profile
|   GET    /api/v1/balance
|   POST   /api/v1/withdraw
|   POST   /api/v1/upload/temp
|   DELETE /api/v1/upload/temp
|
*/

// -----------------------------------------------------------------------
// Public: Auth
// -----------------------------------------------------------------------
Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1'); // 5 attempts per minute
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
    ->middleware('throttle:3,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:5,1');

// -----------------------------------------------------------------------
// Public: Helpers (cacheable dropdowns)
// -----------------------------------------------------------------------
Route::get('/brands', function () {
    return response()->json([
        'success' => true,
        'data'    => \App\Models\Brand::orderBy('name')->get(['id', 'name']),
    ]);
});

Route::get('/parts', function () {
    return response()->json([
        'success' => true,
        'data'    => \App\Models\CarPart::orderBy('name')->get(['id', 'name']),
    ]);
});

// -----------------------------------------------------------------------
// Public: Registration (rate-limited)
// -----------------------------------------------------------------------
Route::middleware('throttle:10,1')->group(function () {
    Route::post('/register/others', [RegisterController::class, 'storeOthers']);
    Route::post('/register/business-owner', [RegisterController::class, 'storeBusinessOwner']);
    Route::post('/register/garage-shop',    [RegisterController::class, 'storeGarageSparepart']);
});

// -----------------------------------------------------------------------
// Protected: Shared — all authenticated users (any role)
// -----------------------------------------------------------------------
Route::middleware('auth:sanctum')->group(function () {

    Route::post('/auth/logout',  [AuthController::class, 'logout']);
    Route::get('/profile',       [AuthController::class, 'profile']);
    Route::put('/profile',       [AuthController::class, 'updateProfile']);

    // FCM device token registration
    Route::post('/device-token', [AuthController::class, 'registerDeviceToken']);

    // Push notifications
    Route::get('/notifications',       [AuthController::class, 'notifications']);
    Route::put('/notifications/read',  [AuthController::class, 'markNotificationsRead']);

    // Temp file upload (requires auth)
    Route::post('/upload/temp',   [\App\Http\Controllers\File\TemporaryFileController::class, 'store']);
    Route::delete('/upload/temp', [\App\Http\Controllers\File\TemporaryFileController::class, 'destroy']);

    Route::get('/users/{userId}/stamp', function ($userId) {
        $requester = auth()->user();
        // Only the user themselves or admin/superadmin may view stamps
        if ((int) $requester->id !== (int) $userId
            && !in_array($requester->role, ['admin', 'superadmin'])) {
            abort(403, 'Unauthorized');
        }

        $user = \App\Models\User::find($userId);
        if (!$user || !$user->stamp_image) {
            abort(404);
        }

        $path = ltrim(preg_replace('#^public/#', '', $user->stamp_image), '/');
        if (!\Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
            abort(404);
        }

        $rawBytes = \Illuminate\Support\Facades\Storage::disk('public')->get($path);
        $mime = \Illuminate\Support\Facades\Storage::disk('public')->mimeType($path) ?: 'application/octet-stream';
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $gdImage = false;

        if (($mime === 'image/avif' || $extension === 'avif') && function_exists('imagecreatefromavif')) {
            $tmp = tempnam(sys_get_temp_dir(), 'stamp_avif_');
            file_put_contents($tmp, $rawBytes);
            $gdImage = @imagecreatefromavif($tmp);
            @unlink($tmp);
        }

        if ($gdImage === false && ($mime === 'image/webp' || $extension === 'webp') && function_exists('imagecreatefromwebp')) {
            $tmp = tempnam(sys_get_temp_dir(), 'stamp_webp_');
            file_put_contents($tmp, $rawBytes);
            $gdImage = @imagecreatefromwebp($tmp);
            @unlink($tmp);
        }

        if ($gdImage === false && function_exists('imagecreatefromstring')) {
            $gdImage = @imagecreatefromstring($rawBytes);
        }

        if ($gdImage !== false) {
            ob_start();
            imagealphablending($gdImage, true);
            imagesavealpha($gdImage, true);
            imagepng($gdImage);
            $png = ob_get_clean();
            imagedestroy($gdImage);

            return response($png, 200)
                ->header('Content-Type', 'image/png')
                ->header('X-Stamp-Conversion', 'gd-png')
                ->header('X-Original-Content-Type', $mime)
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        if (extension_loaded('imagick')) {
            try {
                $im = new \Imagick();
                $im->readImageBlob($rawBytes);
                $im->setImageFormat('png');
                $png = $im->getImageBlob();
                $im->destroy();

                return response($png, 200)
                    ->header('Content-Type', 'image/png')
                    ->header('X-Stamp-Conversion', 'imagick-png')
                    ->header('X-Original-Content-Type', $mime)
                    ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Stamp conversion failed', [
                    'user_id' => $user->id,
                    'path' => $path,
                    'mime' => $mime,
                    'extension' => $extension,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response($rawBytes, 200)
            ->header('Content-Type', $mime)
            ->header('X-Stamp-Conversion', 'failed')
            ->header('X-Original-Content-Type', $mime)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    });

    // Send SMS notification via Afromessage (rate-limited, admin/superadmin only)
    Route::post('/send-sms', [\App\Http\Controllers\MessagingNotification::class, 'sendNotification'])
        ->middleware('throttle:5,1');

    // -----------------------------------------------------------------------
    // Encryption — shared (any authenticated role)
    // GET /api/v1/proforma/{proforma}/public-key
    //   Shop / garage calls this before submitting a price to get the insurance's
    //   RSA public key so they can encrypt the amount client-side.
    // -----------------------------------------------------------------------
    Route::get('/proforma/{proforma}/public-key', [EncryptionController::class, 'getPublicKey']);

});

// -----------------------------------------------------------------------
// Protected: Others routes  (role: others)
// All prefixed /api/v1/others/...
// -----------------------------------------------------------------------
Route::middleware(['auth:sanctum', 'role:individual'])->prefix('others')->group(function () {

    // Dashboard & Proformas
    Route::get('/dashboard',                          [CreateProformaController::class, 'dashboard']);
    Route::post('/create-file',                       [CreateProformaController::class, 'store']);
    Route::get('/proformas',                          [CreateProformaController::class, 'index']);
    Route::get('/proformas/{id}',                     [CreateProformaController::class, 'show']);
    Route::post('/proformas/{id}/request-close',      [CreateProformaController::class, 'requestClose']);
    Route::get('/received-proformas',                 [CreateProformaController::class, 'receivedProformas']);

});

// -----------------------------------------------------------------------
// Protected: Business Owner routes  (role: business_owner)
// All prefixed /api/v1/business-owner/...
// -----------------------------------------------------------------------
Route::middleware(['auth:sanctum', 'role:business_owner,employee'])->prefix('business-owner')->group(function () {

    // Dashboard
    Route::get('/dashboard',                          [BusinessOwnerController::class, 'dashboard']);

    // Proformas
    Route::post('/create-file',                       [BusinessOwnerController::class, 'createProforma']);
    Route::get('/proformas',                          [BusinessOwnerController::class, 'index']);
    Route::get('/proformas/{id}',                     [BusinessOwnerController::class, 'show']);
    Route::post('/proformas/{id}/request-close',      [BusinessOwnerController::class, 'requestClose']);
    Route::get('/received-proformas',                 [BusinessOwnerController::class, 'receivedProformas']);

    // Main account only: employee management + billing
    Route::middleware('not.employee')->group(function () {
        Route::get('/employees',                      [BusinessOwnerController::class, 'listEmployees']);
        Route::post('/employees',                     [BusinessOwnerController::class, 'createEmployee']);
        Route::delete('/employees/{id}',              [BusinessOwnerController::class, 'deleteEmployee']);

        Route::get('/billing',                        [BillingController::class, 'overview']);
        Route::put('/billing/plan',                   [BillingController::class, 'updatePlan']);
        Route::get('/billing/statements',             [BillingController::class, 'statements']);
        Route::get('/billing/statements/{sku}',       [BillingController::class, 'statementDetail']);
        Route::get('/billing/invoices',               [BillingController::class, 'invoices']);
    });

});

// -----------------------------------------------------------------------
// Protected: Garage routes  (role: garage)
// All prefixed /api/v1/garage/...
// -----------------------------------------------------------------------
Route::middleware(['auth:sanctum', 'role:garage,employee'])->prefix('garage')->group(function () {

    // Dashboard & Inbox
    Route::get('/dashboard',                          [GarageController::class, 'dashboard']);
    Route::get('/inbox',                              [GarageController::class, 'inbox']);

    // Applications (proformas garage bids on)
    Route::get('/my-applications',                    [GarageController::class, 'myApplications']);
    Route::get('/proformas/{id}',                     [GarageController::class, 'proformaDetail']);
    Route::post('/proformas/{id}/apply',              [GarageController::class, 'applyProforma']);

    // Files (proformas garage created)
    Route::get('/my-files',                           [GarageController::class, 'myFiles']);
    Route::get('/my-files/{id}',                      [GarageController::class, 'showMyFile']);
    Route::post('/create-file',                       [GarageController::class, 'createProforma']);
    Route::post('/proformas/{id}/request-close',      [GarageController::class, 'requestClose']);
    Route::get('/received-proformas',                 [GarageController::class, 'receivedProformas']);

    // Balance & Withdrawals
    Route::get('/balance', [UserBalanceController::class, 'index']);

    // Owner-only: employee management + billing (employees cannot access)
    Route::middleware('not.employee')->group(function () {
        Route::get('/employees',                          [GarageController::class, 'listEmployees']);
        Route::post('/employees',                         [GarageController::class, 'createEmployee']);
        Route::delete('/employees/{id}',                  [GarageController::class, 'deleteEmployee']);

        Route::get('/billing',                            [BillingController::class, 'overview']);
        Route::put('/billing/plan',                       [BillingController::class, 'updatePlan']);
        Route::get('/billing/statements',                 [BillingController::class, 'statements']);
        Route::get('/billing/statements/{sku}',           [BillingController::class, 'statementDetail']);
        Route::get('/billing/invoices',                   [BillingController::class, 'invoices']);
    });

});


// -----------------------------------------------------------------------
// Protected: insurance routes  (role: insurance)
// All prefixed /api/v1/insurance/...
// -----------------------------------------------------------------------

Route::middleware(['auth:sanctum', 'role:insurance,employee'])->prefix('insurance')->group(function () {
    Route::get('/dashboard',                         [InsuranceController::class, 'dashboard']);
    Route::get('/proformas',                         [InsuranceController::class, 'index']);
    Route::post('/create-file',                      [InsuranceController::class, 'store']);
    Route::get('/proformas/{id}',                    [InsuranceController::class, 'show']);
    Route::post('/proformas/{id}/request-close',     [InsuranceController::class, 'requestClose']);
    Route::get('/received-proformas',                [InsuranceController::class, 'receivedProformas']);
    Route::get('/balance',                           [InsuranceController::class, 'balance']);

    // Owner-only: partners, billing, employees, encryption (employees cannot access)
    Route::middleware('not.employee')->group(function () {
        Route::get('/partners',                          [InsuranceController::class, 'listPartners']);
        Route::get('/partners/available',                [InsuranceController::class, 'availablePartners']);
        Route::post('/partners',                         [InsuranceController::class, 'addPartner']);
        Route::delete('/partners/{id}',                  [InsuranceController::class, 'removePartner']);

        // Billing
        Route::get('/billing',                            [BillingController::class, 'overview']);
        Route::put('/billing/plan',                       [BillingController::class, 'updatePlan']);
        Route::get('/billing/statements',                 [BillingController::class, 'statements']);
        Route::get('/billing/statements/{sku}',           [BillingController::class, 'statementDetail']);
        Route::get('/billing/invoices',                   [BillingController::class, 'invoices']);

        // Employee management
        Route::get('/employees',                          [InsuranceController::class, 'listEmployees']);
        Route::post('/employees',                         [InsuranceController::class, 'createEmployee']);
        Route::delete('/employees/{id}',                  [InsuranceController::class, 'deleteEmployee']);

        // E2E Encryption management (owner only)
        Route::prefix('encryption')->group(function () {
            Route::get('/status',       [EncryptionController::class, 'status']);
            Route::post('/setup',       [EncryptionController::class, 'saveKeys']);
            Route::get('/private-key',  [EncryptionController::class, 'privateKey']);
            Route::post('/change-pin',  [EncryptionController::class, 'changePin']);
            Route::get('/recovery-key', [EncryptionController::class, 'recoveryKey']);
        });

        Route::get('/application/{application}/encrypted-file', [EncryptionController::class, 'encryptedFile']);
    });

});

// -----------------------------------------------------------------------
// Protected: Spare Part Shop routes  (role: shop + their employees)
// All prefixed /api/v1/shop/...
// -----------------------------------------------------------------------
Route::middleware(['auth:sanctum', 'role:shop,employee'])->prefix('shop')->group(function () {

    // Dashboard & Inbox
    Route::get('/dashboard',                          [ShopController::class, 'dashboard']);
    Route::get('/inbox',                              [ShopController::class, 'inbox']);

    // Proforma listing & applying (shop bids on proformas)
    Route::get('/proformas',                          [ShopController::class, 'proformas']);
    Route::get('/proformas/{id}',                     [ShopController::class, 'proformaDetail']);
    Route::post('/proformas/{id}/apply',              [ShopController::class, 'applyProforma']);

    // My submitted applications
    Route::get('/my-applications',                    [ShopController::class, 'myApplications']);

    // Balance & Withdrawals
    Route::get('/balance', [UserBalanceController::class, 'index']);

    // Owner-only: employee management (employees cannot access)
    Route::middleware('not.employee')->group(function () {
        Route::get('/employees',                          [ShopController::class, 'listEmployees']);
        Route::post('/employees',                         [ShopController::class, 'createEmployee']);
        Route::delete('/employees/{id}',                  [ShopController::class, 'deleteEmployee']);
    });

});

// -----------------------------------------------------------------------
// Protected: Admin Mobile routes  (role: admin + superadmin)
// All prefixed /api/v1/admin-mobile/...
// -----------------------------------------------------------------------
Route::middleware(['auth:sanctum', 'role:admin,superadmin'])->prefix('admin-mobile')->group(function () {

    Route::get('/dashboard',                          [AdminMobileController::class, 'dashboard']);

    // Billing statements (monthly/weekly plans)
    Route::get('/billing/statements',                 [BillingController::class, 'adminStatements']);
    Route::get('/billing/statements/{sku}',           [BillingController::class, 'adminStatementDetail']);
    Route::post('/billing/statements/{sku}/pay',      [BillingController::class, 'adminPayStatement']);

    // Proforma management
    Route::get('/proformas',                          [AdminMobileController::class, 'proformas']);
    Route::get('/proformas/{id}',                     [AdminMobileController::class, 'showProforma']);
    Route::post('/proformas/{id}/float',              [AdminMobileController::class, 'floatProforma']);
    Route::post('/proformas/{id}/close',              [AdminMobileController::class, 'closeProforma']);
    Route::post('/proformas/{id}/reject',             [AdminMobileController::class, 'rejectProforma']);
    Route::post('/proformas/{id}/inbox-shops',        [AdminMobileController::class, 'inboxShops']);
    Route::post('/proformas/{id}/inbox-garages',      [AdminMobileController::class, 'inboxGarages']);
    Route::post('/proformas/{id}/send-to-owner',      [AdminMobileController::class, 'sendToOwner']);
 
    // User approvals
    Route::get('/approvals',                          [AdminMobileController::class, 'pendingApprovals']);
    Route::put('/approvals/{id}/approve',             [AdminMobileController::class, 'approveUser']);
    Route::put('/approvals/{id}/reject',              [AdminMobileController::class, 'rejectUser']);

    // Admin management (superadmin only — controller enforces internally)
    Route::get('/admins',                             [AdminMobileController::class, 'admins']);
    Route::post('/admins',                            [AdminMobileController::class, 'createAdmin']);
    Route::delete('/admins/{id}',                     [AdminMobileController::class, 'deleteAdmin']);

    // User management (superadmin only — controller enforces internally)
    Route::get('/users',                              [AdminMobileController::class, 'allUsers']);
    Route::delete('/users/{id}',                      [AdminMobileController::class, 'deleteUser']);

});

Route::middleware(['auth:sanctum', 'role:superadmin'])->prefix('admin')->group(function () {
   Route::get('/dashboard', [AdminController::class, 'dashboard']);
   
   //user managment
   Route::get('/user-approval', [AdminController::class, 'userApprovals']);
   Route::put('/user-approval/{id}', [AdminController::class, 'approveUser']);
   Route::delete('/user-approval/{id}', [AdminController::class, 'revokeUser']);
   Route::get('/user/{id}', [AdminController::class, 'viewUser']);
   Route::delete('/user/{id}', [AdminController::class, 'deleteUser']);

   //others proforma
   Route::get('/others-proforma', [AdminController::class, 'othersProforma']);
   Route::get('/proforma-details/{id}', [AdminController::class, 'proformaDetails']);
   Route::Post('/float/{id}', [AdminController::class, 'float']);
   Route::post('/close/{id}', [AdminController::class, 'closeProforma']);
   Route::get('/proforma-status', [AdminController::class, 'proformaStatus']);

   //notifications
   Route::get('/notifications', [AdminController::class, 'notifications']);
   Route::put('/mark-as-read', [AdminController::class, 'markAsRead']);

   //admin management
   Route::get('/admins', [AdminController::class, 'admins']);
   Route::post('/admins', [AdminController::class, 'createAdmin']);
   Route::put('/admins/{id}', [AdminController::class, 'updateAdmin']);
   Route::delete('/admins/{id}', [AdminController::class, 'deleteAdmin']);

   //Insurance managment
   Route::get('/insurances', [AdminController::class, 'insurances']);
   Route::post('/add-insurance', [InsuranceController::class,'createInsurance']);
   Route::put('/edit-insurance/{id}', [InsuranceController::class,'updateInsurance']);
   Route::delete('/delete-insurance/{id}', [InsuranceController::class,'destroyInsurance']);

   //shop managment
   Route::get('/spare-parts', [AdminController::class, 'spareparts']);
   Route::post('/add-shop', [ShopController::class, 'createShop']);
   Route::put('/edit-shop/{id}', [ShopController::class, 'updateShop']);
   Route::get('/edit-shop/{id}', [ShopController::class, 'editShop']);
   Route::delete('/delete-shop/{id}', [ShopController::class, 'destroyShop']);
    
   //operator managment 
   Route::get('/operators', [AdminController::class, 'listOperators']);
   Route::post('/assign-manager/{operator}', [AdminController::class, 'assignOperatorToManager']);
   Route::post('/set-quota/{operator}',      [AdminController::class, 'setOperatorQuota']);
   Route::post('/set-commission/{operator}', [AdminController::class, 'setOperatorCommission']);
   Route::get('/commissions', [AdminController::class, 'viewAllCommissions']);

   //garage managment
    Route::get('/garages', [AdminController::class, 'garages']);
    Route::post('/add-garage', [GarageController::class, 'createGarage']);
    Route::put('/edit-garage/{id}', [GarageController::class, 'update']);
    Route::get('/edit-garage/{id}', [GarageController::class, 'editGarage']);
    Route::delete('/delete-garage/{id}', [GarageController::class, 'destroy']);
    
   //marketers managment
    Route::get('/marketers', [AdminController::class, 'marketers']);
    Route::post('/add-marketer', [MarketerController::class, 'createMarketer']);
    Route::put('/edit-marketer/{id}', [MarketerController::class, 'updateMarketer']);
    Route::get('/edit-marketer/{id}', [MarketerController::class, 'editMarketer']);
    Route::delete('/delete-marketer/{id}', [MarketerController::class, 'destroyMarketer']);
    
    // view Rating
    Route::get('/ratings', [UserReviewController::class, 'index']);
   

    //Brands view and create
    Route::get('/brands', function () {
        $brands = \App\Models\Brand::orderBy('name', 'asc')->get();  // Order by 'name' in ascending order

        return response()->json([
        'success' => true, 
            'data'=>[
                'brands' => $brands,
            ]
        ]);
    });
    Route::post('/brands', function (Request $request) {
        $request->validate([
                'name' => 'required|unique:brands,name',
            ]);

            $brands = \App\Models\Brand::create([
                'name' => $request->name,
            ]);

            $brands->save();\App\Models\Brand::orderBy('name', 'asc')->get();  // Order by 'name' in ascending order

        return response()->json([
            'success' => true, 
            'message'=> 'brand successfuly created'
        ]);
    });

    //transaction
    Route::get('/transactions', [TransactionController::class, 'index']);
        
    
    //Analytics
    Route::get('/admin/analytics', [AdminAnalyticsController::class, 'index']);
    Route::post('/admin/analytics/mark-paid/{userId}', [AdminAnalyticsController::class, 'markPaid']);
    Route::post('/admin/analytics/receieve/{userId}', [AdminAnalyticsController::class, 'receivePayment']);
    // exportData endpoint removed — method does not exist on AdminAnalyticsController
    
    
    //settings
     // Admin Settings (Cost + Commission)
    Route::get('/admin/settings', [AdminSettingsController::class, 'index']);
    // Cost
    Route::post('/admin/settings/costs', [AdminSettingsController::class, 'storeCost']);
    Route::delete('/admin/settings/costs/{cost}', [AdminSettingsController::class, 'destroyCost']);
    // Commission
    Route::post('/admin/settings/commissions', [AdminSettingsController::class, 'storeCommission']);
    // Email Toggle (AJAX)
    Route::post('/admin/settings/email-toggle', [AdminSettingsController::class, 'toggleEmail']);
});
