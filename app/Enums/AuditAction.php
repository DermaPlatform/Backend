<?php

namespace App\Enums;

/**
 * The staff decisions the platform keeps a trail of.
 *
 * These are the moments money or access changes hands on a person's word:
 * a receipt confirmed by eye, an account opened or shut, a subscription
 * extended after a transfer nobody else saw.
 */
enum AuditAction: string
{
    case PaymentVerified = 'payment.verified';
    case PaymentRejected = 'payment.rejected';
    case AppointmentBookedByPhone = 'appointment.booked_by_phone';
    case AppointmentCancelledByClinic = 'appointment.cancelled_by_clinic';
    case AppointmentDurationChanged = 'appointment.duration_changed';
    case AppointmentCompleted = 'appointment.completed';
    case AppointmentMarkedNoShow = 'appointment.marked_no_show';
    case AccountCreated = 'account.created';
    case AccountActivated = 'account.activated';
    case AccountDeactivated = 'account.deactivated';
    case AccountPasswordReset = 'account.password_reset';
    case SubscriptionExtended = 'subscription.extended';
    case SubscriptionRenewalApproved = 'subscription.renewal_approved';
    case SubscriptionRenewalRejected = 'subscription.renewal_rejected';
    case DoctorApplicationApproved = 'doctor_application.approved';
    case DoctorApplicationRejected = 'doctor_application.rejected';
}
