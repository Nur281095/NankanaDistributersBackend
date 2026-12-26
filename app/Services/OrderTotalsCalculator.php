<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Models\User;

/**
 * Shared cart/checkout totals: subtotal, delivery, and order tax.
 */
class OrderTotalsCalculator
{
    public function __construct(
        private readonly SettingsService $settingsService,
    ) {}

    /**
     * @param  list<array{line_total: string|float|int}>|iterable<mixed>  $lines
     * @return array{
     *     subtotal: string,
     *     delivery_charges: string,
     *     discount_amount: string,
     *     tax_percent: string,
     *     tax_amount: string,
     *     grand_total: string,
     *     free_delivery_applied: bool,
     *     free_delivery_min_amount: int
     * }
     */
    public function fromLineTotals(iterable $lines, ?AccountType $accountType = null): array
    {
        $subtotal = '0.00';

        foreach ($lines as $line) {
            $lineTotal = is_array($line)
                ? ($line['line_total'] ?? '0')
                : '0';
            $subtotal = bcadd($subtotal, (string) $lineTotal, 2);
        }

        return $this->fromSubtotal($subtotal, accountType: $accountType);
    }

    /**
     * @return array{
     *     subtotal: string,
     *     delivery_charges: string,
     *     discount_amount: string,
     *     tax_percent: string,
     *     tax_amount: string,
     *     grand_total: string,
     *     free_delivery_applied: bool,
     *     free_delivery_min_amount: int
     * }
     */
    public function fromSubtotal(string $subtotal, string $discountAmount = '0.00', ?AccountType $accountType = null): array
    {
        $normalizedSubtotal = bcadd($subtotal, '0', 2);
        $discount = bcadd($discountAmount, '0', 2);
        $freeDeliveryMin = $this->settingsService->freeDeliveryMinAmount();
        $freeDeliveryApplied = bccomp($normalizedSubtotal, (string) $freeDeliveryMin, 2) >= 0
            && bccomp($normalizedSubtotal, '0', 2) > 0;

        $deliveryCharges = $freeDeliveryApplied
            ? '0.00'
            : (
                bccomp($normalizedSubtotal, '0', 2) > 0
                    ? sprintf('%.2f', $this->deliveryChargesFor($accountType))
                    : '0.00'
            );

        $taxable = bcsub(bcadd($normalizedSubtotal, $deliveryCharges, 2), $discount, 2);
        if (bccomp($taxable, '0', 2) < 0) {
            $taxable = '0.00';
        }

        $taxPercent = $this->settingsService->taxPercent();
        $taxAmount = $this->percentageOf($taxable, $taxPercent);
        $grandTotal = bcadd($taxable, $taxAmount, 2);

        return [
            'subtotal' => $normalizedSubtotal,
            'delivery_charges' => $deliveryCharges,
            'discount_amount' => $discount,
            'tax_percent' => $taxPercent,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            'free_delivery_applied' => $freeDeliveryApplied,
            'free_delivery_min_amount' => $freeDeliveryMin,
        ];
    }

    /**
     * Totals for an existing order when an admin corrects its delivery charges.
     *
     * @return array{delivery_charges: string, tax_amount: string, grand_total: string}
     */
    public function withDeliveryCharges(string $subtotal, string $deliveryCharges, string $discountAmount, string $taxPercent): array
    {
        $delivery = bcadd($deliveryCharges, '0', 2);
        $taxable = bcsub(bcadd($subtotal, $delivery, 2), $discountAmount, 2);
        if (bccomp($taxable, '0', 2) < 0) {
            $taxable = '0.00';
        }

        $taxAmount = $this->percentageOf($taxable, $taxPercent);

        return [
            'delivery_charges' => $delivery,
            'tax_amount' => $taxAmount,
            'grand_total' => bcadd($taxable, $taxAmount, 2),
        ];
    }

    /** Without an account type (cart), the logged-in user's type is used. */
    private function deliveryChargesFor(?AccountType $accountType): int
    {
        if ($accountType === null) {
            $user = auth('sanctum')->user();
            $accountType = $user instanceof User ? $user->account_type : null;
        }

        return $accountType === AccountType::Customer && $this->settingsService->isShopVerificationRequired()
            ? $this->settingsService->customerDeliveryCharges()
            : $this->settingsService->deliveryCharges();
    }

    /**
     * Half-up to 2 decimal places. Exact paisa stays put; an extra half-paisa rounds up.
     */
    private function percentageOf(string $base, string $percent): string
    {
        if (bccomp($base, '0', 2) <= 0 || bccomp($percent, '0', 2) <= 0) {
            return '0.00';
        }

        $raw = bcdiv(bcmul($base, $percent, 6), '100', 6);

        return $this->roundHalfUp($raw);
    }

    private function roundHalfUp(string $amount): string
    {
        $negative = str_starts_with($amount, '-');
        $absolute = ltrim($amount, '-');
        $cents = bcadd(bcmul($absolute, '100', 6), '0.5', 0);
        $rounded = bcdiv($cents, '100', 2);

        return $negative ? '-'.$rounded : $rounded;
    }
}
