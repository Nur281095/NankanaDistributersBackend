<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\PaymentMethod;
use App\Enums\ShopVerificationStatus;
use App\Enums\UserStatus;
use App\Exceptions\BusinessException;
use App\Models\Cart;
use App\Models\CustomerAddress;
use App\Models\GuestCustomer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class CheckoutService
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly CatalogService $catalogService,
        private readonly SettingsService $settingsService,
        private readonly AddressService $addressService,
        private readonly OrderService $orderService,
        private readonly InventoryService $inventoryService,
        private readonly OrderTotalsCalculator $orderTotalsCalculator,
        private readonly DeliveryCoverageService $deliveryCoverageService,
        private readonly LoyaltyService $loyaltyService,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function buildSummary(?User $user, array $input): array
    {
        $paymentMethod = PaymentMethod::from($input['payment_method']);
        $this->assertPaymentMethodAllowed($paymentMethod);

        $delivery = $this->resolveDeliveryDetails($user, $input);
        $lines = $this->resolveCheckoutLines($user, $input);

        return $this->composeSummaryPayload(
            lines: $lines,
            delivery: $delivery,
            paymentMethod: $paymentMethod,
            accountType: $this->accountType($user),
            user: $user,
            input: $input,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function placeOrder(?User $user, array $input): Order
    {
        $this->assertMayOrder($user);

        $paymentMethod = PaymentMethod::from($input['payment_method']);
        $this->assertPaymentMethodAllowed($paymentMethod);

        $delivery = $this->resolveDeliveryDetails($user, $input);
        $accountType = $this->accountType($user);
        $customerRules = $this->customerRulesApply($accountType);

        // Guests are already refused while the area check is on.
        if ($user !== null && $this->settingsService->isDeliveryAreaEnforced()) {
            $this->assertDeliverable($this->savedAddress($user, $input));
        }

        return DB::transaction(function () use ($user, $input, $paymentMethod, $delivery, $accountType, $customerRules): Order {
            $lines = $this->resolveCheckoutLines($user, $input, lockProducts: true);
            $totals = $this->calculateTotals($lines, $accountType);

            $this->assertMinimumOrderAmount($totals['subtotal'], $accountType);

            $redemption = $this->loyaltyService->quote($user, $totals['subtotal'], $input, lock: true);

            if ($redemption !== null) {
                $totals = $this->applyDiscount($totals, $redemption['discount'], $accountType);
            }

            if ($customerRules && $paymentMethod === PaymentMethod::Cod) {
                $this->assertWithinCodLimit($totals['grand_total']);
            }

            $guestCustomerId = null;

            if ($user === null) {
                $guestCustomerId = GuestCustomer::query()->create([
                    'name' => $delivery['name'],
                    'phone' => $delivery['phone'],
                    'email' => $delivery['email'] ?? null,
                    'address' => $delivery['address'],
                    'city' => $delivery['city'] ?? null,
                ])->id;
            }

            $order = $this->orderService->createOrder(
                user: $user,
                guestCustomerId: $guestCustomerId,
                delivery: $delivery,
                lines: $lines,
                subtotal: $totals['subtotal'],
                deliveryCharges: $totals['delivery_charges'],
                taxPercent: $totals['tax_percent'],
                taxAmount: $totals['tax_amount'],
                grandTotal: $totals['grand_total'],
                paymentMethod: $paymentMethod,
                notes: $input['notes'] ?? null,
                discountAmount: $totals['discount_amount'],
            );

            foreach ($lines as $line) {
                /** @var Product $product */
                $product = $line['product'];
                $this->inventoryService->decrementForOrder(
                    product: $product,
                    quantity: $line['quantity'],
                    orderId: $order->id,
                );
            }

            if ($redemption !== null) {
                $this->loyaltyService->redeem($order, $redemption);
            }

            if ($user !== null) {
                $cart = $this->cartService->getOrCreateCart($user);
                $this->cartService->clearItems($cart);
            }

            return $order->fresh(['items', 'statusLogs']);
        });
    }

    public function resolveAuthenticatedUser(?string $bearerToken): ?User
    {
        if ($bearerToken === null || $bearerToken === '') {
            return null;
        }

        $token = PersonalAccessToken::findToken($bearerToken);
        $user = $token?->tokenable;

        if (! $user instanceof User) {
            throw new BusinessException(
                'Invalid or expired token.',
                Response::HTTP_UNAUTHORIZED,
            );
        }

        if ($user->status !== UserStatus::Active) {
            throw new BusinessException(
                'Your account is not active.',
                Response::HTTP_FORBIDDEN,
            );
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{
     *     product_id: int,
     *     product_name: string,
     *     sku_code: string,
     *     unit: string|null,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string,
     *     product: Product
     * }>
     */
    private function resolveCheckoutLines(?User $user, array $input, bool $lockProducts = false): array
    {
        if ($user !== null) {
            $cart = $this->cartService->getOrCreateCart($user);

            if ($lockProducts) {
                return $this->lockedCheckoutLinesFromCart($cart, $user);
            }

            return $this->cartService->checkoutLinesFromCart($cart, $user);
        }

        return $this->checkoutLinesFromGuestItems($input['items'] ?? [], $lockProducts);
    }

    /**
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @return list<array{
     *     product_id: int,
     *     product_name: string,
     *     sku_code: string,
     *     unit: string|null,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string,
     *     product: Product
     * }>
     */
    private function checkoutLinesFromGuestItems(array $items, bool $lockProducts): array
    {
        if ($items === []) {
            throw new BusinessException(
                'At least one item is required.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $lines = [];

        foreach ($items as $item) {
            $product = $this->catalogService->findPurchasableProduct(
                (int) $item['product_id'],
                lockForUpdate: $lockProducts,
            );
            $quantity = (int) $item['quantity'];
            $this->catalogService->assertStockAvailable($product, $quantity);

            $pricing = app(OfferPricingService::class)->price($product, $this->catalogService->audience());
            $unitPrice = $pricing['unit_price'];

            $lines[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'sku_code' => $product->sku_code,
                'unit' => $product->unit,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'original_unit_price' => $pricing['regular_price'],
                'unit_savings' => $pricing['unit_savings'],
                'offer_id_snapshot' => $pricing['offer_id'],
                'offer_title_snapshot' => $pricing['offer_title'],
                'line_total' => bcmul($unitPrice, (string) $quantity, 2),
                'product' => $product,
            ];
        }

        return $lines;
    }

    /**
     * @return list<array{
     *     product_id: int,
     *     product_name: string,
     *     sku_code: string,
     *     unit: string|null,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string,
     *     product: Product
     * }>
     */
    private function lockedCheckoutLinesFromCart(Cart $cart, User $user): array
    {
        $cart = $this->cartService->withoutHiddenItems($cart->load('items'), $user);

        if ($cart->items->isEmpty()) {
            throw new BusinessException(
                'Your cart is empty.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $lines = [];

        foreach ($cart->items as $item) {
            $product = $this->catalogService->findPurchasableProduct($item->product_id, lockForUpdate: true, user: $user);
            $this->catalogService->assertStockAvailable($product, $item->quantity);

            $pricing = app(OfferPricingService::class)->price($product, $this->catalogService->audience($user));
            $unitPrice = $pricing['unit_price'];

            $lines[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'sku_code' => $product->sku_code,
                'unit' => $product->unit,
                'quantity' => $item->quantity,
                'unit_price' => $unitPrice,
                'original_unit_price' => $pricing['regular_price'],
                'unit_savings' => $pricing['unit_savings'],
                'offer_id_snapshot' => $pricing['offer_id'],
                'offer_title_snapshot' => $pricing['offer_title'],
                'line_total' => bcmul($unitPrice, (string) $item->quantity, 2),
                'product' => $product,
            ];
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     name: string,
     *     phone: string,
     *     email?: string|null,
     *     address: string,
     *     city?: string|null,
     *     area?: string|null
     * }
     */
    private function resolveDeliveryDetails(?User $user, array $input): array
    {
        $address = $this->savedAddress($user, $input);

        if ($address !== null) {
            return [
                'name' => $address->name,
                'phone' => $address->phone,
                'email' => $user->email,
                'address' => $address->address,
                'city' => $address->city,
                'area' => $address->area,
                'latitude' => $address->latitude,
                'longitude' => $address->longitude,
            ];
        }

        return [
            'name' => (string) $input['name'],
            'phone' => (string) $input['phone'],
            'email' => $input['email'] ?? ($user?->email),
            'address' => (string) $input['address'],
            'city' => $input['city'] ?? null,
            'area' => $input['area'] ?? null,
        ];
    }

    /** @param  array<string, mixed>  $input */
    private function savedAddress(?User $user, array $input): ?CustomerAddress
    {
        return $user !== null && isset($input['address_id'])
            ? $this->addressService->findForUser($user, (int) $input['address_id'])
            : null;
    }

    /**
     * @param  list<array{
     *     product_id: int,
     *     product_name: string,
     *     sku_code: string,
     *     unit: string|null,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string,
     *     product: Product
     * }>  $lines
     * @param  array{
     *     name: string,
     *     phone: string,
     *     email?: string|null,
     *     address: string,
     *     city?: string|null,
     *     area?: string|null
     * }  $delivery
     * @return array<string, mixed>
     */
    private function composeSummaryPayload(array $lines, array $delivery, PaymentMethod $paymentMethod, AccountType $accountType, ?User $user, array $input): array
    {
        $totals = $this->calculateTotals($lines, $accountType);
        $minOrderAmount = $this->minOrderAmount($accountType);

        $this->assertMinimumOrderAmount($totals['subtotal'], $accountType);

        $redemption = $this->loyaltyService->quote($user, $totals['subtotal'], $input);

        if ($redemption !== null) {
            $totals = $this->applyDiscount($totals, $redemption['discount'], $accountType);
        }

        $enforced = $this->settingsService->isDeliveryAreaEnforced();
        $coverage = $enforced
            ? $this->deliveryCoverageService->orderCoverage($this->savedAddress($user, $input))
            : ['status' => null, 'can_request' => false, 'note' => null];

        return [
            'delivery_coverage' => ['enforced' => $enforced] + $coverage,
            'loyalty' => $this->loyaltyService->checkoutOptions($user, $totals['subtotal'], $totals['discount_amount']),
            'subtotal' => $totals['subtotal'],
            'delivery_charges' => $totals['delivery_charges'],
            'discount_amount' => $totals['discount_amount'],
            'tax_percent' => $totals['tax_percent'],
            'tax_amount' => $totals['tax_amount'],
            'grand_total' => $totals['grand_total'],
            'free_delivery_applied' => $totals['free_delivery_applied'],
            'min_order_amount' => $minOrderAmount,
            'min_order_met' => bccomp($totals['subtotal'], (string) $minOrderAmount, 2) >= 0,
            'currency' => $this->settingsService->currency(),
            'expected_delivery_date' => $this->orderService->expectedDeliveryDate(),
            'payment_method' => $paymentMethod->value,
            'delivery' => [
                'name' => $delivery['name'],
                'phone' => $delivery['phone'],
                'email' => $delivery['email'] ?? null,
                'address' => $delivery['address'],
                'city' => $delivery['city'] ?? null,
                'area' => $delivery['area'] ?? null,
            ],
            'items' => collect($lines)->map(fn (array $line): array => [
                'product_id' => $line['product_id'],
                'product_name' => $line['product_name'],
                'sku_code' => $line['sku_code'],
                'unit' => $line['unit'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'original_unit_price' => $line['original_unit_price'],
                'unit_savings' => $line['unit_savings'],
                'offer_title' => $line['offer_title_snapshot'],
                'line_total' => $line['line_total'],
                'image' => $line['product']->image ?? null,
            ])->values()->all(),
        ];
    }

    /**
     * @param  list<array{line_total: string}>  $lines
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
    private function calculateTotals(array $lines, AccountType $accountType): array
    {
        return $this->orderTotalsCalculator->fromLineTotals($lines, $accountType);
    }

    /**
     * Delivery and the minimum order still follow the subtotal before discount.
     *
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    private function applyDiscount(array $totals, string $discount, AccountType $accountType): array
    {
        return $this->orderTotalsCalculator->fromSubtotal($totals['subtotal'], $discount, $accountType);
    }

    /** Guests and accounts without a type count as shop. */
    private function accountType(?User $user): AccountType
    {
        return $user?->account_type ?? AccountType::Shop;
    }

    private function customerRulesApply(AccountType $accountType): bool
    {
        return $accountType === AccountType::Customer
            && $this->settingsService->isShopVerificationRequired();
    }

    private function assertMayOrder(?User $user): void
    {
        if ($user === null) {
            // A guest has no saved address, so the area check needs a login.
            if (! $this->settingsService->isGuestOrderingBlocked() && ! $this->settingsService->isDeliveryAreaEnforced()) {
                return;
            }

            throw new BusinessException(
                'Please log in to place an order.',
                Response::HTTP_FORBIDDEN,
                errorCode: 'login_required',
            );
        }

        if ($this->settingsService->isPhoneVerificationRequired() && $user->phone_verified_at === null) {
            throw new BusinessException(
                'Verify your phone number to place an order.',
                Response::HTTP_FORBIDDEN,
                errorCode: 'phone_verification_required',
            );
        }

        if (! $this->settingsService->isShopVerificationRequired()) {
            return;
        }

        if ($this->accountType($user) === AccountType::Customer) {
            return;
        }

        if ($user->shop_verification_status !== ShopVerificationStatus::Verified) {
            throw new BusinessException(
                'Shop verification is required to place an order.',
                Response::HTTP_FORBIDDEN,
                errorCode: 'shop_verification_required',
            );
        }
    }

    private function assertDeliverable(?CustomerAddress $address): void
    {
        $status = $this->deliveryCoverageService->orderCoverage($address)['status'];

        if ($status === 'location_missing') {
            throw new BusinessException(
                'Choose a delivery address with a saved location.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'location_required',
            );
        }

        if (! in_array($status, ['inside', 'approved'], true)) {
            throw new BusinessException(
                'This address is outside our delivery area.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'outside_delivery_zone',
            );
        }
    }

    private function assertWithinCodLimit(string $grandTotal): void
    {
        $limit = $this->settingsService->customerCodMaxAmount();

        if ($limit > 0 && bccomp($grandTotal, (string) $limit, 2) > 0) {
            throw new BusinessException(
                "Cash on delivery is limited to {$limit} PKR.",
                Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'cod_limit_exceeded',
            );
        }
    }

    private function minOrderAmount(AccountType $accountType): int
    {
        return $this->customerRulesApply($accountType)
            ? $this->settingsService->customerMinOrderAmount()
            : $this->settingsService->minOrderAmount();
    }

    private function assertMinimumOrderAmount(string $subtotal, AccountType $accountType): void
    {
        $minOrderAmount = (string) $this->minOrderAmount($accountType);

        if (bccomp($subtotal, $minOrderAmount, 2) < 0) {
            throw new BusinessException(
                "Minimum order amount is {$minOrderAmount} PKR.",
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    private function assertPaymentMethodAllowed(PaymentMethod $paymentMethod): void
    {
        match ($paymentMethod) {
            PaymentMethod::Cod => $this->assertCodEnabled(),
            PaymentMethod::Jazzcash => $this->assertJazzcashEnabled(),
            PaymentMethod::Easypaisa => $this->assertEasypaisaEnabled(),
        };
    }

    private function assertJazzcashEnabled(): void
    {
        if (! $this->settingsService->isJazzcashEnabled()) {
            throw new BusinessException(
                'JazzCash payments are currently unavailable.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    private function assertEasypaisaEnabled(): void
    {
        if (! $this->settingsService->isEasypaisaEnabled()) {
            throw new BusinessException(
                'Easypaisa payments are currently unavailable.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    private function assertCodEnabled(): void
    {
        if (! $this->settingsService->isCodEnabled()) {
            throw new BusinessException(
                'Cash on delivery is currently unavailable.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }
}
