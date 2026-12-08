<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ApplicationStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDoctorApplicationRequest extends FormRequest
{
    /**
     * Anyone may apply. The admin decides.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * An address or number already on an account, or on an application still
     * waiting, is refused here, so the admin never approves something that
     * cannot become an account.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $pending = fn (string $column) => Rule::unique('doctor_applications', $column)
            ->where('status', ApplicationStatus::Pending->value);

        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:users,email', $pending('email')],
            'phone' => [
                'required',
                'string',
                'regex:/^\+?[0-9\s\-()]{7,20}$/',
                'max:20',
                'unique:users,phone',
                $pending('phone'),
            ],
            'specialty' => ['nullable', 'string', 'max:255'],
            'clinic_name' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'message' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Normalize the email so the unique rules stay case-insensitive.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(array_filter([
            'email' => is_string($this->input('email')) ? mb_strtolower(trim($this->input('email'))) : null,
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : null,
            'phone' => is_string($this->input('phone')) ? trim($this->input('phone')) : null,
        ], static fn (?string $value): bool => $value !== null));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'The phone field must be a valid phone number.',
            'email.unique' => 'This email is already registered or waiting for review.',
            'phone.unique' => 'This phone number is already registered or waiting for review.',
        ];
    }
}
