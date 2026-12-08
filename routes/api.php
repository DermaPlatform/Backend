<?php

use App\Enums\Portal;
use App\Http\Controllers\Api\V1\AdminAuditLogController;
use App\Http\Controllers\Api\V1\AdminAuthController;
use App\Http\Controllers\Api\V1\AdminCategoryController;
use App\Http\Controllers\Api\V1\AdminDoctorApplicationController;
use App\Http\Controllers\Api\V1\AdminDoctorController;
use App\Http\Controllers\Api\V1\AdminSecretaryController;
use App\Http\Controllers\Api\V1\AdminServiceController;
use App\Http\Controllers\Api\V1\AdminSubscriptionController;
use App\Http\Controllers\Api\V1\AdminSubscriptionRenewalController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AppointmentReceiptController;
use App\Http\Controllers\Api\V1\AssistantController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AvailabilityController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\ClinicAuthController;
use App\Http\Controllers\Api\V1\ConsultationController;
use App\Http\Controllers\Api\V1\DoctorApplicationController;
use App\Http\Controllers\Api\V1\DoctorController;
use App\Http\Controllers\Api\V1\DoctorIncomeController;
use App\Http\Controllers\Api\V1\DoctorOfferingController;
use App\Http\Controllers\Api\V1\DoctorPreferenceController;
use App\Http\Controllers\Api\V1\DoctorSubscriptionController;
use App\Http\Controllers\Api\V1\MedicalNoteController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PatientAuthController;
use App\Http\Controllers\Api\V1\PaymentReviewController;
use App\Http\Controllers\Api\V1\PrivateFileController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Api\V1\StaffAppointmentController;
use App\Http\Controllers\Api\V1\StaffPatientController;
use App\Http\Controllers\Api\V1\StaffPaymentController;
use App\Http\Controllers\Api\V1\StaffScheduleController;
use App\Http\Controllers\Api\V1\StaffScheduleExceptionController;
use App\Http\Controllers\Api\V1\WaitlistController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API V1 Routes
|--------------------------------------------------------------------------
|
| Everything the platform exposes lives under v1. Sprint 2 originally shipped
| under a separate v2 prefix, but adding new resources is not a breaking change
| for existing clients, so the catalog, profile and admin routes were folded
| back in here alongside auth.
|
*/

Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function (): void {

    /*
    |----------------------------------------------------------------------
    | Authentication (Sprint 1)
    |----------------------------------------------------------------------
    |
    | One door per front end. Each issues a token stamped with its portal, so
    | a session opened in the patient app cannot be replayed against the back
    | office even if the token leaks. Signing in is the only part that differs:
    | reading the session, logging out and consuming a reset token are shared.
    |
    */
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::middleware('throttle:auth')->group(function (): void {
            Route::post('/register', [PatientAuthController::class, 'register'])->name('register');
            Route::post('/login', [PatientAuthController::class, 'login'])->name('login');
            Route::post('/forgot-password', [PatientAuthController::class, 'forgotPassword'])
                ->name('password.forgot');
            Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.reset');
        });

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::get('/me', [AuthController::class, 'me'])->name('me');
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
            Route::post('/logout-all', [AuthController::class, 'logoutAll'])->name('logout-all');
        });
    });

    /*
     * The clinic dashboard, run by the doctor. The secretary role is switched
     * off, so this door admits doctors only.
     */
    Route::prefix('clinic/auth')->name('clinic.auth.')->middleware('throttle:auth')->group(function (): void {
        Route::post('/login', [ClinicAuthController::class, 'login'])->name('login');
        Route::post('/forgot-password', [ClinicAuthController::class, 'forgotPassword'])->name('password.forgot');
    });

    /*
     * The back office. No registration and no public surface of any kind.
     */
    Route::prefix('admin/auth')->name('admin.auth.')->middleware('throttle:auth')->group(function (): void {
        Route::post('/login', [AdminAuthController::class, 'login'])->name('login');
        Route::post('/forgot-password', [AdminAuthController::class, 'forgotPassword'])->name('password.forgot');
    });

    /*
    |----------------------------------------------------------------------
    | Public catalog (US-005)
    |----------------------------------------------------------------------
    */
    Route::get('/categories', [CatalogController::class, 'categories'])->name('categories.index');
    Route::get('/services', [CatalogController::class, 'services'])->name('services.index');
    Route::get('/services/{service}', [CatalogController::class, 'show'])->name('services.show');

    /*
    |----------------------------------------------------------------------
    | Patient profile (US-006)
    |----------------------------------------------------------------------
    */
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::post('/profile/image', [ProfileController::class, 'updateImage'])->name('profile.image.update');
        Route::delete('/profile/image', [ProfileController::class, 'destroyImage'])->name('profile.image.destroy');
    });

    /*
    |----------------------------------------------------------------------
    | Doctor availability (US-009)
    |----------------------------------------------------------------------
    |
    | Public on purpose. A visitor comparing doctors needs to see the calendar
    | before deciding whether registering is worth it.
    |
    */
    Route::get('/doctors', [DoctorController::class, 'index'])->name('doctors.index');
    Route::get('/doctors/{doctor}', [DoctorController::class, 'show'])->name('doctors.show');
    Route::get('/doctors/{doctor}/availability', AvailabilityController::class)->name('doctors.availability');

    /*
    |----------------------------------------------------------------------
    | Joining as a doctor
    |----------------------------------------------------------------------
    |
    | Public, and held to the sign in rate limit: anyone may apply, and the
    | admins review before any account exists.
    |
    */
    Route::post('/doctor-applications', [DoctorApplicationController::class, 'store'])
        ->middleware('throttle:auth')
        ->name('doctor-applications.store');

    /*
    |----------------------------------------------------------------------
    | Assistant
    |----------------------------------------------------------------------
    |
    | The patient's chat assistant. Patients only, and held to its own rate
    | limit on top of a daily allowance, since every message spends shared
    | free quota on the AI service.
    |
    */
    Route::middleware(['auth:sanctum', Portal::middlewareAllowing(Portal::Patient), 'role:patient'])
        ->prefix('assistant')
        ->name('assistant.')
        ->group(function (): void {
            Route::get('/messages', [AssistantController::class, 'index'])->name('messages.index');
            Route::post('/messages', [AssistantController::class, 'store'])
                ->middleware('throttle:assistant')
                ->name('messages.store');
            Route::post('/reset', [AssistantController::class, 'reset'])->name('reset');
        });

    /*
    |----------------------------------------------------------------------
    | Waitlist
    |----------------------------------------------------------------------
    |
    | A patient asks to hear when a slot opens on a full day.
    |
    */
    Route::middleware(['auth:sanctum', Portal::middlewareAllowing(Portal::Patient), 'role:patient'])
        ->prefix('waitlist')
        ->name('waitlist.')
        ->group(function (): void {
            Route::get('/', [WaitlistController::class, 'index'])->name('index');
            Route::post('/', [WaitlistController::class, 'store'])->name('store');
            Route::delete('/{entry}', [WaitlistController::class, 'destroy'])->name('destroy');
        });

    /*
    |----------------------------------------------------------------------
    | Booking, payment and consultations (US-010, US-012, US-013, US-014)
    |----------------------------------------------------------------------
    */
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/appointments', [AppointmentController::class, 'index'])->name('appointments.index');
        Route::post('/appointments', [AppointmentController::class, 'store'])->name('appointments.store');
        Route::get('/appointments/{appointment}', [AppointmentController::class, 'show'])->name('appointments.show');
        Route::post('/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])
            ->name('appointments.reschedule');
        Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])
            ->name('appointments.cancel');
        Route::post('/appointments/{appointment}/payment-receipt', [AppointmentReceiptController::class, 'store'])
            ->name('appointments.receipt.store');
        Route::get('/appointments/{appointment}/payment-receipt', [PrivateFileController::class, 'receipt'])
            ->name('appointments.receipt.show');

        Route::get('/consultations', [ConsultationController::class, 'index'])->name('consultations.index');
        Route::post('/consultations', [ConsultationController::class, 'store'])->name('consultations.store');
        Route::get('/consultations/{consultation}', [ConsultationController::class, 'show'])
            ->name('consultations.show');
        Route::post('/consultations/{consultation}/payment-receipt', [ConsultationController::class, 'storeReceipt'])
            ->name('consultations.receipt.store');
        Route::post('/consultations/{consultation}/messages', [ConsultationController::class, 'storeMessage'])
            ->name('consultations.messages.store');
        Route::get(
            '/consultations/{consultation}/attachments/{attachment}',
            [PrivateFileController::class, 'consultationAttachment']
        )->name('consultations.attachments.show');

        /*
         * Receipt review is staff work, so a patient token is turned away at
         * the door. Which staff member may touch which receipt stays with the
         * policy: a doctor and their secretary both belong here, but only for
         * their own patients.
         */
        Route::get('/payments/{payment}/receipt', [PrivateFileController::class, 'paymentReceipt'])
            ->name('payments.receipt.show');

        /*
         * A renewal receipt is read by the doctor who sent it and by the
         * admin reviewing it; the policy decides between the two.
         */
        Route::get('/subscription-renewals/{renewal}/receipt', [PrivateFileController::class, 'renewalReceipt'])
            ->name('subscription-renewals.receipt.show');

        Route::middleware(Portal::middlewareAllowing(Portal::Clinic, Portal::Admin))->group(function (): void {
            Route::post('/payments/{payment}/verify', [PaymentReviewController::class, 'verify'])
                ->name('payments.verify');
            Route::post('/payments/{payment}/reject', [PaymentReviewController::class, 'reject'])
                ->name('payments.reject');
        });
    });

    /*
    |----------------------------------------------------------------------
    | Clinic operations (US-013, US-014, US-015, US-016, US-026)
    |----------------------------------------------------------------------
    |
    | Shared by the doctor, their secretary and the admin. The role decides
    | which clinic each request works on; see StaffController. Reading the
    | calendar itself stays on GET /appointments, which is already scoped.
    |
    */
    Route::middleware([
        'auth:sanctum',
        Portal::middlewareAllowing(Portal::Clinic, Portal::Admin),
        'role:doctor,secretary,admin',
    ])
        ->prefix('staff')
        ->name('staff.')
        ->group(function (): void {
            Route::get('/patients', [StaffPatientController::class, 'index'])->name('patients.index');
            Route::get('/payments', [StaffPaymentController::class, 'index'])->name('payments.index');

            Route::post('/appointments/{appointment}/cancel', [StaffAppointmentController::class, 'cancel'])
                ->name('appointments.cancel');
            Route::patch('/appointments/{appointment}/duration', [StaffAppointmentController::class, 'updateDuration'])
                ->name('appointments.duration');
            Route::post('/appointments/{appointment}/complete', [StaffAppointmentController::class, 'complete'])
                ->name('appointments.complete');
            Route::post('/appointments/{appointment}/no-show', [StaffAppointmentController::class, 'noShow'])
                ->name('appointments.no-show');

            Route::apiResource('schedules', StaffScheduleController::class)->except('show');
            Route::apiResource('schedule-exceptions', StaffScheduleExceptionController::class)
                ->only(['index', 'store', 'destroy'])
                ->parameters(['schedule-exceptions' => 'exception']);
        });

    /*
    |----------------------------------------------------------------------
    | Doctor tools (US-020, US-027)
    |----------------------------------------------------------------------
    |
    | The doctor's own business: what they offer, whether they take new
    | work, what they earned, and their clinical notes. A secretary shares
    | the clinic portal but none of this.
    |
    */
    Route::middleware(['auth:sanctum', Portal::middlewareAllowing(Portal::Clinic), 'role:doctor'])
        ->prefix('doctor')
        ->name('doctor.')
        ->group(function (): void {
            Route::get('/services', [DoctorOfferingController::class, 'index'])->name('services.index');
            Route::put('/services/{service}', [DoctorOfferingController::class, 'update'])->name('services.update');

            Route::get('/preferences', [DoctorPreferenceController::class, 'show'])->name('preferences.show');
            Route::put('/preferences', [DoctorPreferenceController::class, 'update'])->name('preferences.update');

            Route::get('/income', DoctorIncomeController::class)->name('income');

            Route::get('/subscription', [DoctorSubscriptionController::class, 'show'])->name('subscription.show');
            Route::post('/subscription/renewals', [DoctorSubscriptionController::class, 'storeRenewal'])
                ->name('subscription.renewals.store');

            Route::get('/appointments/{appointment}/medical-note', [MedicalNoteController::class, 'show'])
                ->name('medical-notes.show');
            Route::put('/appointments/{appointment}/medical-note', [MedicalNoteController::class, 'update'])
                ->name('medical-notes.update');
            Route::get('/patients/{patient}/history', [MedicalNoteController::class, 'history'])
                ->name('patients.history');
        });

    /*
    |----------------------------------------------------------------------
    | In-app notifications
    |----------------------------------------------------------------------
    */
    Route::middleware('auth:sanctum')->prefix('notifications')->name('notifications.')->group(function (): void {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::post('/read-all', [NotificationController::class, 'markAllRead'])->name('read-all');
        Route::post('/{notification}/read', [NotificationController::class, 'markRead'])->name('read');
    });

    /*
    |----------------------------------------------------------------------
    | Push subscriptions
    |----------------------------------------------------------------------
    |
    | The devices a user wants those same notifications delivered to while
    | the application is closed. Open to every signed in role: who is
    | notified about what is decided where the notification is sent, not
    | here.
    |
    */
    Route::middleware('auth:sanctum')
        ->prefix('push-subscriptions')
        ->name('push-subscriptions.')
        ->group(function (): void {
            Route::get('/vapid-key', [PushSubscriptionController::class, 'vapidKey'])->name('vapid-key');
            Route::post('/', [PushSubscriptionController::class, 'store'])->name('store');
            Route::delete('/', [PushSubscriptionController::class, 'destroy'])->name('destroy');
        });

    /*
    |----------------------------------------------------------------------
    | Admin portal (US-007, US-008)
    |----------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', Portal::middlewareAllowing(Portal::Admin), 'role:admin'])
        ->prefix('admin')
        ->name('admin.')
        ->group(function (): void {
            Route::apiResource('categories', AdminCategoryController::class);

            Route::post('/services/{service}/toggle-active', [AdminServiceController::class, 'toggleActive'])
                ->name('services.toggle-active');

            Route::post('/services/{service}/image', [AdminServiceController::class, 'updateImage'])
                ->name('services.image.update');
            Route::delete('/services/{service}/image', [AdminServiceController::class, 'destroyImage'])
                ->name('services.image.destroy');
            Route::apiResource('services', AdminServiceController::class);

            /*
             * Staff accounts (US-025). No destroy: appointments and payments
             * point at these users, so an account is deactivated, not deleted.
             */
            Route::post('/doctors/{doctor}/toggle-active', [AdminDoctorController::class, 'toggleActive'])
                ->name('doctors.toggle-active');
            Route::apiResource('doctors', AdminDoctorController::class)->except('destroy');

            Route::get('/subscriptions', [AdminSubscriptionController::class, 'index'])
                ->name('subscriptions.index');
            Route::post('/doctors/{doctor}/extend-subscription', [AdminSubscriptionController::class, 'extend'])
                ->name('doctors.extend-subscription');

            Route::get('/subscription-renewals', [AdminSubscriptionRenewalController::class, 'index'])
                ->name('subscription-renewals.index');
            Route::post('/subscription-renewals/{renewal}/approve', [AdminSubscriptionRenewalController::class, 'approve'])
                ->name('subscription-renewals.approve');
            Route::post('/subscription-renewals/{renewal}/reject', [AdminSubscriptionRenewalController::class, 'reject'])
                ->name('subscription-renewals.reject');

            Route::get('/doctor-applications', [AdminDoctorApplicationController::class, 'index'])
                ->name('doctor-applications.index');
            Route::post('/doctor-applications/{application}/approve', [AdminDoctorApplicationController::class, 'approve'])
                ->name('doctor-applications.approve');
            Route::post('/doctor-applications/{application}/reject', [AdminDoctorApplicationController::class, 'reject'])
                ->name('doctor-applications.reject');

            /*
             * The secretary role is switched off, so no new account can be
             * made. Existing ones stay listable and can still be deactivated.
             */
            Route::get('/doctors/{doctor}/secretaries', [AdminSecretaryController::class, 'index'])
                ->name('doctors.secretaries.index');
            Route::put('/secretaries/{secretary}', [AdminSecretaryController::class, 'update'])
                ->name('secretaries.update');
            Route::post('/secretaries/{secretary}/toggle-active', [AdminSecretaryController::class, 'toggleActive'])
                ->name('secretaries.toggle-active');

            Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->name('audit-logs.index');
        });
});
