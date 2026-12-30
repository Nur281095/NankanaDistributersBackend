<?php

namespace App\Filament\Support;

class SettingsFormHelper
{
    /**
     * Tab (group) => section => setting keys, in display order.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const GROUPS = [
        'Orders' => [
            'Who can order' => [
                'block_guest_orders',
                'phone_verification_required',
                'shop_verification_required',
            ],
            'Order limits' => [
                'min_order_amount',
                'customer_min_order_amount',
                'order_cancel_limit_minutes',
            ],
            'Tax and pricing' => [
                'tax_percent',
                'customer_markup_percent',
            ],
        ],
        'Delivery' => [
            'Delivery area' => [
                'delivery_area_enforced',
            ],
            'Charges' => [
                'delivery_charges',
                'free_delivery_min_amount',
                'customer_delivery_charges',
            ],
            'Timing' => [
                'delivery_cutoff_time',
            ],
        ],
        'Loyalty points' => [
            'Loyalty programme' => [
                'points_enabled',
            ],
            'Earning points' => [
                'points_rupees_per_point',
                'points_signup_bonus',
                'points_first_order_bonus',
                'points_bonus_min_order',
            ],
            'Redeeming points' => [
                'points_redeem_value',
                'points_min_redeem',
            ],
        ],
        'Payments' => [
            'Cash on delivery' => [
                'cod_enabled',
                'auto_confirm_cod',
                'customer_cod_max_amount',
            ],
            'Mobile wallets' => [
                'jazzcash_enabled',
                'easypaisa_enabled',
            ],
        ],
        'Business' => [
            'Business details' => [
                'business_name',
                'currency',
            ],
        ],
        'Support' => [
            'Contact details' => [
                'support_phone',
                'support_whatsapp',
                'support_email',
            ],
        ],
    ];

    /**
     * @var array<string, array{label: string, helper: string, suffix?: string}>
     */
    private const METADATA = [
        'business_name' => [
            'label' => 'Business name',
            'helper' => 'Shown in the app and in messages to customers.',
        ],
        'currency' => [
            'label' => 'Currency code',
            'helper' => 'Used for order totals, for example PKR.',
        ],
        'free_delivery_min_amount' => [
            'label' => 'Free delivery from',
            'helper' => 'Orders of this amount or more are delivered free.',
            'suffix' => 'Rs',
        ],
        'delivery_charges' => [
            'label' => 'Delivery charge',
            'helper' => 'Charged below the free delivery amount. 0 means free.',
            'suffix' => 'Rs',
        ],
        'delivery_area_enforced' => [
            'label' => 'Delivery area enforced',
            'helper' => 'Only orders from inside your delivery zones are accepted.',
        ],
        'delivery_cutoff_time' => [
            'label' => 'Same-day delivery cutoff',
            'helper' => 'Pakistan time. Later orders are delivered the next day.',
            'suffix' => 'HH:MM',
        ],
        'customer_markup_percent' => [
            'label' => 'Customer price markup',
            'helper' => 'Added to shop price when a product has no customer price. 0 hides those products.',
            'suffix' => '%',
        ],
        'customer_delivery_charges' => [
            'label' => 'Customer delivery charge',
            'helper' => 'For customer accounts while shop verification is on. 0 means free.',
            'suffix' => 'Rs',
        ],
        'tax_percent' => [
            'label' => 'Order tax percent',
            'helper' => 'Added to items plus delivery. 0 turns tax off.',
            'suffix' => '%',
        ],
        'min_order_amount' => [
            'label' => 'Minimum order amount',
            'helper' => 'Smaller carts cannot check out.',
            'suffix' => 'Rs',
        ],
        'customer_min_order_amount' => [
            'label' => 'Customer minimum order',
            'helper' => 'For customer accounts while shop verification is on. 0 means no minimum.',
            'suffix' => 'Rs',
        ],
        'customer_cod_max_amount' => [
            'label' => 'Customer cash on delivery limit',
            'helper' => 'For customer accounts while shop verification is on. 0 means no limit.',
            'suffix' => 'Rs',
        ],
        'order_cancel_limit_minutes' => [
            'label' => 'Customer cancel window',
            'helper' => 'How long after ordering a customer can still cancel.',
            'suffix' => 'minutes',
        ],
        'cod_enabled' => [
            'label' => 'Cash on delivery',
            'helper' => 'Let buyers pay when the order arrives.',
        ],
        'jazzcash_enabled' => [
            'label' => 'JazzCash',
            'helper' => 'Show JazzCash at checkout.',
        ],
        'easypaisa_enabled' => [
            'label' => 'Easypaisa',
            'helper' => 'Show Easypaisa at checkout.',
        ],
        'auto_confirm_cod' => [
            'label' => 'Mark cash orders paid at once',
            'helper' => 'Cash on delivery orders count as paid when placed.',
        ],
        'shop_verification_required' => [
            'label' => 'Shop verification required',
            'helper' => 'Shop accounts need an approved shop to use the app.',
        ],
        'phone_verification_required' => [
            'label' => 'Require phone verification',
            'helper' => 'Logged-in users must verify their phone to use the app.',
        ],
        'block_guest_orders' => [
            'label' => 'Block guest orders',
            'helper' => 'Only logged-in users can order.',
        ],
        'points_enabled' => [
            'label' => 'Loyalty points enabled',
            'helper' => 'Verified shops earn and redeem points. Balances are kept when off.',
        ],
        'points_rupees_per_point' => [
            'label' => 'Spend to earn 1 point',
            'helper' => 'Item value on a delivered order that earns one point.',
            'suffix' => 'Rs',
        ],
        'points_redeem_value' => [
            'label' => 'Value of 1 point',
            'helper' => 'Discount one point gives.',
            'suffix' => 'Rs',
        ],
        'points_min_redeem' => [
            'label' => 'Minimum points to redeem',
            'helper' => 'A shop needs this many points before redeeming.',
            'suffix' => 'points',
        ],
        'points_first_order_bonus' => [
            'label' => 'First order bonus',
            'helper' => 'Given once, on a shop’s first qualifying delivered order.',
            'suffix' => 'points',
        ],
        'points_signup_bonus' => [
            'label' => 'Signup bonus',
            'helper' => 'Given once when a new shop account registers.',
            'suffix' => 'points',
        ],
        'points_bonus_min_order' => [
            'label' => 'First order bonus minimum',
            'helper' => 'Smallest order that earns the first order bonus.',
            'suffix' => 'Rs',
        ],
        'support_phone' => [
            'label' => 'Support phone',
            'helper' => 'Shown in the app.',
        ],
        'support_whatsapp' => [
            'label' => 'Support WhatsApp',
            'helper' => 'Used by the WhatsApp support button.',
        ],
        'support_email' => [
            'label' => 'Support email',
            'helper' => 'Shown in the app.',
        ],
    ];

    public static function label(string $key): string
    {
        return self::METADATA[$key]['label'] ?? str_replace('_', ' ', ucwords($key, '_'));
    }

    public static function helper(string $key): ?string
    {
        return self::METADATA[$key]['helper'] ?? null;
    }

    public static function suffix(string $key): ?string
    {
        return self::METADATA[$key]['suffix'] ?? null;
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public static function groups(): array
    {
        return self::GROUPS;
    }
}
