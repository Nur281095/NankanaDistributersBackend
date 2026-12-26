<?php

namespace App\Http\Requests\Api\Auth;

use App\Enums\AccountType;
use App\Enums\CustomerArea;
use App\Rules\PakistanPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => PakistanPhoneNumber::normalize($this->input('phone'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => [
                'required',
                'string',
                'max:20',
                new PakistanPhoneNumber,
                Rule::unique('users', 'phone')->whereNull('deleted_at'),
            ],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('users', 'email')->whereNull('deleted_at'),
            ],
            'area' => ['sometimes', 'required', 'string', Rule::enum(CustomerArea::class)],
            'account_type' => ['sometimes', 'required', 'string', Rule::enum(AccountType::class)],
            'shop_name' => ['required_if:account_type,shop', 'nullable', 'string', 'max:150'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers(), 'confirmed'],
        ];
    }
}
