<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Clinic Timezone
    |--------------------------------------------------------------------------
    |
    | Timestamps are stored in UTC. This is the wall-clock timezone the clinic
    | actually works in, used whenever an appointment time is presented to or
    | accepted from a user.
    |
    */

    'clinic_timezone' => env('BEAUTY_CLINIC_TIMEZONE', 'Asia/Hebron'),

    /*
    |--------------------------------------------------------------------------
    | Booking Rules
    |--------------------------------------------------------------------------
    |
    | booking_hold_minutes: how long a slot stays reserved while the patient
    | uploads a payment receipt before it is released back to the calendar.
    |
    | cancellation_window_hours: how far ahead of the appointment a patient may
    | still cancel on their own.
    |
    */

    'booking_hold_minutes' => env('BEAUTY_BOOKING_HOLD_MINUTES', 30),

    'cancellation_window_hours' => env('BEAUTY_CANCELLATION_WINDOW_HOURS', 24),

    /*
     * How many unpaid holds one patient may keep running at once. A hold
     * takes the slot off the calendar for everyone else, so without a cap a
     * single account could empty a doctor's week without paying for any of it.
     */
    'max_open_holds_per_patient' => env('BEAUTY_MAX_OPEN_HOLDS_PER_PATIENT', 2),

    /*
     * How far ahead the availability endpoint will look. Without a ceiling a
     * caller could ask for a year of slots in one request.
     */
    'max_booking_days_ahead' => env('BEAUTY_MAX_BOOKING_DAYS_AHEAD', 90),

    /*
     * How many times a patient may move one appointment themselves. Each move
     * is held to the same notice period as a cancellation.
     */
    'max_reschedules_per_appointment' => env('BEAUTY_MAX_RESCHEDULES_PER_APPOINTMENT', 2),

    /*
    |--------------------------------------------------------------------------
    | Automation
    |--------------------------------------------------------------------------
    |
    | Confirmed visits are marked completed on their own once the clinic day
    | they fell on is over, so they reach the doctor's income without anyone
    | pressing a button. Until then the doctor can mark a patient who never
    | came as a no-show, prompted by the daily summary.
    |
    | daily_summary_at: the clinic time the doctor is sent the day's visits.
    |
    | no_show_window_days: how long after the start time the clinic may still
    | record a no-show, even on a visit that was completed automatically.
    |
    | reminder_hours: how far ahead of a confirmed visit the patient is
    | reminded, once per value.
    |
    */

    'automation' => [
        'daily_summary_at' => env('BEAUTY_DAILY_SUMMARY_AT', '20:00'),
        'no_show_window_days' => env('BEAUTY_NO_SHOW_WINDOW_DAYS', 7),
        'reminder_hours' => [
            'day_before' => 24,
            'soon' => 2,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Waitlist
    |--------------------------------------------------------------------------
    |
    | A patient who finds a day full may ask to hear when a slot opens on it.
    | Everyone waiting on that doctor and day is told at once, and whoever
    | books first gets the slot.
    |
    */

    'waitlist' => [
        'max_entries_per_patient' => env('BEAUTY_WAITLIST_MAX_ENTRIES', 5),
    ],

    /*
     * Receipt numbers read BTY-{year}-{sequence}. The sequence restarts each
     * year, which is what makes the number useful to read out loud.
     */
    'receipt_number_prefix' => 'BTY',

    /*
    |--------------------------------------------------------------------------
    | Uploads
    |--------------------------------------------------------------------------
    |
    | disk: filesystem disk that holds publicly reachable uploads such as
    | service images. It must be linked with `php artisan storage:link`.
    |
    | image_max_kb / image_mimes: validation limits applied to every uploaded
    | image.
    |
    */

    'uploads' => [
        'disk' => env('BEAUTY_UPLOAD_DISK', 'public'),
        'service_image_directory' => 'services',
        'user_image_directory' => 'users',
        'image_max_kb' => 2048,
        'image_mimes' => ['jpg', 'jpeg', 'png', 'webp'],

        /*
         * Payment receipts and clinical photographs are not public files. The
         * private disk points at storage/app/private, which no web request can
         * reach by guessing a path, so these are served through a route that
         * checks the policy first.
         */
        'private_disk' => env('BEAUTY_PRIVATE_DISK', 'local'),
        'receipt_directory' => 'receipts',
        'consultation_directory' => 'consultations',
        'receipt_max_kb' => 4096,
        'receipt_mimes' => ['jpg', 'jpeg', 'png', 'pdf'],
        'consultation_image_max_files' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Patients
    |--------------------------------------------------------------------------
    |
    | max_age: upper bound used to sanity check a submitted birth date, so a
    | typo such as 1089 is rejected instead of stored.
    |
    */

    'patients' => [
        'max_age' => 120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Portals
    |--------------------------------------------------------------------------
    |
    | Each portal is a separate front end with its own sign-in. The URL is only
    | used to address password reset links, and falls back to app.frontend_url
    | while a front end has none of its own yet.
    |
    */

    'portals' => [
        'patient' => ['frontend_url' => env('PATIENT_FRONTEND_URL')],
        'clinic' => ['frontend_url' => env('CLINIC_FRONTEND_URL')],
        'admin' => ['frontend_url' => env('ADMIN_FRONTEND_URL')],
    ],

    /*
    |--------------------------------------------------------------------------
    | Subscriptions
    |--------------------------------------------------------------------------
    |
    | trial_days: how long a newly created doctor runs free before the first
    | payment is due.
    |
    | grace_days: how long a doctor keeps taking bookings after the end date
    | passes, so a late transfer does not take them out of the catalog.
    |
    */

    'subscriptions' => [
        'trial_days' => env('BEAUTY_TRIAL_DAYS', 14),
        'grace_days' => env('BEAUTY_GRACE_DAYS', 7),

        /*
         * The doctor is reminded this many days before the end date, so the
         * renewal receipt arrives before the grace period is needed.
         */
        'reminder_days' => env('BEAUTY_SUBSCRIPTION_REMINDER_DAYS', 7),

        /*
         * The most months one renewal receipt may pay for.
         */
        'max_renewal_months' => 12,

        'renewal_directory' => 'subscription-renewals',
    ],

    /*
    |--------------------------------------------------------------------------
    | Push notifications
    |--------------------------------------------------------------------------
    |
    | The VAPID keys themselves live in config/webpush.php. Without them push
    | is off and nothing below is used.
    |
    | allowed_hosts: the push services of the browsers we support. The server
    | posts to whatever address a subscription names, so an address on any
    | other host is refused. A subdomain of a listed host is accepted.
    |
    | max_devices_per_user: how many devices one account may register. The
    | least recently used is dropped when a new one would exceed it.
    |
    */

    'push' => [
        'allowed_hosts' => [
            'fcm.googleapis.com',                 // Chrome, Edge on Android, Samsung Internet, Opera, Brave
            'updates.push.services.mozilla.com',  // Firefox
            'notify.windows.com',                 // Edge on Windows
            'push.apple.com',                     // Safari on iOS, iPadOS and macOS
        ],
        'max_devices_per_user' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Clinic facts
    |--------------------------------------------------------------------------
    |
    | General information the assistant may quote. Prices, services and
    | doctors are read live from the database; these are the facts that live
    | nowhere else. Mirrors Frontend/src/config/clinic.js, whose values are
    | still placeholders to be confirmed with the clinic before launch.
    |
    */

    'clinic' => [
        'name' => 'عيادة بيوتي',
        'address' => env('BEAUTY_CLINIC_ADDRESS', 'شارع عمر المختار، برج فلسطين، الدور الثالث، حي الرمال، غزة.'),
        'phone' => env('BEAUTY_CLINIC_PHONE', '+970 11 234 5678'),
        'hours' => 'الأحد إلى الخميس 9 صباحاً حتى 9 مساءً، السبت 10 صباحاً حتى 6 مساءً، الجمعة مغلق.',
        'payment_methods' => 'تحويل إلى حساب بنك فلسطين أو محفظة جوال باي، ثم رفع صورة الإيصال من صفحة الدفع.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Assistant
    |--------------------------------------------------------------------------
    |
    | The chat assistant answering patients' questions. It runs on the free
    | tier of the Gemini API, whose terms let Google use what is sent to
    | improve its products, so the assistant is given no patient names, phone
    | numbers or medical records: only the question and the public catalog.
    |
    | daily_messages_per_user: shields the free quota from one busy account.
    | history_messages: how many earlier turns go with each question.
    |
    */

    'assistant' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-flash-lite-latest'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout_seconds' => env('GEMINI_TIMEOUT_SECONDS', 45),
        'max_output_tokens' => 1024,
        'history_messages' => 12,
        'max_message_length' => 1000,
        'daily_messages_per_user' => env('BEAUTY_ASSISTANT_DAILY_MESSAGES', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    |
    | Requests one user, or one address for a visitor, may make per minute
    | across the whole API. The sign in endpoints carry a tighter limit of
    | their own.
    |
    */

    'rate_limit_per_minute' => env('BEAUTY_RATE_LIMIT_PER_MINUTE', 120),

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    */

    'per_page' => 15,

    'max_per_page' => 100,

];
