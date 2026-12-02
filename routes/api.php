<?php

use App\Http\Controllers\Api\V1\Admin\AccountController as AdminAccountController;
use App\Http\Controllers\Api\V1\Admin\AdminAuthController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Api\V1\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\StoreApplicationController as AdminStoreApplicationController;
use App\Http\Controllers\Api\V1\Admin\StoreController as AdminStoreController;
use App\Http\Controllers\Api\V1\Admin\ModerationController;
use App\Http\Controllers\Api\V1\Admin\SubscriptionPlanController;
use App\Http\Controllers\Api\V1\Admin\SupportTicketAdminController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\GoogleAuthController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CatalogInteractionController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\FileUploadController;
use App\Http\Controllers\Api\V1\CustomerJobOrderController;
use App\Http\Controllers\Api\V1\JobOrderController;
use App\Http\Controllers\Api\V1\OrderPaymentController;
use App\Http\Controllers\Api\V1\JobOrderRosterController;
use App\Http\Controllers\Api\V1\JobOrderTrackingController;
use App\Http\Controllers\Api\V1\MapLinkController;
use App\Http\Controllers\Api\V1\MeasurementController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderFlowController;
use App\Http\Controllers\Api\V1\OrderDeliveryController;
use App\Http\Controllers\Api\V1\OrderRefundController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicBookingController;
use App\Http\Controllers\Api\V1\RecentlyViewedController;
use App\Http\Controllers\Api\V1\ServiceController;
use App\Http\Controllers\Api\V1\ServiceReviewController;
use App\Http\Controllers\Api\V1\ServicePackageController;
use App\Http\Controllers\Api\V1\ServicePackageReviewController;
use App\Http\Controllers\Api\V1\SizingResourceController;
use App\Http\Controllers\Api\V1\SizingStandardsController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\StoreApplicationController;
use App\Http\Controllers\Api\V1\StoreApplicationUpdateController;
use App\Http\Controllers\Api\V1\StoreBranchController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\StorePostController;
use App\Http\Controllers\Api\V1\StoreReviewController;
use App\Http\Controllers\Api\V1\StoreSaveController;
use App\Http\Controllers\Api\V1\StoreSpecialHourController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\SubscriptionUpgradeRequestController;
use App\Http\Controllers\Api\V1\Admin\SubscriptionUpgradeRequestController as AdminSubscriptionUpgradeRequestController;
use App\Http\Controllers\Api\V1\SupportTicketController;
use App\Http\Controllers\Api\V1\SystemNewsController;
use App\Http\Controllers\CatalogOrderController;
use Illuminate\Support\Facades\Route;

if (! defined('MEASUREMENT_DETAIL_ROUTE')) {
    define('MEASUREMENT_DETAIL_ROUTE', '/measurements/{measurement}');
}
if (! defined('JOB_DETAIL_ROUTE')) {
    define('JOB_DETAIL_ROUTE', '/jobs/{jobOrder}');
}
if (! defined('TICKETS_ROUTE')) {
    define('TICKETS_ROUTE', '/tickets');
}
if (! defined('TICKETS_DETAIL_ROUTE')) {
    define('TICKETS_DETAIL_ROUTE', '/tickets/{ticket}');
}
if (! defined('CUSTOMER_DETAIL_ROUTE')) {
    define('CUSTOMER_DETAIL_ROUTE', '/customers/{customer}');
}
if (! defined('STAFF_DETAIL_ROUTE')) {
    define('STAFF_DETAIL_ROUTE', '/staff/{staff}');
}

