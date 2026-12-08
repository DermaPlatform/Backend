<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreSubscriptionRenewalRequest extends FormRequest
{
    /**
     * Route access is already restricted to doctors by the role middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The receipt follows the same rules as a patient's payment receipt.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'months' => ['required', 'integer', 'min:1', 'max:'.config('beauty.subscriptions.max_renewal_months')],
            'receipt' => [
                'required',
                'file',
                'mimes:'.implode(',', config('beauty.uploads.receipt_mimes')),
                'max:'.config('beauty.uploads.receipt_max_kb'),
            ],
            'method' => ['nullable', 'string', 'max:50'],
            'reference' => ['nullable', 'string', 'max:100'],
        ];
    }
}
