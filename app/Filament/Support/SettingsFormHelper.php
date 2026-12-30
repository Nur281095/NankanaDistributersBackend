<?php

namespace App\Filament\Support;

class SettingsFormHelper
{
    /**
     * @var array<string, array{label: string, group: string, helper?: string, public?: bool}>
     */
    private const METADATA = [
        'business_name' => [
            'label' => 'Business name',
            'group' => 'Business',
            'helper' => 'Displayed in the app and customer communications.',
            'public' => true,
        ],
        'currency' => [
            'label' => 'Currency code',
            'group' => 'Business',
            'helper' => 'ISO currency code used for order totals.',
            'public' => true,
        ],
        'free_delivery_min_amount' => [
            'label' => 'Free delivery minimum',
            'group' => 'Delivery',
            'helper' => 'Orders at or above this subtotal receive free delivery.',
            'public' => true,
        ],
        'delivery_charges' => [
            'label' => 'Standard delivery charges',
            'group' => 'Delivery',
            'helper' => 'Applied when the free delivery threshold is not met. Use 0 for no delivery fee.',
            'public' => true,
        ],
        'delivery_area_enforced' => [
            'label' => 'Delivery area enforced',
            'group' => 'Delivery',
            'helper' => 'Every order needs a saved address location inside an active delivery zone, or an approved coverage request. With no active zone, only approved requests can order.',
            'public' => true,
        ],
        'delivery_cutoff_time' => [
            'label' => 'Same-day delivery cutoff',
            'group' => 'Delivery',
            'helper' => 'Pakistan time, 24-hour HH:MM. Orders placed after this time are delivered the next day.',
            'public' => true,
        ],
        'customer_markup_percent' => [
            'label' => 'Customer markup percent',
            'group' => 'Orders',
            'helper' => 'Added to the shop price for products without their own customer price. 0 to 500; 0 hides those products from customers.',
            'public' => false,
        ],
        'customer_delivery_charges' => [
            'label' => 'Customer delivery charges',
            'group' => 'Delivery',
            'helper' => 'Replaces the standard charges for customer accounts while shop verification is required. Use 0 for no delivery fee.',
            'public' => true,
        ],
        'tax_percent' => [
            'label' => 'Order tax percent',
            'group' => 'Orders',
            'helper' => 'Percent added on top of the item total plus delivery. Example: 0.5 is half a percent. Use 0 to turn tax off.',
            'public' => true,
        ],
        'min_order_amount' => [
            'label' => 'Minimum order amount',
            'group' => 'Orders',
            'helper' => 'Checkout is blocked when the cart subtotal is below this amount.',
            'public' => true,
        ],
        'customer_min_order_amount' => [
            'label' => 'Customer minimum order amount',
            'group' => 'Orders',
            'helper' => 'Minimum cart subtotal for customer accounts while shop verification is required. Use 0 for no minimum.',
            'public' => true,
        ],
        'customer_cod_max_amount' => [
            'label' => 'Customer COD maximum',
            'group' => 'Payments',
            'helper' => 'Largest order total a customer account can pay by cash on delivery while shop verification is required. Use 0 for no limit.',
            'public' => true,
        ],
        'order_cancel_limit_minutes' => [
            'label' => 'Customer cancel window (minutes)',
            'group' => 'Orders',
            'helper' => 'How long customers can cancel a received order after placement.',
            'public' => true,
        ],
        'cod_enabled' => [
            'label' => 'COD enabled',
            'group' => 'Payments',
            'helper' => 'Allow cash-on-delivery checkout in the mobile app.',
            'public' => true,
        ],
        'jazzcash_enabled' => [
            'label' => 'JazzCash enabled',
            'group' => 'Payments',
            'helper' => 'Show JazzCash as a payment option in the mobile app checkout.',
            'public' => true,
        ],
        'easypaisa_enabled' => [
            'label' => 'Easypaisa enabled',
            'group' => 'Payments',
            'helper' => 'Show Easypaisa as a payment option in the mobile app checkout.',
            'public' => true,
        ],
        'auto_confirm_cod' => [
            'label' => 'Auto-confirm COD payments',
            'group' => 'Payments',
            'helper' => 'Internal only. Marks COD orders as paid immediately on placement.',
            'public' => false,
        ],
        'shop_verification_required' => [
            'label' => 'Shop verification required',
            'group' => 'Orders',
            'helper' => 'Shop accounts need an approved shop to order. Guest orders are controlled by Block guest orders.',
            'public' => true,
        ],
        'phone_verification_required' => [
            'label' => 'Require phone verification',
            'group' => 'Orders',
            'helper' => 'Logged-in users must verify their phone (Firebase OTP or WhatsApp) before using the app or ordering. Guests are not affected. Turn on only after the updated app is released.',
            'public' => true,
        ],
        'block_guest_orders' => [
            'label' => 'Block guest orders',
            'group' => 'Orders',
            'helper' => 'Off: guests can order without an account; phone, shop and delivery area checks do not apply to them. On: orders require login.',
            'public' => false,
        ],
        'points_enabled' => [
            'label' => 'Loyalty points enabled',
            'group' => 'Loyalty points',
            'helper' => 'Verified shops earn and redeem points. Turning this off keeps balances; returns still work.',
            'public' => false,
        ],
        'points_rupees_per_point' => [
            'label' => 'Rupees per point earned',
            'group' => 'Loyalty points',
            'helper' => 'A shop earns 1 point for this many rupees of items on a delivered order.',
            'public' => false,
        ],
        'points_redeem_value' => [
            'label' => 'Rupees per point redeemed',
            'group' => 'Loyalty points',
            'helper' => 'Discount in rupees that 1 point gives.',
            'public' => false,
        ],
        'points_min_redeem' => [
            'label' => 'Minimum points to redeem',
            'group' => 'Loyalty points',
            'helper' => 'A shop needs at least this balance to redeem.',
            'public' => false,
        ],
        'points_first_order_bonus' => [
            'label' => 'First order bonus points',
            'group' => 'Loyalty points',
            'helper' => 'Given once per shop on the first qualifying delivered order.',
            'public' => false,
        ],
        'points_signup_bonus' => [
            'label' => 'Signup bonus points',
            'group' => 'Loyalty points',
            'helper' => 'Given once to a new shop account when it registers.',
            'public' => false,
        ],
        'points_bonus_min_order' => [
            'label' => 'First order bonus minimum',
            'group' => 'Loyalty points',
            'helper' => 'Smallest order subtotal that earns the first order bonus.',
            'public' => false,
        ],
        'support_phone' => [
            'label' => 'Support phone',
            'group' => 'Support',
            'helper' => 'Customer support phone number shown in the app.',
            'public' => true,
        ],
        'support_whatsapp' => [
            'label' => 'Support WhatsApp',
            'group' => 'Support',
            'helper' => 'WhatsApp number used for the floating support button.',
            'public' => true,
        ],
        'support_email' => [
            'label' => 'Support email',
            'group' => 'Support',
            'helper' => 'Customer support email shown in the app.',
            'public' => true,
        ],
    ];

    public static function label(string $key): string
    {
        return self::METADATA[$key]['label'] ?? str_replace('_', ' ', ucwords($key, '_'));
    }

    public static function group(string $key): string
    {
        return self::METADATA[$key]['group'] ?? 'General';
    }

    public static function helper(string $key): ?string
    {
        return self::METADATA[$key]['helper'] ?? null;
    }

    public static function isPublic(string $key): bool
    {
        return self::METADATA[$key]['public'] ?? false;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::METADATA);
    }

    /**
     * @return list<string>
     */
    public static function groups(): array
    {
        return array_values(array_unique(array_map(
            fn (string $key): string => self::group($key),
            array_keys(self::METADATA),
        )));
    }
}
