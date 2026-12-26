<?php

namespace App\Http\Requests\Api\ShopVerification;

use Illuminate\Foundation\Http\FormRequest;

class StoreShopVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'shop_name' => ['required', 'string', 'max:150'],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy_m' => ['required', 'numeric', 'gt:0', 'max:100'],
            'captured_at' => ['required', 'date', 'before_or_equal:now'],
        ];
    }
}
