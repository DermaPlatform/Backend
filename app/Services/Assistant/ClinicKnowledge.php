<?php

namespace App\Services\Assistant;

use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What the assistant knows about the platform, written out as plain text.
 *
 * Read fresh for every question, so a price the doctor changed this morning
 * is the price the assistant quotes. Only public facts go in: the catalog,
 * the doctors a visitor could browse anyway, and the booking rules.
 */
class ClinicKnowledge
{
    public function asText(): string
    {
        return implode("\n\n", [
            $this->clinic(),
            $this->policies(),
            $this->services(),
            $this->doctors(),
        ]);
    }

    private function clinic(): string
    {
        $clinic = config('beauty.clinic');

        return implode("\n", [
            '## Clinic',
            "Name: {$clinic['name']}",
            "Address: {$clinic['address']}",
            "Phone: {$clinic['phone']}",
            "Opening hours: {$clinic['hours']}",
            "How to pay: {$clinic['payment_methods']}",
        ]);
    }

    private function policies(): string
    {
        $holdMinutes = (int) config('beauty.booking_hold_minutes');
        $windowHours = (int) config('beauty.cancellation_window_hours');
        $moves = (int) config('beauty.max_reschedules_per_appointment');

        return implode("\n", [
            '## Booking rules',
            "- A new booking holds the slot for {$holdMinutes} minutes while the patient uploads the payment receipt; the clinic confirms it after checking the receipt.",
            "- Patients can cancel or move an appointment themselves up to {$windowHours} hours before it starts.",
            "- One appointment can be moved at most {$moves} times; the payment moves with it.",
            '- When a day is full, the patient can join its waitlist and is notified as soon as a slot opens.',
            '- Online consultations: the patient describes the case with photos and the doctor replies in writing.',
            '- Patients are reminded a day before and two hours before a confirmed appointment.',
        ]);
    }

    private function services(): string
    {
        $services = Service::query()
            ->with('category')
            ->where('is_active', true)
            ->withCatalogPricing()
            ->orderBy('category_id')
            ->orderBy('name')
            ->get()
            ->filter(fn (Service $service): bool => (int) $service->bookable_doctors_count > 0);

        $lines = $services
            ->groupBy(fn (Service $service): string => $service->category?->name ?? 'Other')
            ->map(fn (Collection $group, string $category): string => "### {$category}\n".$group
                ->map(fn (Service $service): string => sprintf(
                    '- [service_id %d] %s: from %s ₪. %s',
                    $service->id,
                    $service->name,
                    number_format((float) $service->starting_price, 0),
                    $service->description,
                ))
                ->implode("\n"));

        return "## Services (bookable now)\n".($lines->isEmpty() ? 'None at the moment.' : $lines->implode("\n"));
    }

    private function doctors(): string
    {
        $doctors = User::query()
            ->bookableDoctors()
            ->with(['doctorProfile', 'offeredServices' => fn ($query) => $query->wherePivot('is_active', true)])
            ->orderBy('name')
            ->get()
            ->filter(fn (User $doctor): bool => $doctor->offeredServices->isNotEmpty());

        $lines = $doctors->map(function (User $doctor): string {
            $services = $doctor->offeredServices
                ->map(fn (Service $service): string => sprintf(
                    '%s [service_id %d] (%s ₪, %d min)',
                    $service->name,
                    $service->id,
                    number_format((float) $service->pivot->price, 0),
                    $service->pivot->duration_minutes,
                ))
                ->implode('; ');

            $online = $doctor->doctorProfile?->accepts_online_consultations ? 'yes' : 'no';
            $specialty = $doctor->doctorProfile?->specialty ?? '-';

            return "- [doctor_id {$doctor->id}] {$doctor->name} | specialty: {$specialty} | online consultations: {$online} | services: {$services}";
        });

        return "## Doctors\n".($lines->isEmpty() ? 'None at the moment.' : $lines->implode("\n"));
    }
}