Route::prefix('v1')->group(function () {
    // Laravel's throttle middleware keys its bucket by IP alone (see
    // ThrottleRequests::resolveRequestSignature) — it does NOT factor in the
    // route by default, so these four endpoints would otherwise silently
    // share one combined 6-per-minute budget instead of 6 each. The 3rd
    // throttle argument is a key prefix; giving each route its own makes the
    // buckets genuinely independent.
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:6,1,register');
    Route::post('/auth/check-email', [AuthController::class, 'checkEmail'])->middleware('throttle:15,1,check-email');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:6,1,login')->name('login');
    Route::post('/auth/quick-login', [AuthController::class, 'quickLogin'])->middleware('throttle:10,1,quick-login');
    Route::post('/auth/forget-device', [AuthController::class, 'forgetDevice'])->middleware('throttle:20,1,forget-device');
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:6,1,forgot-password');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:6,1,reset-password');
    // "Continue with Google" (customers only): browser goes to /redirect,
    // Google returns to /callback, and the SPA trades the one-time code for
    // a token at /exchange. See GoogleAuthController.
    Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->middleware('throttle:20,1,google-redirect');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->middleware('throttle:20,1,google-callback');
    Route::post('/auth/google/exchange', [GoogleAuthController::class, 'exchange'])->middleware('throttle:10,1,google-exchange');

    // System Admin portal sign-in — separate from the public form (which
    // refuses admin accounts) and throttled tighter. See AdminAuthController.
    Route::post('/auth/admin/login', [AdminAuthController::class, 'login'])->middleware('throttle:5,1,admin-login');

    // "Open a shop" application: creates the owner's login + a pending
    // store + the verification packet. Multipart uploads, so rate-limited.
    Route::post('/store-applications', [StoreApplicationController::class, 'store'])->middleware('throttle:5,1,store-application');

    // Shop-owner sign-up, email first: the account exists only once the emailed link is opened.
    Route::post('/owner-signups', [\App\Http\Controllers\Api\V1\OwnerSignupController::class, 'store'])->middleware('throttle:6,1,owner-signup');
    Route::post('/owner-signups/verify', [\App\Http\Controllers\Api\V1\OwnerSignupController::class, 'verify'])->middleware('throttle:20,1,owner-signup-verify');
    Route::get('/owner-signups/{pollToken}', [\App\Http\Controllers\Api\V1\OwnerSignupController::class, 'status'])->middleware('throttle:60,1,owner-signup-status');
    Route::post('/owner-signups/{pollToken}/resend', [\App\Http\Controllers\Api\V1\OwnerSignupController::class, 'resend'])->middleware('throttle:6,1,owner-signup-resend');
    Route::get('/store-applications/status', [StoreApplicationController::class, 'status'])->middleware('throttle:20,1,store-application-status');
    // Live "already registered?" check for the Open-a-shop form (email / contact number).
    Route::get('/store-applications/check-availability', [StoreApplicationController::class, 'checkAvailability'])->middleware('throttle:30,1,store-application-check');
    // The applicant's GCash payment page (no login yet; the random token from their link is the key).
    Route::get('/public/plan-payments/{token}', [StoreApplicationController::class, 'paymentStatus'])->middleware('throttle:30,1,plan-payment-status');
    Route::post('/public/plan-payments/{token}/checkout', [StoreApplicationController::class, 'paymentCheckout'])->middleware('throttle:6,1,plan-payment-checkout');

    // The payment gateway calling back (GCash paid / expired, refund done). Checked by its
    // verification token; the status itself is always re-fetched from the gateway.
    Route::post('/webhooks/xendit', \App\Http\Controllers\Api\V1\GcashWebhookController::class)->middleware('throttle:120,1,gcash-webhook');
    Route::get('/public/subscription-plans', [StoreApplicationController::class, 'plans']);
    // The GCash account shops pay SUTURA (set by admins on the Payments page).
    // Same public data the admin settings show (name, number, QR) — nothing private.
    Route::get('/public/platform-payment', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'settings'])->middleware('throttle:60,1,platform-payment');

    // Address pickers (PSGC): Province → City/Municipality → District → Barangay.
    Route::middleware('throttle:120,1,psgc')->prefix('/public/locations')->group(function () {
        Route::get('/provinces', [\App\Http\Controllers\Api\V1\PsgcController::class, 'provinces']);
        Route::get('/cities', [\App\Http\Controllers\Api\V1\PsgcController::class, 'cities']);
        Route::get('/districts', [\App\Http\Controllers\Api\V1\PsgcController::class, 'districts']);
        Route::get('/barangays', [\App\Http\Controllers\Api\V1\PsgcController::class, 'barangays']);
    });

    // "Request Changes": the owner (not signed in yet) updates the ticked items
    // through the private emailed link. Throttled like the original application.
    Route::get('/store-applications/update', [StoreApplicationUpdateController::class, 'show'])->middleware('throttle:30,1,store-application-update-view');
    Route::post('/store-applications/update', [StoreApplicationUpdateController::class, 'update'])->middleware('throttle:5,1,store-application-update');

    // Location picker: expands a short Google Maps link (maps.app.goo.gl) to
    // lat/lng. Public (registration is signed out); outbound fetch, so throttled.
    Route::post('/public/resolve-map-url', [MapLinkController::class, 'resolve'])->middleware('throttle:20,1,resolve-map-url');

    // Public Job Order Tracking — no account needed, just the tracking_code
    // handed to the customer at intake. Backend-only for now; no consuming
    // page yet (see the loop's memory note for the pending frontend task).
    // Throttled per IP, same reasoning as the auth routes above, though the
    // 8-char code space makes brute-forcing impractical either way.
    Route::get('/track/{trackingCode}', [JobOrderTrackingController::class, 'show'])->middleware('throttle:20,1,track');

    // Public Catalog & Booking
    Route::get('/public/stores/{store:slug}/sizing-standards', [SizingStandardsController::class, 'publicShow']);
    Route::get('/public/services/{service}/sizing-standards', [SizingStandardsController::class, 'publicServiceShow']);
    Route::get('/public/services/{service}/roster-template', [JobOrderRosterController::class, 'template']);
    Route::get('/catalog/{store:slug}', [CatalogController::class, 'index']);
    Route::get('/catalog/{store:slug}/booking-settings', [PublicBookingController::class, 'getSettings']);
    Route::get('/catalog/{store:slug}/appointments', [PublicBookingController::class, 'getAppointments']);
    // POST /catalog/{store:slug}/book needs a signed-in customer: see the auth:sanctum group below.
    Route::get('/catalog/{store:slug}/{catalog}', [CatalogController::class, 'show']);
    Route::post('/catalog/{store:slug}/{catalogItem}/view', [CatalogInteractionController::class, 'incrementViews']);

    Route::middleware(['auth:sanctum', 'throttle:authed'])->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/remember-device', [AuthController::class, 'rememberDevice'])->middleware('throttle:20,1,remember-device');
        // A tab opened from a signed-in tab gets its own token (lib/tabSession.ts), so sign-outs stay per tab.
        Route::post('/auth/tab-token', [AuthController::class, 'tabToken'])->middleware('throttle:20,1,tab-token');
        Route::get('/auth/me', [AuthController::class, 'me']);

        // A signed-in owner (account made through /owner-signups) submits their shop for review: identity,
        // business documents and plan. Not store-scoped: the shop does not exist yet.
        Route::post('/owner/store-application', [StoreApplicationController::class, 'storeForOwner'])
            ->middleware(['role:store_owner', 'throttle:5,1,owner-store-application']);

        // System News — real commit history from both repos, not a
        // hardcoded changelog (see SystemNewsController for why).
        Route::get('/system-news', [SystemNewsController::class, 'index']);

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/preferences', [NotificationController::class, 'getPreferences']);
        Route::post('/notifications/preferences', [NotificationController::class, 'updatePreferences']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::post('/notifications/bulk-read', [NotificationController::class, 'bulkRead']);
        Route::post('/notifications/bulk-delete', [NotificationController::class, 'bulkDelete']);
        Route::delete('/notifications/clear-all', [NotificationController::class, 'clearAll']);
        Route::get('/notifications/{id}', [NotificationController::class, 'show']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::post('/notifications/{id}/unread', [NotificationController::class, 'markAsUnread']);
        Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);

        // Catalog Interactions (Any authenticated user) — {store:slug}, not a
        // bare {store}: every customer-facing page only ever has the store's
        // SLUG in its URL/state (see store/[store_id]/page.tsx — that param is
        // actually the slug), never its numeric id. A bare {store} binds by
        // primary key, so calling any of these with a slug 404'd outright —
        // confirmed live (curl) before this fix. toggleSave/rate/report all
        // shared this bug; fixed together since they're the same call shape.
        Route::post('/stores/{store:slug}/catalog/{catalogItem}/save', [CatalogInteractionController::class, 'toggleSave']);
        Route::get('/stores/{store:slug}/catalog/{catalogItem}/my-save', [CatalogInteractionController::class, 'mySave']);
        Route::post('/stores/{store:slug}/catalog/{catalogItem}/reviews', [CatalogInteractionController::class, 'rate']);
        Route::post('/stores/{store:slug}/catalog/{catalogItem}/report', [CatalogInteractionController::class, 'report']);

        // Service Ratings (Any authenticated user) — star-only, see ServiceReviewController.
        Route::post('/stores/{store:slug}/services/{service}/reviews', [ServiceReviewController::class, 'rate']);
        Route::get('/stores/{store:slug}/services/{service}/my-review', [ServiceReviewController::class, 'myRating']);
        // Combo packages (restored 2026-11-28, the team lead's): a customer's star rating.
        Route::post('/stores/{store:slug}/service-packages/{servicePackage}/reviews', [ServicePackageReviewController::class, 'rate']);
        Route::get('/stores/{store:slug}/service-packages/{servicePackage}/my-review', [ServicePackageReviewController::class, 'myRating']);
        // Service Saves/Hearts — parity with catalog items above, services
        // never had a save/heart equivalent before this.
        Route::post('/stores/{store:slug}/services/{service}/save', [ServiceReviewController::class, 'toggleSave']);
        Route::get('/stores/{store:slug}/services/{service}/my-save', [ServiceReviewController::class, 'mySave']);


        // Store Interactions (Any authenticated user)
        Route::get('/stores/{store:slug}/my-review', [StoreReviewController::class, 'myRating']);
        // Save (heart) a whole shop, the same as designs and services; listed in My Saved > Shops.
        Route::post('/stores/{store:slug}/save', [StoreSaveController::class, 'toggle']);
        Route::get('/stores/{store:slug}/my-save', [StoreSaveController::class, 'mySave']);
        Route::get('/stores/{store}/my-review', [StoreReviewController::class, 'myRating']);
        Route::post('/stores/{store:slug}/reviews', [StoreReviewController::class, 'store']);
        Route::post('/stores/{store}/reviews', [StoreReviewController::class, 'store']);
        Route::delete('/stores/{store:slug}/reviews/mine', [StoreReviewController::class, 'unrate']);
        Route::delete('/stores/{store}/reviews/mine', [StoreReviewController::class, 'unrate']);
        // Payment proof and reference photos: only a signed-in account can upload (every caller is an order,
        // booking, claim or payment screen that already needs one). The URL keeps its old /public/ path.
        Route::post('/public/stores/{store:slug}/upload-receipt', [FileUploadController::class, 'uploadPublicReceipt'])->middleware('throttle:uploads');
        Route::post('/public/stores/{store:slug}/upload-reference-image', [FileUploadController::class, 'uploadPublicReferenceImage'])->middleware('throttle:uploads');
        Route::post('/stores/{store:slug}/repair-requests', [CustomerJobOrderController::class, 'repairRequest']);
        // A general request for a made-to-measure garment or service, with no appointment and no catalog design.
        Route::post('/stores/{store:slug}/order-requests', [CustomerJobOrderController::class, 'orderRequest'])->middleware('throttle:sensitive-writes');
        // An online order of a store service from the service detail page (the page's "Online Order" button):
        // up-front GCash payment included, and the shop runs it through the normal confirm/quote/verify pipeline.
        Route::post('/stores/{store:slug}/service-orders', [CustomerJobOrderController::class, 'serviceOrder'])->middleware('throttle:sensitive-writes');
        // Bulk roster spreadsheet validation & chunked import status (customer side).
        Route::post('/public/stores/{store:slug}/roster-imports/preview', [JobOrderRosterController::class, 'previewImport'])->middleware('throttle:uploads');
        Route::get('/public/stores/{store:slug}/roster-imports/{import}', [JobOrderRosterController::class, 'importStatus']);
        Route::get('/public/stores/{store:slug}/roster-imports/{import}/errors', [JobOrderRosterController::class, 'downloadErrors']);
        // The customer's own effective payment policy for that wizard's payment step — the server-side
        // trusted-customer waiver is applied here, so the client never learns the trust flag itself.
        Route::get('/stores/{store:slug}/service-order/payment-policy', [CustomerJobOrderController::class, 'paymentPolicy']);

        // My Orders / My Appointments — cross-store, for whoever is logged
        // in (Objective 5: "customers monitor their order progress from
        // placement to pickup"). No role gate: filters by the authenticated
        // user's own id as customer_id, same as /auth/me isn't role-gated.
        Route::get('/my-orders', [JobOrderTrackingController::class, 'myOrders']);
        Route::get('/my-orders/{jobOrder}', [JobOrderTrackingController::class, 'myOrderDetail']);
        Route::get('/my-orders/{jobOrder}/roster', [JobOrderRosterController::class, 'myOrderRoster']);
        Route::get('/my-orders/{jobOrder}/roster/export', [JobOrderRosterController::class, 'myOrderExportCsv']);
        Route::post('/my-orders/{jobOrder}/payments', [\App\Http\Controllers\Api\V1\CustomerPaymentController::class, 'store'])->middleware('throttle:sensitive-writes');
        // The customer cancels their own online order within 1 day of placing it, before the shop starts on it.
        Route::post('/my-orders/{jobOrder}/cancel', [\App\Http\Controllers\Api\V1\CustomerOrderCancelController::class, 'cancel'])->middleware('throttle:sensitive-writes');
        // The customer approves the final quotation and the cancellation policy before paying the deposit.
        Route::post('/my-orders/{jobOrder}/approve-quotation', [OrderFlowController::class, 'customerApprove'])->middleware('throttle:sensitive-writes');
        // The customer's answer to the final price: accept, ask for changes, or decline.
        Route::post('/my-orders/{jobOrder}/decision', [OrderFlowController::class, 'customerDecision'])->middleware('throttle:sensitive-writes');
        // The customer's answer when the shop found their garment different from the request (accept the new price, or decline).
        Route::post('/my-orders/{jobOrder}/garment-check-decision', [\App\Http\Controllers\Api\V1\GarmentCheckController::class, 'decide'])->middleware('throttle:sensitive-writes');
        // "Report a problem" within 3 days of completion: a free repair or a refund. The customer sees only their
        // own orders (404 otherwise); the shop decides under /stores/{store}/claims. Writes are throttled like payments.
        Route::get('/my-orders/{jobOrder}/claims', [\App\Http\Controllers\Api\V1\OrderClaimController::class, 'customerIndex']);
        Route::post('/my-orders/{jobOrder}/claims', [\App\Http\Controllers\Api\V1\OrderClaimController::class, 'customerStore'])->middleware('throttle:sensitive-writes');
        Route::post('/my-orders/{jobOrder}/claims/{claim}/escalate', [\App\Http\Controllers\Api\V1\OrderClaimController::class, 'escalate'])->middleware('throttle:sensitive-writes');
        Route::post('/my-orders/{jobOrder}/claims/{claim}/respond', [\App\Http\Controllers\Api\V1\OrderClaimController::class, 'customerRespond'])->middleware('throttle:sensitive-writes');
        // Book an appointment online — the signed-in customer's own account, no typed email, no payment.
        // Rate limit: 10 bookings per minute — enough for a real customer retrying after a validation
        // error, low enough to slow a bot hitting every shop's /book endpoint.
        Route::post('/catalog/{store:slug}/book', [PublicBookingController::class, 'submit'])->middleware('throttle:10,1,book');
        Route::get('/my-appointments', [AppointmentController::class, 'myAppointments']);
        Route::get('/my-appointments/{appointment}', [AppointmentController::class, 'myAppointmentDetail']);
        // Self-service cancel — distinct from the owner/manager destroy()
        // below (no reason required, never sets rebooking_blocked). Lets a
        // customer free up their one-active-appointment-per-store slot
        // (PublicBookingController::submit()'s guard) to book a different
        // date themselves instead of asking the store to do it.
        Route::delete('/my-appointments/{appointment}', [AppointmentController::class, 'cancelMine']);
        // Move your own still-pending request to another time (e.g. after a walk-in took the slot).
        Route::put('/my-appointments/{appointment}/reschedule', [AppointmentController::class, 'rescheduleMine']);
        Route::get('/my-measurements', [MeasurementController::class, 'myMeasurements']);
        Route::post('/my-measurements', [MeasurementController::class, 'storeMyProfile']);
        Route::put('/my-measurements/{measurement}', [MeasurementController::class, 'updateMyProfile']);
        Route::get('/my-catalog-reviews', [CatalogInteractionController::class, 'myReviews']);
        Route::get('/my-store-reviews', [StoreReviewController::class, 'myReviews']);
        Route::get('/my-saved-catalog-items', [CatalogInteractionController::class, 'mySavedItems']);
        Route::get('/my-saved-services', [ServiceReviewController::class, 'mySavedServices']);
        Route::get('/my-saved-stores', [StoreSaveController::class, 'mySavedStores']);
        Route::get('/my-service-reviews', [ServiceReviewController::class, 'myReviews']);
        Route::get('/my-recently-viewed', [RecentlyViewedController::class, 'index']);
        Route::post('/recently-viewed', [RecentlyViewedController::class, 'store']);
        Route::get('/my-tickets', [SupportTicketController::class, 'myTickets']);
        Route::post('/my-tickets', [SupportTicketController::class, 'storeMine'])->middleware('throttle:sensitive-writes');
        Route::get('/my-tickets/{ticket}', [SupportTicketController::class, 'myTicketShow']);
        Route::post('/my-tickets/{ticket}/reply', [SupportTicketController::class, 'myTicketReply']);

        // Profile Settings (Any authenticated user)
        Route::put('/profile/personal', [ProfileController::class, 'updatePersonal']);
        Route::put('/profile/text-messages', [ProfileController::class, 'updateTextMessages'])->middleware('throttle:sensitive-writes');
        Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:sensitive-writes');
        Route::put('/profile/availability', [ProfileController::class, 'toggleAvailability']);
        Route::post('/profile/upload', [ProfileController::class, 'uploadImage'])->middleware('throttle:uploads');
        Route::get('/customers/{customer}/measurements', [CustomerController::class, 'customerMeasurements']);

        // Store Owner & Staff Routes
        Route::prefix('stores/{store}')->group(function () {

            // Shared Access (Owner, Manager, Staff)
            Route::middleware('role:store_owner,branch_manager,staff')->group(function () {
                // Drop-off check of an online repair / alteration / embroidery request: whoever receives the garment at the counter.
                Route::post('/jobs/{jobOrder}/garment-check', [\App\Http\Controllers\Api\V1\GarmentCheckController::class, 'record'])->middleware('throttle:sensitive-writes');
                Route::get('/staff-overview', [\App\Http\Controllers\Api\V1\StaffOverviewController::class, 'show']);
                // Support Tickets (Shop owner, branch manager and staff → System Admin; non-owners see only their own)
                Route::get(TICKETS_ROUTE, [SupportTicketController::class, 'index']);
                Route::post(TICKETS_ROUTE, [SupportTicketController::class, 'store'])->middleware('throttle:sensitive-writes');
                Route::get(TICKETS_DETAIL_ROUTE, [SupportTicketController::class, 'show']);
                Route::post('/tickets/{ticket}/reply', [SupportTicketController::class, 'reply']);
                Route::post('/tickets/{ticket}/close', [SupportTicketController::class, 'close']);
                Route::post('/support/upload', [FileUploadController::class, 'uploadSupportAttachment'])->middleware('throttle:uploads');
                // Measurements
                Route::get('/measurements', [MeasurementController::class, 'index']);
                Route::get(MEASUREMENT_DETAIL_ROUTE, [MeasurementController::class, 'show']);
                Route::post('/measurements', [MeasurementController::class, 'store']);
                Route::put(MEASUREMENT_DETAIL_ROUTE, [MeasurementController::class, 'update']);
                // The team lead's dashboard deletes a measurement profile (its whole version history).
                Route::delete(MEASUREMENT_DETAIL_ROUTE, [MeasurementController::class, 'destroy']);

                // Job Orders — staff can view and progress a job's production, but they
                // cannot create one (owner / branch manager group below) or change anything
                // except production notes, the completion photo and production-stage moves:
                // JobOrderController::update() answers 403 "Staff can only update production."
                // (App\Support\StaffJobUpdateGuard). Deleting or planning who works on it is
                // a supervisory action reserved for the owner/branch manager below.
                Route::get('/jobs', [JobOrderController::class, 'index']);
                Route::get(JOB_DETAIL_ROUTE, [JobOrderController::class, 'show']);
                Route::get('/jobs/{jobOrder}/roster', [JobOrderRosterController::class, 'index']);
                // Sizes page: how many of each size the orders in one status group need (no money; same orders as the list).
                Route::get('/size-summary', [JobOrderRosterController::class, 'storeSizes']);
                Route::post('/jobs/{jobOrder}/roster', [JobOrderRosterController::class, 'upsertRecipient']);
                Route::post('/jobs/{jobOrder}/roster/{recipient}/duplicate', [JobOrderRosterController::class, 'duplicateRecipient']);
                Route::delete('/jobs/{jobOrder}/roster/{recipient}', [JobOrderRosterController::class, 'destroyRecipient']);
                Route::post('/jobs/{jobOrder}/roster/import', [JobOrderRosterController::class, 'commitToOrder']);
                Route::get('/jobs/{jobOrder}/roster/export', [JobOrderRosterController::class, 'exportCsv']);
                Route::post('/roster-imports/preview', [JobOrderRosterController::class, 'previewImport'])->middleware('throttle:uploads');
                Route::get('/roster-imports/{import}', [JobOrderRosterController::class, 'importStatus']);
                Route::get('/roster-imports/{import}/errors', [JobOrderRosterController::class, 'downloadErrors']);
                Route::get('/services/{service}/roster-template', [JobOrderRosterController::class, 'template']);
                Route::get('/sizing-standards', [SizingStandardsController::class, 'show']);
                Route::get('/sizing-resources', [SizingResourceController::class, 'index']);
                Route::put(JOB_DETAIL_ROUTE, [JobOrderController::class, 'update']);
                // Staff are the ones actually at the workbench — production-evidence
                // photos are a day-to-day task, not a supervisory decision, so this
                // sits in the staff-accessible group unlike reject/pay/discount below.
                Route::post('/jobs/{jobOrder}/progress-photos', [JobOrderController::class, 'addProgressPhoto']);
                Route::delete('/jobs/{jobOrder}/progress-photos', [JobOrderController::class, 'deleteProgressPhoto']);
                // Per-piece completion on a bulk/team order's roster — same
                // "staff at the workbench" reasoning as progress photos above.
                Route::post('/jobs/{jobOrder}/roster/{index}/toggle', [JobOrderController::class, 'toggleRosterItem'])->whereNumber('index');
                // After-sale claims: anyone at the counter can read them and file one for a walk-in customer;
                // deciding (accept / decline / offer repair / refund) is owner + branch manager only, below.
                Route::get('/jobs/{jobOrder}/claims', [\App\Http\Controllers\Api\V1\OrderClaimController::class, 'shopIndex']);
                Route::post('/jobs/{jobOrder}/claims', [\App\Http\Controllers\Api\V1\OrderClaimController::class, 'shopStore'])->middleware('throttle:sensitive-writes');
                // Photo for a claim filed at the counter (same as the team lead's server; his job page uses it).
                Route::post('/claims/upload', [FileUploadController::class, 'store'])->middleware('throttle:uploads');

                // Ordering flow (Flow 2). Everyone on the shop floor can see the readiness checklist;
                // every set-up step (specs, measurements, materials, prices, approval, tailor planning,
                // confirming, refunds) is owner / branch-manager only (see the group below).
                // Gates: App\Support\OrderReadiness.
                Route::get('/jobs/{jobOrder}/readiness', [OrderFlowController::class, 'show']);

                // Flow 3: quality check, corrections (defect / fitting issue / customer change) and handover.
                Route::post('/jobs/{jobOrder}/quality-check', [OrderDeliveryController::class, 'qualityCheck']);
                Route::post('/jobs/{jobOrder}/corrections', [OrderDeliveryController::class, 'storeCorrection']);
                Route::put('/jobs/{jobOrder}/corrections/{correction}', [OrderDeliveryController::class, 'updateCorrection']);
                Route::post('/jobs/{jobOrder}/corrections/{correction}/resolve', [OrderDeliveryController::class, 'resolveCorrection']);
                Route::post('/jobs/{jobOrder}/handovers', [OrderDeliveryController::class, 'recordHandover']);

                // Being made: Next / Back one step / Put on hold / Resume. Instant, and the only way to move inside production
                // (the generic PUT /jobs/{id} refuses those jumps -- see OrderReadiness::productionJumpError).
                Route::post('/jobs/{jobOrder}/production/next', [\App\Http\Controllers\Api\V1\OrderProductionController::class, 'next']);
                Route::post('/jobs/{jobOrder}/production/back', [\App\Http\Controllers\Api\V1\OrderProductionController::class, 'back']);
                Route::post('/jobs/{jobOrder}/production/hold', [\App\Http\Controllers\Api\V1\OrderProductionController::class, 'hold']);
                Route::post('/jobs/{jobOrder}/production/resume', [\App\Http\Controllers\Api\V1\OrderProductionController::class, 'resume']);

                // Appointments — read + status transitions (role enforcement inside controller)
                Route::get('/appointments', [AppointmentController::class, 'index']);
                // Staff book walk-in appointments too (pinned to their own branch in
                // AppointmentController::store). No payment fields are set here.
                Route::post('/appointments', [AppointmentController::class, 'store']);
                Route::put('/appointments/{appointment}', [AppointmentController::class, 'update']);
                // "Customer arrived": one tap records the arrival and starts the visit. "Done" closes it.
                Route::post('/appointments/{appointment}/arrive', [AppointmentController::class, 'arrive']);
                Route::post('/appointments/{appointment}/complete', [AppointmentController::class, 'complete']);
                // "No order": the customer did not go ahead after the consultation. Works on a visit still open or already done, never one with an order.
                Route::post('/appointments/{appointment}/no-order', [AppointmentController::class, 'markNoOrder']);
                // "Start consultation": a customer is here now. Any shop user can start one; booking a visit for later is owner / manager only.
                Route::post('/appointments/consultation', [AppointmentController::class, 'startConsultation']);
                // A walk-in visit started by mistake can be removed while nothing hangs on it.
                Route::delete('/appointments/{appointment}/discard', [AppointmentController::class, 'discard']);
                // A consultation that started with no name moves to the real customer.
                Route::put('/appointments/{appointment}/customer', [AppointmentController::class, 'attachCustomer']);
                // Narrow operational follow-up — Staff may create a scheduled
                // return visit (consultation/fitting/adjustment/pickup) without
                // the full owner/manager booking form's fields (payment method,
                // etc.). One endpoint, usable from either the Appointments
                // dashboard or a Job's detail page (job_order_id optional,
                // used to derive the customer when supplied).
                // CUSTOMER-WORKFLOW.md §7.4, STAFF-WORKFLOW.md §17 — a
                // deliberately narrower action than store() below, not a role
                // addition to it.
                Route::post('/appointments/follow-up', [AppointmentController::class, 'createFollowUp']);
                // Which branch a follow-up would go to, so the form shows that branch's free times.
                Route::get('/appointments/follow-up-branch', [AppointmentController::class, 'followUpBranchFor']);

                // Ready-to-Wear Orders — front-of-house staff record walk-in sales
                // day to day; this shouldn't require the owner.
                Route::get('/catalog-orders', [CatalogOrderController::class, 'index']);
                Route::post('/catalog-orders', [CatalogOrderController::class, 'store']);
                Route::match(['put', 'patch'], '/catalog-orders/{order}', [CatalogOrderController::class, 'update']);
                Route::match(['put', 'patch'], '/catalog-orders/{order}/status', [CatalogOrderController::class, 'update']);

                // Customers CRM — front-of-house staff look up/add customers day to
                // day too; CustomerController's own authorization already permits
                // staff for every method here, so the route gate must match it.
                Route::get('/customers', [CustomerController::class, 'index']);
                Route::get(CUSTOMER_DETAIL_ROUTE, [CustomerController::class, 'show']);
                // One customer's measurement history for the Client Book detail screen; first backfills
                // the customer's own job orders that still carry measurements without a linked profile.
                Route::get('/customers/{customer}/measurements', [CustomerController::class, 'measurements']);
                Route::post('/customers', [CustomerController::class, 'store']);
                Route::put(CUSTOMER_DETAIL_ROUTE, [CustomerController::class, 'update']);
                Route::put('/customers/{customer}/trusted', [CustomerController::class, 'setTrusted']);

                // Services (read-only) — every role that can create/edit an
                // appointment or job order needs to populate a service picker;
                // managing services (create/update/delete) is owner-only below.
                Route::get('/services', [ServiceController::class, 'index']);
                // Combo packages list (Services → Packages tab): read by every shop role, like Services.
                Route::get('/service-packages', [ServicePackageController::class, 'index']);
                Route::get('/services/{service}', [ServiceController::class, 'show']);

                // Staff & Branch directory (read-only) — staff, managers, and owners
                // need to see the artisan roster, availability, and branch assignments.
                Route::get('/staff', [StaffController::class, 'index']);
                Route::get(STAFF_DETAIL_ROUTE, [StaffController::class, 'show']);
                Route::get('/branches', [StoreBranchController::class, 'index']);

                // Store active subscription tier (read-only for feature gating)
                Route::get('/subscription', [SubscriptionController::class, 'current']);
            });

            // Owner & Branch Manager Access
            Route::middleware('role:store_owner,branch_manager')->group(function () {
                // SMS outbox: texts wait here for the shop to check the number and wording before anything is sent
                Route::get('/sms', [\App\Http\Controllers\Api\V1\SmsController::class, 'index']);
                Route::get('/customers/{customer}/sms', [\App\Http\Controllers\Api\V1\CustomerTextController::class, 'index']);
                Route::post('/customers/{customer}/sms', [\App\Http\Controllers\Api\V1\CustomerTextController::class, 'store'])->middleware('throttle:sensitive-writes');
                Route::put('/sms/settings', [\App\Http\Controllers\Api\V1\SmsController::class, 'settings']);
                Route::post('/sms/approve-all', [\App\Http\Controllers\Api\V1\SmsController::class, 'approveAll'])->middleware('throttle:sensitive-writes');
                Route::put('/sms/{message}', [\App\Http\Controllers\Api\V1\SmsController::class, 'update']);
                Route::post('/sms/{message}/approve', [\App\Http\Controllers\Api\V1\SmsController::class, 'approve'])->middleware('throttle:sensitive-writes');
                Route::post('/sms/{message}/cancel', [\App\Http\Controllers\Api\V1\SmsController::class, 'cancel']);

                // Statements: every payment record + receipt image, by period (bulk export is Premium)
                Route::get('/receipts', [\App\Http\Controllers\Api\V1\ReceiptExportController::class, 'index']);
                Route::get('/receipts/file', [\App\Http\Controllers\Api\V1\ReceiptExportController::class, 'file']);
                Route::get('/receipts/export', [\App\Http\Controllers\Api\V1\ReceiptExportController::class, 'export']);
                // Payments → Cash: every cash payment + today/week/month totals and cash by staff.
                Route::get('/cash-payments', [\App\Http\Controllers\Api\V1\CashPaymentController::class, 'index']);
                Route::get('/cash-payments/export', [\App\Http\Controllers\Api\V1\CashPaymentController::class, 'export']);
                // The shop's logo through the API, so the branded Excel exports can embed it.
                Route::get('/branding/logo', [\App\Http\Controllers\Api\V1\ReceiptExportController::class, 'logo']);

                // Completed Orders page: completed jobs only + their summary cards (shows order value, so not staff)
                Route::get('/completed-orders', [\App\Http\Controllers\Api\V1\CompletedOrderController::class, 'index']);
                Route::get('/completed-orders/export', [\App\Http\Controllers\Api\V1\CompletedOrderController::class, 'export']);

                // Job Orders (Owner/Manager specific actions)
                // Making an order (walk-in or from an appointment) is the owner's / branch manager's job, never plain staff's.
                Route::post('/jobs', [JobOrderController::class, 'store']);
                // Order set-up sign-offs: details approval, measurements, the customer's own fabric, materials, in-person approval.
                Route::post('/jobs/{jobOrder}/specs/approve', [OrderFlowController::class, 'approveSpecs']);
                Route::post('/jobs/{jobOrder}/measurements/verify', [OrderFlowController::class, 'verifyMeasurements']);
                // Undo of a mis-click: reopens "Details & sizes" while the customer has not answered the price yet.
                Route::delete('/jobs/{jobOrder}/details-approval', [OrderFlowController::class, 'reopenDetails']);
                Route::post('/jobs/{jobOrder}/quotation/approve', [OrderFlowController::class, 'approveInPerson']);
                // Materials are a yes/no sign-off (ready / waiting) plus an assessment of the customer's own
                // fabric -- never a stock, supplier or purchase record (thesis Limitations).
                Route::post('/jobs/{jobOrder}/materials', [OrderFlowController::class, 'setMaterials']);
                Route::post('/jobs/{jobOrder}/customer-items', [OrderFlowController::class, 'assessCustomerItems']);
                Route::post('/jobs/{jobOrder}/pay', [OrderPaymentController::class, 'pay']);
                Route::post('/jobs/{jobOrder}/discount', [OrderPaymentController::class, 'applyDiscount'])->middleware('branch.permission:discount');
                Route::delete('/jobs/{jobOrder}/discount', [OrderPaymentController::class, 'removeDiscount'])->middleware('branch.permission:discount');
                // "No downpayment for this order" (a customer the shop knows) — owner/manager only, audit-logged.
                Route::post('/jobs/{jobOrder}/deposit-waiver', [OrderPaymentController::class, 'depositWaiver'])->middleware('branch.permission:deposit_waiver');
                // The service's rules are the order's starting values: the owner / manager can change them for one order, with a reason.
                Route::put('/jobs/{jobOrder}/rules', [\App\Http\Controllers\Api\V1\OrderRulesController::class, 'update']);
                // A group order whose people pay at different times is split into linked orders (batches).
                Route::post('/jobs/{jobOrder}/split', [\App\Http\Controllers\Api\V1\OrderBatchController::class, 'split'])->middleware('throttle:sensitive-writes');
                Route::post('/jobs/{jobOrder}/payments/{payment}/reject', [OrderPaymentController::class, 'rejectPayment'])->middleware('branch.permission:payment_verification');
                Route::post('/jobs/{jobOrder}/payments/{payment}/verify', [OrderPaymentController::class, 'verifyPayment'])->middleware('branch.permission:payment_verification');
                // Collect Payments → Digital Receipts: non-cash job-order payments to check.
                Route::get('/job-payments', [OrderPaymentController::class, 'jobPayments']);
                Route::post('/jobs/{jobOrder}/reject', [JobOrderController::class, 'rejectOrder']);
                // The team lead's board: approve a pending order (due date, staff, rush) straight into production.
                Route::post('/jobs/{jobOrder}/approve', [JobOrderController::class, 'approveOrder']);
                // The only way to cancel: reason + how the customer agreed. The generic status update refuses 'cancelled'.
                Route::post('/jobs/{jobOrder}/cancel', [\App\Http\Controllers\Api\V1\OrderCancelController::class, 'cancel']);
                // The shop's mistake on a completed order: a linked follow-up order that starts in Confirmed at P0.
                Route::post('/jobs/{jobOrder}/free-fix', [\App\Http\Controllers\Api\V1\OrderFollowUpController::class, 'freeFix'])->middleware(['throttle:sensitive-writes', 'branch.permission:workmanship']);
                // Deciding an after-sale claim. A repair is a free fix (workmanship); a refund is a refund approval.
                Route::post('/claims/{claim}/accept', [\App\Http\Controllers\Api\V1\OrderClaimDecisionController::class, 'accept'])->middleware(['throttle:sensitive-writes', 'branch.permission:workmanship']);
                Route::post('/claims/{claim}/decline', [\App\Http\Controllers\Api\V1\OrderClaimDecisionController::class, 'decline'])->middleware(['throttle:sensitive-writes', 'branch.permission:workmanship']);
                Route::post('/claims/{claim}/offer-repair', [\App\Http\Controllers\Api\V1\OrderClaimDecisionController::class, 'offerRepair'])->middleware(['throttle:sensitive-writes', 'branch.permission:workmanship']);
                Route::post('/claims/{claim}/respond', [\App\Http\Controllers\Api\V1\OrderClaimDecisionController::class, 'shopRespond'])->middleware(['throttle:sensitive-writes', 'branch.permission:workmanship']);
                Route::post('/claims/{claim}/refund', [\App\Http\Controllers\Api\V1\OrderClaimDecisionController::class, 'refund'])->middleware(['throttle:sensitive-writes', 'branch.permission:refund_approval']);
                Route::put('/jobs/{jobOrder}/payments/{payment}', [OrderPaymentController::class, 'updatePayment'])->middleware('branch.permission:payment_correction');
                Route::post('/jobs/{jobOrder}/notify-customer', [JobOrderController::class, 'notifyCustomer']);

                // Ordering flow: price the order, plan tailors, confirm it, and record a cancellation refund.
                Route::post('/jobs/{jobOrder}/accept-request', [OrderFlowController::class, 'acceptRequest'])->middleware('branch.permission:prepare_quotations');
                Route::put('/jobs/{jobOrder}/quotation', [OrderFlowController::class, 'saveQuotation'])->middleware('branch.permission:prepare_quotations');
                Route::put('/jobs/{jobOrder}/assignees', [OrderFlowController::class, 'syncAssignees'])->middleware('branch.permission:production_authorization');
                Route::post('/jobs/{jobOrder}/confirm', [OrderFlowController::class, 'confirm'])->middleware('branch.permission:production_authorization');
                Route::post('/jobs/{jobOrder}/corrections/{correction}/approve', [OrderDeliveryController::class, 'approveChange']);
                Route::post('/jobs/{jobOrder}/corrections/{correction}/cancel', [OrderDeliveryController::class, 'cancelCorrection']);
                Route::get('/jobs/{jobOrder}/refund-suggestion', [OrderRefundController::class, 'suggestion']);
                Route::post('/jobs/{jobOrder}/refunds', [OrderRefundController::class, 'record'])->middleware(['throttle:sensitive-writes', 'branch.permission:refund_approval']);
                Route::post('/jobs/{jobOrder}/refunds/{refund}/mark-refunded', [OrderRefundController::class, 'markRefunded'])->middleware(['throttle:sensitive-writes', 'branch.permission:refund_approval']);
                Route::post('/jobs/{jobOrderId}/restore', [JobOrderController::class, 'restore'])->whereNumber('jobOrderId');
                Route::delete('/jobs/{jobOrderId}/permanent', [JobOrderController::class, 'destroyPermanently'])->whereNumber('jobOrderId');
                Route::delete(JOB_DETAIL_ROUTE, [JobOrderController::class, 'destroy']);

                // Catalog Orders — discount decisions are a supervisory action,
                // same as verify-payment below, unlike the day-to-day
                // create/update Staff already has above.
                // Removing a customer from the Client Book is owner / branch manager only (R2).
                Route::delete(CUSTOMER_DETAIL_ROUTE, [CustomerController::class, 'destroy']);

                Route::post('/catalog-orders/{order}/discount', [CatalogOrderController::class, 'applyDiscount']);
                Route::put('/catalog-orders/{order}/verify-payment', [CatalogOrderController::class, 'verifyPayment']);

                // Appointments — delete, reject, and payment verification
                // (owner/manager only). Payment capture/verification is
                // Owner/Branch-Manager-exclusive under the finalized target
                // (PAYMENT-WORKFLOW.md Part B); Staff's role narrows to
                // reading the resulting payment_status, never setting it.
                // (Creating an appointment moved to the shared group above.)
                Route::delete('/appointments/{appointment}', [AppointmentController::class, 'destroy']);
                Route::get('/decision-queue', [\App\Http\Controllers\Api\V1\DecisionQueueController::class, 'show']);
                Route::post('/appointments/{appointment}/reject', [AppointmentController::class, 'reject']);
                Route::get('/payment-methods', [\App\Http\Controllers\Api\V1\PaymentMethodController::class, 'index']);
                Route::post('/payment-methods', [\App\Http\Controllers\Api\V1\PaymentMethodController::class, 'store']);
                Route::put('/payment-methods/{paymentMethod}', [\App\Http\Controllers\Api\V1\PaymentMethodController::class, 'update']);
                Route::delete('/payment-methods/{paymentMethod}', [\App\Http\Controllers\Api\V1\PaymentMethodController::class, 'destroy']);
                Route::put('/appointments/{appointment}/assign', [AppointmentController::class, 'assign']);
                Route::put('/appointments/{appointment}/verify-payment', [AppointmentController::class, 'verifyPayment']);

                // Analytics
                Route::get('/analytics', [AnalyticsController::class, 'index']);

                // File Uploads
                Route::post('/upload', [FileUploadController::class, 'store'])->middleware('throttle:uploads');

                // Staff Management (list/read is granted to all store members
                // above) — a branch manager can hire/edit/deactivate staff too,
                // routine headcount for their own branch, but
                // StaffController::staffManagerCrudDenied() enforces the real
                // scoping (their own branch only, never another branch
                // manager, never a promotion to branch manager) since role
                // middleware alone can't express "only your own branch."
                Route::post('/staff', [StaffController::class, 'store']);
                Route::put(STAFF_DETAIL_ROUTE, [StaffController::class, 'update']);
                Route::delete(STAFF_DETAIL_ROUTE, [StaffController::class, 'destroy']);

                // Services + Catalog Management write actions (team lead's rule): the dashboard shows
                // "Services" and "Catalog Designs" to both store_owner and branch_manager and lets both
                // add/edit them (useCanManageOfferings), so the writes live here. These are store-wide
                // resources (no store_branch_id column), not scoped to the manager's own branch.
                Route::post('/services', [ServiceController::class, 'store']);
                Route::put('/services/{service}', [ServiceController::class, 'update']);
                Route::delete('/services/{service}', [ServiceController::class, 'destroy']);
                Route::post('/services/{service}/restore', [ServiceController::class, 'restore'])->whereNumber('service');
                // Services → Discount: % off every tier between two dates (or remove it).
                Route::put('/services/{service}/discount', [ServiceController::class, 'setDiscount']);
                Route::delete('/services/{service}/discount', [ServiceController::class, 'removeDiscount']);
                Route::put('/sizing-standards', [SizingStandardsController::class, 'update']);
                Route::post('/sizing-resources', [SizingResourceController::class, 'store']);
                Route::put('/sizing-resources/{sizingResource}', [SizingResourceController::class, 'update']);
                Route::delete('/sizing-resources/{sizingResource}', [SizingResourceController::class, 'destroy']);
                Route::put('/sizing-resource-assignments', [SizingResourceController::class, 'assign']);
                // Combo packages: create / edit / delete (owner + branch manager, like Services).
                Route::post('/service-packages', [ServicePackageController::class, 'store']);
                Route::put('/service-packages/{servicePackage}', [ServicePackageController::class, 'update']);
                Route::delete('/service-packages/{servicePackage}', [ServicePackageController::class, 'destroy']);
                Route::put('/service-packages/{servicePackage}/discount', [ServicePackageController::class, 'setDiscount']);
                Route::delete('/service-packages/{servicePackage}/discount', [ServicePackageController::class, 'removeDiscount']);
                // GET /catalog (list) and GET /catalog/{catalog} are served by the public routes at the
                // bottom of this file (CatalogController shows owners/staff of THIS store the full data).
                Route::post('/catalog', [CatalogController::class, 'store']);
                Route::put('/catalog/{catalog}', [CatalogController::class, 'update']);
                Route::delete('/catalog/{catalog}', [CatalogController::class, 'destroy']);

                // Ratings lists for the Services / Catalog Analytics tabs, which branch managers see too.
                Route::get('/service-reviews', [ServiceReviewController::class, 'indexForStore']);
                Route::get('/catalog-item-reviews', [CatalogInteractionController::class, 'indexForStore']);

                // The shop page customers see ("My Store Profile") is run by the branch manager: its details,
                // special hours and posts. The owner can still edit it too.
                Route::put('', [StoreController::class, 'update']);
                // Temporary Special Hours & Announcements
                Route::get('/special-hours', [StoreSpecialHourController::class, 'index']);
                Route::post('/special-hours', [StoreSpecialHourController::class, 'store']);
                Route::put('/special-hours/{specialHour}', [StoreSpecialHourController::class, 'update']);
                Route::delete('/special-hours/{specialHour}', [StoreSpecialHourController::class, 'destroy']);

                // Store Posts — completed-work showcase the owner posts to their storefront
                Route::get('/posts', [StorePostController::class, 'index']);
                Route::post('/posts', [StorePostController::class, 'store']);
                Route::put('/posts/{post}', [StorePostController::class, 'update']);
                Route::delete('/posts/{post}', [StorePostController::class, 'destroy']);

                // Branch Management — editing an existing branch's own info
                // (hours, contact, location). StoreBranchController::
                // branchManagerCrudDenied() enforces "their own branch only,
                // never touching manager_id" since role middleware alone
                // can't express that; store()/setMain()/destroy() stay
                // owner-only above (bigger structural decisions).
                Route::put('/branches/{branch}', [StoreBranchController::class, 'update']);
                Route::post('/branches/resolve-maps-link', [StoreBranchController::class, 'resolveMapsLink'])->middleware('throttle:sensitive-writes');
            });

            // Owner Only Access
            Route::middleware('role:store_owner')->group(function () {
                // Welcome Guide: setup checklist + "seen" kept on the shop (StoreSetupController)
                Route::get('/setup-progress', [\App\Http\Controllers\Api\V1\StoreSetupController::class, 'progress']);
                Route::post('/welcome-seen', [\App\Http\Controllers\Api\V1\StoreSetupController::class, 'markWelcomeSeen']);

                // Audit Logs
                Route::get('/audit-logs', [AuditLogController::class, 'index']);

                // Cross-branch performance comparison (owner-level strategic view)
                Route::get('/analytics/branches', [AnalyticsController::class, 'branchComparison']);

                // Individual staff productivity (owner-level strategic view)
                Route::get('/analytics/staff', [AnalyticsController::class, 'staffProductivity']);

                // Subscription activity — Objective 7 ("subscription activity"
                // reporting). Owner-only, matching subscribe()'s own gate —
                // billing isn't a branch-manager action anywhere else either.
                Route::get('/analytics/subscription', [AnalyticsController::class, 'subscriptionActivity']);

                // Reviews Management (ratings are star-only — no reply/feature
                // actions, so there is no PUT on /reviews/{review})
                Route::get('/reviews', [StoreReviewController::class, 'index']);
                Route::delete('/reviews/{review}', [StoreReviewController::class, 'destroy']);

                // Catalog Item Reviews — per-design-item reviews (e.g. a
                // specific Barong/gown in the Design Catalog), distinct from
                // the store-level reviews above.
                Route::delete('/catalog-item-reviews/{review}', [CatalogInteractionController::class, 'destroyReview']);

            });
        });

        // Store Management (Owner Only)
        Route::middleware('role:store_owner')->group(function () {
            Route::apiResource('stores', StoreController::class)->except(['update']);

            // Branch Management (list/read is granted to store_owner+branch_manager
            // above). Adding/deleting a whole physical location and designating
            // the main branch stay owner-only — see branchManagerCrudDenied()'s
            // own docblock for why update()/resolveMapsLink() moved out to the
            // store_owner,branch_manager group below instead.
            Route::post('/stores/{store}/branches', [StoreBranchController::class, 'store']);
            Route::post('/stores/{store}/branches/{branch}/manager', [StoreBranchController::class, 'assignManager']);
            Route::put('/stores/{store}/branches/{branch}/set-main', [StoreBranchController::class, 'setMain']);
            Route::put('/stores/{store}/branches/{branch}/visibility', [StoreBranchController::class, 'setVisibility']);
            Route::delete('/stores/{store}/branches/{branch}', [StoreBranchController::class, 'destroy']);

            // Subscription Plan Billing
            Route::get('/subscriptions/plans', [SubscriptionController::class, 'index']);
            Route::post('/stores/{store}/subscription', [SubscriptionController::class, 'subscribe']);
            // Cancel the running plan (it runs to its end date, then the shop is read-only), or undo that.
            Route::post('/stores/{store}/subscription/cancel', [SubscriptionController::class, 'cancel'])->middleware('throttle:sensitive-writes');
            Route::delete('/stores/{store}/subscription/cancel', [SubscriptionController::class, 'resume'])->middleware('throttle:sensitive-writes');
            // Older client path for the same undo.
            Route::post('/stores/{store}/subscription/resubscribe', [SubscriptionController::class, 'resume'])->middleware('throttle:sensitive-writes');
            // Paid plan changes: GCash receipt → admin approval (see SubscriptionUpgradeRequestController).
            Route::get('/stores/{store}/subscription/upgrade-requests', [SubscriptionUpgradeRequestController::class, 'index']);
            Route::post('/stores/{store}/subscription/upgrade-requests', [SubscriptionUpgradeRequestController::class, 'store'])->middleware('throttle:uploads');
            Route::get('/stores/{store}/subscription/upgrade-requests/{upgradeRequest}/receipt', [SubscriptionUpgradeRequestController::class, 'receipt']);
            // Pay with GCash online: the plan changes as soon as GCash confirms it.
            Route::post('/stores/{store}/subscription/pay-online', [SubscriptionUpgradeRequestController::class, 'payOnline'])->middleware('throttle:sensitive-writes');
            Route::post('/stores/{store}/subscription/upgrade-requests/{upgradeRequest}/check', [SubscriptionUpgradeRequestController::class, 'checkOnline'])->middleware('throttle:30,1,plan-payment-check');
            // Cancel a free downgrade that waits for the current period to end.
            Route::delete('/stores/{store}/subscription/scheduled-change', [SubscriptionUpgradeRequestController::class, 'cancelScheduled']);
            // Items locked by the plan (never deleted): limits, the owner's swap, and a downgrade's preview.
            Route::get('/stores/{store}/plan-locks', [\App\Http\Controllers\Api\V1\PlanLockController::class, 'index']);
            Route::get('/stores/{store}/plan-locks/preview', [\App\Http\Controllers\Api\V1\PlanLockController::class, 'preview']);
            Route::post('/stores/{store}/plan-locks/{type}/{id}/unlock', [\App\Http\Controllers\Api\V1\PlanLockController::class, 'unlock'])
                ->whereIn('type', ['branch', 'staff', 'service'])->whereNumber('id');
            Route::put('/stores/{store}', [StoreController::class, 'update']);
        });

        // Admin Routes
        Route::prefix('admin')->middleware('role:admin')->group(function () {
            Route::get('/dashboard', [AdminDashboardController::class, 'overview']);
            Route::get('/system-health', [AdminDashboardController::class, 'systemHealth']);
            Route::get('/notifications', [\App\Http\Controllers\Api\V1\Admin\NotificationController::class, 'index']);
            Route::post('/notifications/mark-all-read', [\App\Http\Controllers\Api\V1\Admin\NotificationController::class, 'markAllRead']);
            Route::post('/notifications/{id}/read', [\App\Http\Controllers\Api\V1\Admin\NotificationController::class, 'markRead']);
            // Branch map-location checks (a new or moved branch stays off the public map until verified)
            Route::get('/branches', [\App\Http\Controllers\Api\V1\Admin\BranchVerificationController::class, 'index']);
            Route::put('/branches/{branch}/verify', [\App\Http\Controllers\Api\V1\Admin\BranchVerificationController::class, 'verify']);
            Route::put('/branches/{branch}/reject', [\App\Http\Controllers\Api\V1\Admin\BranchVerificationController::class, 'reject']);
            // Typed-in apparel names wait here before designs using them go public
            Route::get('/apparel-types', [\App\Http\Controllers\Api\V1\Admin\ApparelTypeController::class, 'index']);
            Route::put('/apparel-types/{apparelType}/approve', [\App\Http\Controllers\Api\V1\Admin\ApparelTypeController::class, 'approve']);
            Route::put('/apparel-types/{apparelType}/reject', [\App\Http\Controllers\Api\V1\Admin\ApparelTypeController::class, 'reject']);
            Route::get('/reports/subscriptions', [AdminDashboardController::class, 'subscriptionReport']);
            Route::get('/reports/subscriptions/plans/{plan}/stores', [AdminDashboardController::class, 'planStores']);
            Route::get('/reports/revenue', [AdminDashboardController::class, 'revenueReport']);
            Route::get('/upgrade-requests', [AdminSubscriptionUpgradeRequestController::class, 'index']);
            Route::get('/upgrade-requests/{upgradeRequest}/receipt', [AdminSubscriptionUpgradeRequestController::class, 'receipt']);
            Route::post('/upgrade-requests/{upgradeRequest}/approve', [AdminSubscriptionUpgradeRequestController::class, 'approve']);
            Route::post('/upgrade-requests/{upgradeRequest}/reject', [AdminSubscriptionUpgradeRequestController::class, 'reject']);

            // Payments: every GCash payment shops send SUTURA (Admin\PlatformPaymentController).
            Route::get('/payments', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'index']);
            Route::get('/payments/stats', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'stats']);
            Route::get('/payments/export', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'export'])->middleware('throttle:10,1,payments-export');
            Route::get('/payments/{payment}', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'show'])->whereNumber('payment');
            Route::get('/payments/{payment}/receipt', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'receipt'])->whereNumber('payment');
            Route::post('/payments/{payment}/approve', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'approve'])->whereNumber('payment')->middleware('throttle:sensitive-writes');
            Route::post('/payments/{payment}/reject', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'reject'])->whereNumber('payment')->middleware('throttle:sensitive-writes');
            // GCash paid online: send money back, or re-check a payment/refund still processing.
            Route::post('/payments/{payment}/refund', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'refund'])->whereNumber('payment')->middleware('throttle:sensitive-writes');
            Route::post('/payments/{payment}/sync', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'sync'])->whereNumber('payment')->middleware('throttle:30,1,payments-sync');
            Route::get('/payment-settings', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'settings']);
            Route::put('/payment-settings', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'updateSettings']);
            Route::post('/payment-settings/qr', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'uploadQr'])->middleware('throttle:uploads');
            Route::delete('/payment-settings/qr', [\App\Http\Controllers\Api\V1\Admin\PlatformPaymentController::class, 'deleteQr']);

            // Shop application review queue (documents stream from the
            // private disk through this controller only).
            Route::get('/store-applications', [AdminStoreApplicationController::class, 'index']);
            Route::get('/store-applications/{store}', [AdminStoreApplicationController::class, 'show']);
            Route::get('/store-applications/{store}/documents/{document}', [AdminStoreApplicationController::class, 'document'])
                ->where('document', '[a-z-]+[0-9]*');
            Route::put('/store-applications/{store}/approve', [AdminStoreApplicationController::class, 'approve']);
            Route::put('/store-applications/{store}/reject', [AdminStoreApplicationController::class, 'reject']);
            Route::post('/store-applications/{store}/reissue-credentials', [AdminStoreApplicationController::class, 'reissueCredentials']);
            Route::put('/store-applications/{store}/request-changes', [AdminStoreApplicationController::class, 'requestChanges']);

            Route::get('/accounts', [AdminAccountController::class, 'index']);
            Route::put('/accounts/{user}/suspend', [AdminAccountController::class, 'suspend']);
            Route::put('/accounts/{user}/reactivate', [AdminAccountController::class, 'reactivate']);

            Route::get('/audit-logs', [AdminAuditLogController::class, 'index']);

            Route::get('/stores', [AdminStoreController::class, 'index']);
            Route::get('/stores/map', [AdminStoreController::class, 'map']);
            Route::get('/stores/{store}', [AdminStoreController::class, 'show']); // details pop-up on Shops
            Route::put('/stores/{store}/approve', [AdminStoreController::class, 'approve']);
            Route::put('/stores/{store}/reject', [AdminStoreController::class, 'reject']);

            // Post-moderation (acts on "Report this product" tickets): warn →
            // hide one catalog design → hide the whole shop. Manual only.
            Route::post('/catalog-items/{catalogItem}/warn', [ModerationController::class, 'warnCatalogItem']);
            Route::put('/catalog-items/{catalogItem}/hide', [ModerationController::class, 'hideCatalogItem']);
            Route::put('/catalog-items/{catalogItem}/unhide', [ModerationController::class, 'unhideCatalogItem']);
            Route::put('/stores/{store}/hide', [ModerationController::class, 'hideStore']);
            Route::put('/stores/{store}/unhide', [ModerationController::class, 'unhideStore']);

            Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index']);
            Route::post('/subscription-plans', [SubscriptionPlanController::class, 'store']);
            Route::put('/subscription-plans/{subscriptionPlan}', [SubscriptionPlanController::class, 'update']);

            // Admin Support Ticket Management
            Route::get(TICKETS_ROUTE, [SupportTicketAdminController::class, 'index']);
            Route::get(TICKETS_DETAIL_ROUTE, [SupportTicketAdminController::class, 'show']);
            Route::post('/tickets/{ticket}/reply', [SupportTicketAdminController::class, 'reply']);
            Route::put('/tickets/{ticket}/status', [SupportTicketAdminController::class, 'updateStatus']);
        });
    });

    // Public Catalog & Store Profile
    // Store Discovery — search/filter/map feed (Objectives 3 & 4)
    Route::get('/public/stores', [StoreController::class, 'publicIndex']);
    Route::get('/public/uniform-types', [StoreController::class, 'publicUniformTypes']);
    // Minimal public profile (name/avatar only) — used when a customer taps
    // another reviewer's name/avatar on a catalog item's Ratings & Reviews
    // page. Own-account viewing bypasses this entirely on the frontend and
    // links straight to /account instead.
    Route::get('/public/users/{id}', [ProfileController::class, 'publicShow']);
    // Cross-store catalog showroom feed for the landing page's catalog grid
    Route::get('/public/catalog-items', [CatalogController::class, 'publicShowroom']);
    Route::get('/public/services', [ServiceController::class, 'publicShowroom']);
    Route::get('/public/stores/{store:slug}', [StoreController::class, 'publicProfile']);
    Route::get('/public/stores/{store:slug}/services', [ServiceController::class, 'publicIndex']);
    // Combo packages, public (search feed, a shop's packages, their ratings).
    Route::get('/public/service-packages', [ServicePackageController::class, 'publicShowroom']);
    Route::get('/public/stores/{store:slug}/service-packages', [ServicePackageController::class, 'publicIndex']);
    Route::get('/public/stores/{store:slug}/service-packages/{servicePackage}/reviews', [ServicePackageReviewController::class, 'publicIndex']);
    Route::get('/public/stores/{store:slug}/payment-methods', [\App\Http\Controllers\Api\V1\PaymentMethodController::class, 'publicIndex']);
    Route::get('/public/stores/{store:slug}/posts', [StorePostController::class, 'publicIndex']);
    Route::get('/public/stores/{store:slug}/reviews', [StoreReviewController::class, 'publicIndex']);
    Route::get('/stores/{store}/catalog', [CatalogController::class, 'index']);
    Route::get('/stores/{store}/catalog/{catalog}', [CatalogController::class, 'show']);
});
