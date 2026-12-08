<?php

namespace App\Enums;

/**
 * What an in-app notification is telling its reader.
 *
 * The API sends the kind and the ids, not a sentence. The wording belongs to
 * the front end, which knows the reader's language.
 */
enum NotificationKind: string
{
    case AppointmentConfirmed = 'appointment.confirmed';
    case AppointmentCancelledByClinic = 'appointment.cancelled_by_clinic';
    case ConsultationOpened = 'consultation.opened';
    case ConsultationReplied = 'consultation.replied';
    case PaymentRejected = 'payment.rejected';
    case PaymentSubmitted = 'payment.submitted';
    case DailySummary = 'appointments.daily_summary';
    case AppointmentReminder = 'appointment.reminder';
    case AppointmentRescheduled = 'appointment.rescheduled';
    case WaitlistSlotAvailable = 'waitlist.slot_available';
    case SubscriptionExpiring = 'subscription.expiring';
    case SubscriptionRenewalSubmitted = 'subscription.renewal_submitted';
    case SubscriptionRenewalApproved = 'subscription.renewal_approved';
    case SubscriptionRenewalRejected = 'subscription.renewal_rejected';
    case DoctorApplicationSubmitted = 'doctor_application.submitted';
}
