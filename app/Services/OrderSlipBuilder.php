<?php

namespace App\Services;

use App\Enums\RedemptionStatus;
use App\Enums\RedemptionType;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;

class OrderSlipBuilder
{
    /**
     * Letterhead taken from the shop's sample bill.
     *
     * @var list<string>
     */
    private const BUSINESS_PHONES = [
        '0308-4777086',
        '0305-4139739',
    ];

    /**
     * @var list<string>
     */
    private const BUSINESS_ADDRESS = [
        'Near Boys Degree College, Purana',
        'Nankana, Nankana Sahib',
    ];

    public function __construct(
        private readonly SettingsService $settingsService,
    ) {}

    /**
     * @return array{
     *     business_name: string,
     *     business_phones: list<string>,
     *     business_address: list<string>,
     *     filename: string,
     *     order_number: string,
     *     placed_at: string,
     *     expected_delivery_date: string|null,
     *     created_by: string,
     *     customer_name: string,
     *     customer_phone: string,
     *     customer_address: string,
     *     notice: string|null,
     *     items: list<array{
     *         name: string,
     *         unit: string|null,
     *         quantity: int,
     *         unit_price: string,
     *         discount: string,
     *         line_total: string,
     *         is_out_of_stock: bool
     *     }>,
     *     total_items: int,
     *     subtotal: string,
     *     discount_amount: string,
     *     discount_points: int,
     *     gift: array{name: string, points: int}|null,
     *     delivery_charges: string|null,
     *     tax_percent: string,
     *     grand_total: string,
     *     refund_due: string|null
     * }
     */
    public function build(Order $order, ?Admin $admin = null): array
    {
        $order->loadMissing(['items.product', 'user']);

        $outOfStockCount = $order->items->where('is_out_of_stock', true)->count();
        $suppliedCount = $order->items->count() - $outOfStockCount;
        $notice = null;

        if ($outOfStockCount > 0 && $suppliedCount === 0) {
            $notice = 'Every item on this order is out of stock and will not be supplied.';
        } elseif ($outOfStockCount > 0) {
            $notice = 'Some items on this order will not be supplied.';
        }

        $redemption = $order->redemptions()
            ->where('status', '!=', RedemptionStatus::Returned)
            ->first();

        $delivery = (float) $order->delivery_charges;
        $refundDue = (float) $order->refund_due;

        return [
            'business_name' => $this->businessName(),
            'business_phones' => self::BUSINESS_PHONES,
            'business_address' => self::BUSINESS_ADDRESS,
            'filename' => $this->filename($order),
            'order_number' => $order->order_number,
            'placed_at' => $this->placedAt($order->created_at),
            'expected_delivery_date' => $order->expected_delivery_date?->format('d-m-Y'),
            'created_by' => filled($admin?->name) ? $admin->name : '-',
            'customer_name' => $order->customer_name,
            'customer_phone' => $this->phone($order->customer_phone),
            'customer_address' => $this->customerAddress($order),
            'notice' => $notice,
            'items' => $order->items
                ->values()
                ->map(fn (OrderItem $item): array => [
                    'name' => $item->product_name,
                    'unit' => $this->itemUnit($item),
                    'quantity' => $item->quantity,
                    'unit_price' => $this->amount($item->unit_price),
                    'discount' => '-',
                    'line_total' => $this->amount($item->total_price),
                    'is_out_of_stock' => (bool) $item->is_out_of_stock,
                ])
                ->all(),
            'total_items' => (int) $order->items
                ->where('is_out_of_stock', false)
                ->sum('quantity'),
            'subtotal' => $this->amount($order->subtotal),
            'discount_amount' => $this->amount($order->discount_amount),
            'discount_points' => $redemption?->type === RedemptionType::Discount ? $redemption->points : 0,
            'gift' => $redemption?->type === RedemptionType::Gift
                ? ['name' => (string) $redemption->reward_name, 'points' => $redemption->points]
                : null,
            'delivery_charges' => $delivery > 0 ? $this->amount($delivery) : null,
            'tax_percent' => $this->taxPercent($order->tax_percent),
            'grand_total' => $this->amount($order->grand_total),
            'refund_due' => $refundDue > 0 ? $this->amount($refundDue) : null,
        ];
    }

    public function businessName(): string
    {
        $name = $this->settingsService->get('business_name');

        return is_string($name) && $name !== '' ? $name : 'Al Basit Traders';
    }

    private function filename(Order $order): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $order->order_number) ?: 'order';

        return $safe.'.pdf';
    }

    private function placedAt(?Carbon $date): string
    {
        if ($date === null) {
            return '-';
        }

        return $date->timezone('Asia/Karachi')->format('d-m-Y H:i');
    }

    private function phone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return substr($digits, 0, 4).'-'.substr($digits, 4);
        }

        return $phone !== '' ? $phone : '-';
    }

    private function customerAddress(Order $order): string
    {
        $line = trim((string) $order->delivery_address);

        foreach ([$order->area, $order->city] as $part) {
            $part = trim((string) $part);

            if ($part === '') {
                continue;
            }

            if ($line === '') {
                $line = $part;

                continue;
            }

            if (! str_contains(mb_strtolower($line), mb_strtolower($part))) {
                $line .= ', '.$part;
            }
        }

        return $line !== '' ? $line : '-';
    }

    private function itemUnit(OrderItem $item): ?string
    {
        $unit = trim((string) $item->unit);

        if ($unit !== '') {
            return $unit;
        }

        // Orders created before unit snapshots were introduced can still show
        // their product's current unit when that product remains available.
        $currentUnit = trim((string) $item->product?->unit);

        return $currentUnit !== '' ? $currentUnit : null;
    }

    private function amount(mixed $amount): string
    {
        $formatted = number_format((float) $amount, 2, '.', '');

        if (str_ends_with($formatted, '.00')) {
            return substr($formatted, 0, -3);
        }

        return $formatted;
    }

    private function taxPercent(mixed $percent): string
    {
        $formatted = number_format((float) $percent, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.').'%';
    }
}
