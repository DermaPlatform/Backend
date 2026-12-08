<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class JoinWaitlistRequest extends FormRequest
{
    /**
     * Route access is already restricted to patients by the role middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The date is read on the clinic's calendar, from today up to the same
     * horizon the availability endpoint looks ahead to.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $today = CarbonImmutable::now(config('beauty.clinic_timezone'));

        return [
            'doctor_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where('role', UserRole::Doctor->value),
            ],
            'service_id' => ['required', 'integer', Rule::exists('services', 'id')->whereNull('deleted_at')],
            'date' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.$today->toDateString(),
                'before_or_equal:'.$today->addDays((int) config('beauty.max_booking_days_ahead'))->toDateString(),
            ],
        ];
    }
}
