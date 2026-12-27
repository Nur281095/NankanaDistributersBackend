<?php

namespace App\Services;

use App\Enums\SettingType;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class SettingsService
{
    private const CACHE_KEY = 'app.public_settings';

    private const CACHE_TTL_SECONDS = 3600;

    /** 24-hour HH:MM. */
    public const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/D';

    /**
     * Point settings that must be whole numbers above zero.
     *
     * @var list<string>
     */
    public const POSITIVE_KEYS = [
        'points_rupees_per_point',
        'points_redeem_value',
        'points_min_redeem',
        'points_first_order_bonus',
        'points_signup_bonus',
        'points_bonus_min_order',
    ];

    /**
     * Keys safe to expose via the public settings API.
     *
     * @var list<string>
     */
    public const PUBLIC_KEYS = [
        'business_name',
        'currency',
        'free_delivery_min_amount',
        'delivery_charges',
        'tax_percent',
        'min_order_amount',
        'customer_min_order_amount',
        'customer_delivery_charges',
        'customer_cod_max_amount',
        'order_cancel_limit_minutes',
        'cod_enabled',
        'jazzcash_enabled',
        'easypaisa_enabled',
        'shop_verification_required',
        'phone_verification_required',
        'block_guest_orders',
        'delivery_area_enforced',
        'delivery_cutoff_time',
        'support_phone',
        'support_whatsapp',
        'support_email',
    ];

    public function get(string $key, mixed $default = null): mixed
    {
        return Setting::getValue($key, $default);
    }

    /**
     * @return array<string, mixed>
     */
    public function publicSettings(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            $settings = [];

            foreach (self::PUBLIC_KEYS as $key) {
                $settings[$key] = match ($key) {
                    'free_delivery_min_amount' => $this->freeDeliveryMinAmount(),
                    'delivery_charges' => $this->deliveryCharges(),
                    'tax_percent' => (float) $this->taxPercent(),
                    'min_order_amount' => $this->minOrderAmount(),
                    'customer_min_order_amount' => $this->customerMinOrderAmount(),
                    'customer_delivery_charges' => $this->customerDeliveryCharges(),
                    'customer_cod_max_amount' => $this->customerCodMaxAmount(),
                    'order_cancel_limit_minutes' => $this->orderCancelLimitMinutes(),
                    'currency' => $this->currency(),
                    'delivery_cutoff_time' => $this->deliveryCutoffTime(),
                    default => Setting::getValue($key),
                };
            }

            return $settings;
        });
    }

    /**
     * Clears the public settings cache.
     *
     * Production: after changing Admin → Settings (esp. free_delivery_min_amount,
     * delivery_charges, or tax_percent), ensure this runs — Filament updates
     * already call it via updateValue(); call manually if settings were edited
     * outside that path (e.g. DB seed / tinker).
     */
    public function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function updateValue(Setting $setting, mixed $value): Setting
    {
        if ($setting->key === 'tax_percent') {
            $value = $this->normalizeTaxPercent($value, strict: true);
        }

        if ($setting->key === 'customer_markup_percent') {
            $value = trim((string) $value);

            if (preg_match('/^\d+(\.\d{1,2})?$/', $value) !== 1) {
                throw ValidationException::withMessages([
                    'value' => 'Customer markup percent must be 0 or more with up to 2 decimal places.',
                ]);
            }
        }

        if ($setting->key === 'delivery_cutoff_time') {
            $value = trim((string) $value);

            if (preg_match(self::TIME_PATTERN, $value) !== 1) {
                throw ValidationException::withMessages([
                    'value' => 'Enter the time as HH:MM (24-hour), for example 16:00.',
                ]);
            }
        }

        if (in_array($setting->key, self::POSITIVE_KEYS, true)
            && preg_match('/^[1-9]\d{0,6}$/', trim((string) $value)) !== 1) {
            throw ValidationException::withMessages([
                'value' => 'Enter a whole number from 1 to 9999999.',
            ]);
        }

        $setting->update([
            'value' => $this->serializeValue($setting->type, $value),
        ]);

        $this->clearCache();

        return $setting->fresh();
    }

    public function serializeValue(SettingType $type, mixed $value): string
    {
        return match ($type) {
            SettingType::Boolean => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            SettingType::Integer => (string) (int) $value,
            SettingType::Json => json_encode($value) ?: '{}',
            default => (string) $value,
        };
    }

    public function freeDeliveryMinAmount(): int
    {
        return (int) $this->get('free_delivery_min_amount', 1000);
    }

    public function deliveryCharges(): int
    {
        return (int) $this->get('delivery_charges', 0);
    }

    /**
     * Order tax rate as a 2-decimal percent string, e.g. "0.50".
     */
    public function taxPercent(): string
    {
        return $this->normalizeTaxPercent($this->get('tax_percent', '0.50'), strict: false);
    }

    public function minOrderAmount(): int
    {
        return (int) $this->get('min_order_amount', 0);
    }

    public function customerMinOrderAmount(): int
    {
        return (int) $this->get('customer_min_order_amount', 0);
    }

    public function customerDeliveryCharges(): int
    {
        return (int) $this->get('customer_delivery_charges', 0);
    }

    /** 0 = no limit. */
    public function customerCodMaxAmount(): int
    {
        return (int) $this->get('customer_cod_max_amount', 0);
    }

    public function orderCancelLimitMinutes(): int
    {
        return (int) $this->get('order_cancel_limit_minutes', 5);
    }

    /** Pakistan time, HH:MM. Orders placed after it are delivered the next day. */
    public function deliveryCutoffTime(): string
    {
        $raw = trim((string) $this->get('delivery_cutoff_time', '16:00'));

        return preg_match(self::TIME_PATTERN, $raw) === 1 ? $raw : '16:00';
    }

    public function currency(): string
    {
        return (string) $this->get('currency', 'PKR');
    }

    public function isCodEnabled(): bool
    {
        return (bool) $this->get('cod_enabled', true);
    }

    public function autoConfirmCod(): bool
    {
        return (bool) $this->get('auto_confirm_cod', false);
    }

    public function isJazzcashEnabled(): bool
    {
        return (bool) $this->get('jazzcash_enabled', false);
    }

    public function isEasypaisaEnabled(): bool
    {
        return (bool) $this->get('easypaisa_enabled', false);
    }

    public function isShopVerificationRequired(): bool
    {
        return (bool) $this->getOncePerRequest('shop_verification_required', false);
    }

    public function isPhoneVerificationRequired(): bool
    {
        return (bool) $this->getOncePerRequest('phone_verification_required', false);
    }

    public function isGuestOrderingBlocked(): bool
    {
        return (bool) $this->getOncePerRequest('block_guest_orders', false);
    }

    /** When on, every order needs a saved location inside the delivery area. */
    public function isDeliveryAreaEnforced(): bool
    {
        return (bool) $this->getOncePerRequest('delivery_area_enforced', false);
    }

    /** "0.00" means no markup. Never public: it would reveal shop prices. */
    public function customerMarkupPercent(): string
    {
        $raw = trim((string) $this->getOncePerRequest('customer_markup_percent', '0'));

        return preg_match('/^\d+(\.\d{1,2})?$/', $raw) === 1 ? bcadd($raw, '0', 2) : '0.00';
    }

    public function pointsEnabled(): bool
    {
        return (bool) $this->get('points_enabled', false);
    }

    public function pointsRupeesPerPoint(): int
    {
        return (int) $this->get('points_rupees_per_point', 100);
    }

    /** Rupees off the items total for one point. */
    public function pointsRedeemValue(): int
    {
        return (int) $this->get('points_redeem_value', 1);
    }

    public function pointsMinRedeem(): int
    {
        return (int) $this->get('points_min_redeem', 100);
    }

    public function pointsFirstOrderBonus(): int
    {
        return (int) $this->get('points_first_order_bonus', 50);
    }

    public function pointsSignupBonus(): int
    {
        return (int) $this->get('points_signup_bonus', 50);
    }

    public function pointsBonusMinOrder(): int
    {
        return (int) $this->get('points_bonus_min_order', 1000);
    }

    /** Audience settings are read for every product, so query them once per HTTP request. */
    private function getOncePerRequest(string $key, mixed $default): mixed
    {
        // Workers and tests reuse one request object, so never memoize there.
        if (app()->runningInConsole()) {
            return $this->get($key, $default);
        }

        $attributes = request()->attributes;

        if (! $attributes->has("_setting_{$key}")) {
            $attributes->set("_setting_{$key}", $this->get($key, $default));
        }

        return $attributes->get("_setting_{$key}");
    }

    private function normalizeTaxPercent(mixed $value, bool $strict): string
    {
        $raw = trim((string) $value);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $raw) !== 1) {
            if ($strict) {
                throw ValidationException::withMessages([
                    'value' => 'Order tax percent must be a number from 0 to 100 with up to 2 decimal places.',
                ]);
            }

            return '0.50';
        }

        if ((float) $raw > 100) {
            if ($strict) {
                throw ValidationException::withMessages([
                    'value' => 'Order tax percent must be between 0 and 100.',
                ]);
            }

            return '100.00';
        }

        return number_format((float) $raw, 2, '.', '');
    }
}
