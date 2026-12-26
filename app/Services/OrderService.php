<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\AdminStatus;
use App\Enums\ChangedByType;
use App\Enums\InventoryLogType;
use App\Enums\NotificationType;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PriceAudience;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class OrderService
{
    /**
     * @var array<string, list<OrderStatus>>
     */
    private const STATUS_GROUPS = [
        'current' => [
            OrderStatus::Received,
            OrderStatus::Packed,
            OrderStatus::OnWay,
        ],
        'delivered' => [
            OrderStatus::Delivered,
        ],
        'cancelled' => [
            OrderStatus::Cancelled,
            OrderStatus::OutOfStock,
        ],
    ];

    /**
     * Working statuses move freely in either direction. Cancellation is only
     * possible before delivery; cancelled and out of stock are final.
     *
     * @var array<string, list<OrderStatus>>
     */
    private const ADMIN_TRANSITIONS = [
        OrderStatus::Received->value => [
            OrderStatus::Packed,
            OrderStatus::OnWay,
            OrderStatus::Delivered,
            OrderStatus::Cancelled,
        ],
        OrderStatus::Packed->value => [
            OrderStatus::Received,
            OrderStatus::OnWay,
            OrderStatus::Delivered,
            OrderStatus::Cancelled,
        ],
        OrderStatus::OnWay->value => [
            OrderStatus::Received,
            OrderStatus::Packed,
            OrderStatus::Delivered,
            OrderStatus::Cancelled,
        ],
        OrderStatus::Delivered->value => [
            OrderStatus::Received,
            OrderStatus::Packed,
            OrderStatus::OnWay,
        ],
    ];

    public function __construct(
        private readonly SettingsService $settingsService,
        private readonly InventoryService $inventoryService,
        private readonly OrderTotalsCalculator $orderTotalsCalculator,
        private readonly NotificationService $notificationService,
        private readonly OfferPricingService $offerPricingService,
        private readonly LoyaltyService $loyaltyService,
    ) {}

    /**
     * @return list<OrderStatus>
     */
    public function allowedNextStatuses(Order $order): array
    {
        if ($order->order_status === null) {
            return [];
        }

        return self::ADMIN_TRANSITIONS[$order->order_status->value] ?? [];
    }

    public function canMarkCodReceived(Order $order): bool
    {
        return $order->payment_method === PaymentMethod::Cod
            && $order->payment_status === OrderPaymentStatus::CodPending
            && ! in_array($order->order_status, [
                OrderStatus::Cancelled,
                OrderStatus::OutOfStock,
            ], true);
    }

    /** Y-m-d in Pakistan: today up to and including the cutoff minute, else tomorrow. */
    public function expectedDeliveryDate(): string
    {
        $local = now()->setTimezone('Asia/Karachi');

        if ($local->format('H:i') > $this->settingsService->deliveryCutoffTime()) {
            $local = $local->addDay();
        }

        return $local->toDateString();
    }

    public function generateOrderNumber(): string
    {
        $latestId = Order::query()->lockForUpdate()->max('id') ?? 0;

        return sprintf('ORD-%06d', $latestId + 1);
    }

    public function paginateForUser(User $user, ?string $statusGroup, int $page, int $perPage): LengthAwarePaginator
    {
        $query = Order::query()
            ->where('user_id', $user->id)
            ->with(['pointTransactions', 'redemptions'])
            ->withCount('items')
            ->orderByDesc('created_at');

        if ($statusGroup !== null) {
            $statuses = self::STATUS_GROUPS[$statusGroup] ?? null;

            if ($statuses === null) {
                throw new BusinessException(
                    'Invalid status group. Allowed values: current, delivered, cancelled.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $query->whereIn('order_status', $statuses);
        }

        return $query->paginate(perPage: $perPage, page: $page);
    }

    public function findForUser(User $user, int $orderId): Order
    {
        $order = Order::query()
            ->where('user_id', $user->id)
            ->with([
                'items.product',
                'statusLogs' => fn ($query) => $query->orderBy('created_at'),
            ])
            ->whereKey($orderId)
            ->first();

        if ($order === null) {
            throw new BusinessException(
                'Order not found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        return $order;
    }

    public function cancelOrder(User $user, Order $order): Order
    {
        return DB::transaction(function () use ($user, $order): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->user_id !== $user->id) {
                throw new BusinessException('Order not found.', Response::HTTP_NOT_FOUND);
            }

            if ($order->order_status !== OrderStatus::Received) {
                throw new BusinessException('This order can no longer be cancelled.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($order->cancellation_deadline === null || now()->greaterThan($order->cancellation_deadline)) {
                throw new BusinessException('The cancellation window has expired.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $oldStatus = $order->order_status;
            $cancelledOrder = $this->performCancellation(
                order: $order,
                changedBy: $user->id,
                changedByType: ChangedByType::Customer,
                note: 'Order cancelled by customer.',
            );

            $this->notifyAdminsOfStatusChange(
                order: $cancelledOrder,
                oldStatus: $oldStatus,
                newStatus: OrderStatus::Cancelled,
            );

            return $cancelledOrder;
        });
    }

    public function advanceOrderStatus(
        Order $order,
        OrderStatus $newStatus,
        Admin $admin,
        ?string $note = null,
    ): Order {
        return DB::transaction(function () use ($order, $newStatus, $admin, $note): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $oldStatus = $order->order_status;
            if ($oldStatus === null) {
                throw new BusinessException('Order status is missing.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (! in_array($newStatus, $this->allowedNextStatuses($order), true)) {
                throw new BusinessException(
                    sprintf('Cannot change order status from %s to %s.', $oldStatus->value, $newStatus->value),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }
            if ($newStatus === OrderStatus::Cancelled) {
                return $this->cancelOrderByAdmin($order, $admin, $note);
            }

            $updates = ['order_status' => $newStatus];

            if ($newStatus === OrderStatus::Delivered) {
                $updates['delivered_at'] = now();
            } elseif ($oldStatus === OrderStatus::Delivered) {
                $updates['delivered_at'] = null;
            }

            $order->update($updates);

            if (in_array(OrderStatus::Delivered, [$oldStatus, $newStatus], true)) {
                $this->loyaltyService->syncOrderEarnings($order);
                $this->loyaltyService->syncRedemptionStatus($order);
            }

            $this->recordStatusChange(
                order: $order,
                oldStatus: $oldStatus,
                newStatus: $newStatus,
                changedBy: $admin->id,
                changedByType: ChangedByType::Admin,
                note: $note ?? sprintf('Order marked as %s.', str_replace('_', ' ', $newStatus->value)),
            );

            $this->notifyAdminsOfStatusChange(
                order: $order,
                oldStatus: $oldStatus,
                newStatus: $newStatus,
            );

            return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
        });
    }

    public function cancelOrderByAdmin(Order $order, Admin $admin, ?string $note = null): Order
    {
        return DB::transaction(function () use ($order, $admin, $note): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array(OrderStatus::Cancelled, $this->allowedNextStatuses($order), true)) {
                throw new BusinessException('This order can no longer be cancelled.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $oldStatus = $order->order_status;
            $cancelledOrder = $this->performCancellation(
                order: $order,
                changedBy: $admin->id,
                changedByType: ChangedByType::Admin,
                note: $note ?? 'Order cancelled by admin.',
            );

            $this->notifyAdminsOfStatusChange(
                order: $cancelledOrder,
                oldStatus: $oldStatus,
                newStatus: OrderStatus::Cancelled,
            );

            return $cancelledOrder;
        });
    }

    public function markCodReceived(Order $order, Admin $admin, ?string $note = null): Order
    {
        if (! $this->canMarkCodReceived($order)) {
            throw new BusinessException(
                'COD payment cannot be marked as received for this order.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return DB::transaction(function () use ($order, $note): Order {
            $order->update([
                'payment_status' => OrderPaymentStatus::Paid,
            ]);

            $order->payments()
                ->where('payment_status', PaymentStatus::Pending)
                ->update([
                    'payment_status' => PaymentStatus::Paid,
                    'paid_at' => now(),
                ]);

            if ($note !== null) {
                $order->update(['admin_note' => $note]);
            }

            return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
        });
    }

    public function updateAdminNote(Order $order, ?string $adminNote): Order
    {
        $order->update(['admin_note' => $adminNote]);

        return $order->fresh(['items', 'payments', 'statusLogs']);
    }

    /** Order fields an admin or manager may correct, apart from delivery charges. */
    private const CORRECTABLE_FIELDS = [
        'customer_name',
        'customer_phone',
        'customer_email',
        'delivery_address',
        'city',
        'area',
        'notes',
        'admin_note',
    ];

    public function deliveryChargesLocked(Order $order): bool
    {
        // Out of stock orders are closed at zero, so they are locked too.
        if (in_array($order->order_status, [
            OrderStatus::Delivered,
            OrderStatus::Cancelled,
            OrderStatus::OutOfStock,
        ], true)) {
            return true;
        }

        return $this->paidOnline($order);
    }

    private function paidOnline(Order $order): bool
    {
        return $order->payment_method !== PaymentMethod::Cod
            && ($order->payment_status === OrderPaymentStatus::Paid
                || $order->payments()->where('payment_status', PaymentStatus::Paid)->exists());
    }

    public function itemsEditable(Order $order): bool
    {
        return in_array($order->order_status, [
            OrderStatus::Received,
            OrderStatus::Packed,
            OrderStatus::OnWay,
        ], true) && ! $this->paidOnline($order);
    }

    public function addItem(Order $order, int $productId, int $quantity, Admin $admin): Order
    {
        return $this->editItems($order, $admin, function (Order $order) use ($productId, $quantity, $admin): string {
            $this->assertValidQuantity($quantity);

            $audience = $this->priceAudienceForOrder($order);
            $product = Product::query()
                ->lockForUpdate()
                ->active()
                ->visibleTo($audience)
                ->whereHas('brand', fn ($query) => $query->active())
                ->whereHas('company', fn ($query) => $query->active())
                ->whereKey($productId)
                ->first();

            if ($product === null) {
                throw new BusinessException('Product is not available.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($order->items()->where('product_id', $product->id)->where('is_out_of_stock', false)->exists()) {
                throw new BusinessException(
                    'This product is already on the order. Change its quantity instead.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $pricing = $this->offerPricingService->price($product, $audience);

            $this->moveStockForEdit($product, -$quantity, $order, $admin);

            $order->items()->create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'sku_code' => $product->sku_code,
                'unit' => $product->unit,
                'quantity' => $quantity,
                'unit_price' => $pricing['unit_price'],
                'original_unit_price' => $pricing['regular_price'],
                'unit_savings' => $pricing['unit_savings'],
                'offer_id_snapshot' => $pricing['offer_id'],
                'offer_title_snapshot' => $pricing['offer_title'],
                'total_price' => bcmul($pricing['unit_price'], (string) $quantity, 2),
            ]);

            return sprintf('added %s x%d at %s', $product->name, $quantity, $pricing['unit_price']);
        });
    }

    public function updateItem(Order $order, OrderItem $item, int $quantity, string $unitPrice, Admin $admin): Order
    {
        return $this->editItems($order, $admin, function (Order $order) use ($item, $quantity, $unitPrice, $admin): ?string {
            $this->assertValidQuantity($quantity);

            $item = $this->lockedItemOf($order, $item);

            if ($item->is_out_of_stock) {
                throw new BusinessException('An out of stock item cannot be changed.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $price = is_numeric($unitPrice) ? number_format((float) $unitPrice, 2, '.', '') : '0.00';

            if (bccomp($price, '0', 2) <= 0) {
                throw new BusinessException('Unit price must be more than zero.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $oldQuantity = $item->quantity;
            $oldPrice = bcadd((string) $item->unit_price, '0', 2);
            $priceChanged = bccomp($oldPrice, $price, 2) !== 0;
            $difference = $quantity - $oldQuantity;

            if ($difference === 0 && ! $priceChanged) {
                return null;
            }

            if ($difference !== 0) {
                $product = $item->product_id === null
                    ? null
                    : Product::query()->lockForUpdate()->find($item->product_id);

                if ($product !== null) {
                    $this->moveStockForEdit($product, -$difference, $order, $admin);
                } elseif ($difference > 0) {
                    throw new BusinessException(
                        'This product no longer exists, so its quantity cannot be increased.',
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                    );
                }
            }

            $updates = [
                'quantity' => $quantity,
                'unit_price' => $price,
                'total_price' => bcmul($price, (string) $quantity, 2),
            ];

            // A hand-set price is no longer the offer price.
            if ($priceChanged) {
                $savings = $item->original_unit_price === null
                    ? null
                    : bcsub((string) $item->original_unit_price, $price, 2);

                $updates['unit_savings'] = $savings !== null && bccomp($savings, '0', 2) < 0 ? '0.00' : $savings;
                $updates['offer_id_snapshot'] = null;
                $updates['offer_title_snapshot'] = null;
            }

            $item->update($updates);

            return sprintf(
                '%s quantity %d to %d, unit price %s to %s',
                $item->product_name,
                $oldQuantity,
                $quantity,
                $oldPrice,
                $price,
            );
        });
    }

    public function removeItem(Order $order, OrderItem $item, Admin $admin): Order
    {
        return $this->editItems($order, $admin, function (Order $order) use ($item, $admin): string {
            $item = $this->lockedItemOf($order, $item);

            $anotherSupplied = $order->items()
                ->whereKeyNot($item->id)
                ->where('is_out_of_stock', false)
                ->exists();

            if (! $anotherSupplied) {
                throw new BusinessException(
                    'An order must keep at least one item. Cancel the order instead.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            // Out of stock lines hold no stock.
            if (! $item->is_out_of_stock && $item->product_id !== null) {
                $product = Product::query()->lockForUpdate()->find($item->product_id);

                if ($product !== null) {
                    $this->moveStockForEdit($product, $item->quantity, $order, $admin);
                }
            }

            $item->delete();

            return sprintf('removed %s x%d at %s', $item->product_name, $item->quantity, $item->unit_price);
        });
    }

    /**
     * Runs one item change with the order locked, then updates totals, payment and log.
     *
     * @param  callable(Order): ?string  $change  returns the log text, or null when nothing changed
     */
    private function editItems(Order $order, Admin $admin, callable $change): Order
    {
        Gate::forUser($admin)->authorize('correct', $order);

        return DB::transaction(function () use ($order, $admin, $change): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            if (! $this->itemsEditable($order)) {
                throw new BusinessException(
                    'The items on this order can no longer be changed.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $description = $change($order);

            if ($description !== null) {
                $this->recalculateAfterItemEdit($order, $admin, $description);
            }

            return $order->fresh(['items.product', 'payments', 'statusLogs', 'user']);
        });
    }

    private function recalculateAfterItemEdit(Order $order, Admin $admin, string $description): void
    {
        $previousGrand = bcadd((string) $order->grand_total, '0', 2);
        $subtotal = '0.00';

        foreach ($order->items()->where('is_out_of_stock', false)->get() as $item) {
            $subtotal = bcadd($subtotal, (string) $item->total_price, 2);
        }

        $this->loyaltyService->capDiscount($order, $subtotal);

        // The order keeps its own delivery charges and tax rate, not today's settings.
        $totals = $this->orderTotalsCalculator->withDeliveryCharges(
            $subtotal,
            (string) $order->delivery_charges,
            (string) $order->discount_amount,
            (string) $order->tax_percent,
        );
        $newGrand = $totals['grand_total'];
        $rise = bcsub($newGrand, $previousGrand, 2);
        $refundDue = (string) ($order->refund_due ?? '0');

        // A higher total first cancels out any refund still owed.
        if (bccomp($rise, '0', 2) > 0 && bccomp($refundDue, '0', 2) > 0) {
            $order->refund_due = bccomp($refundDue, $rise, 2) > 0 ? bcsub($refundDue, $rise, 2) : '0.00';
        }

        $order->fill(['subtotal' => $subtotal, ...$totals])->save();

        $this->syncPaymentToNewTotal($order, $previousGrand, $newGrand);

        // Written directly: an item edit is not a status change, so the customer is not notified.
        OrderStatusLog::query()->create([
            'order_id' => $order->id,
            'old_status' => $order->order_status,
            'new_status' => $order->order_status,
            'changed_by' => $admin->id,
            'changed_by_type' => ChangedByType::Admin,
            'note' => Str::limit(sprintf(
                '%s edited items: %s (total %s to %s)',
                $admin->name,
                $description,
                $previousGrand,
                $newGrand,
            ), 497),
        ]);
    }

    private function lockedItemOf(Order $order, OrderItem $item): OrderItem
    {
        $lockedItem = OrderItem::query()->lockForUpdate()->find($item->id);

        if ($lockedItem === null || $lockedItem->order_id !== $order->id) {
            throw new BusinessException('This item does not belong to the order.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $lockedItem;
    }

    private function assertValidQuantity(int $quantity): void
    {
        if ($quantity < 1) {
            throw new BusinessException('Quantity must be at least 1.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** A negative change takes stock; InventoryService refuses to go below zero. */
    private function moveStockForEdit(Product $product, int $change, Order $order, Admin $admin): void
    {
        $this->inventoryService->adjustStock(
            product: $product,
            quantityChange: $change,
            admin: $admin,
            type: $change < 0 ? InventoryLogType::Removed : InventoryLogType::Added,
            note: sprintf('Order %s items edited.', $order->order_number),
        );
    }

    /** Matches checkout: customer prices apply only while shop verification is on. */
    private function priceAudienceForOrder(Order $order): PriceAudience
    {
        return $order->account_type === AccountType::Customer && $this->settingsService->isShopVerificationRequired()
            ? PriceAudience::Customer
            : PriceAudience::Shop;
    }

    /**
     * Correct order details and, for account orders, the account name and shop name.
     *
     * @param  array<string, mixed>  $data  order fields, plus optional user_name and user_shop_name
     */
    public function correctDetails(Order $order, array $data, Admin $admin): Order
    {
        Gate::forUser($admin)->authorize('correct', $order);

        return DB::transaction(function () use ($order, $data, $admin): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $changes = [];

            foreach (self::CORRECTABLE_FIELDS as $field) {
                if (array_key_exists($field, $data)) {
                    $this->applyCorrection($order, $field, $data[$field], $field, $changes);
                }
            }

            if (array_key_exists('expected_delivery_date', $data)) {
                $this->correctExpectedDeliveryDate($order, $data['expected_delivery_date'], $changes);
            }

            $previousGrand = bcadd((string) $order->grand_total, '0', 2);

            if (isset($data['delivery_charges'])) {
                $this->correctDeliveryCharges($order, (string) $data['delivery_charges'], $changes);
            }

            $order->save();
            $this->syncPaymentToNewTotal($order, $previousGrand, bcadd((string) $order->grand_total, '0', 2));

            $user = $order->user;

            if ($user !== null) {
                if (array_key_exists('user_name', $data)) {
                    $this->applyCorrection($user, 'name', $data['user_name'], 'account name', $changes);
                }
                if (array_key_exists('user_shop_name', $data)) {
                    $this->applyCorrection($user, 'shop_name', $data['user_shop_name'], 'account shop name', $changes);
                }
                $user->save();
            }

            if ($changes !== []) {
                // Written directly: a correction is not a status change, so the customer is not notified.
                OrderStatusLog::query()->create([
                    'order_id' => $order->id,
                    'old_status' => $order->order_status,
                    'new_status' => $order->order_status,
                    'changed_by' => $admin->id,
                    'changed_by_type' => ChangedByType::Admin,
                    'note' => Str::limit(sprintf('%s edited: %s', $admin->name, implode('; ', $changes)), 497),
                ]);
            }

            return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
        });
    }

    /**
     * @param  list<string>  $changes
     */
    private function applyCorrection(Model $model, string $attribute, mixed $value, string $label, array &$changes): void
    {
        $new = trim((string) $value);
        $old = (string) $model->getAttribute($attribute);

        if ($new === $old) {
            return;
        }

        $model->setAttribute($attribute, $new === '' ? null : $new);
        $changes[] = sprintf(
            '%s "%s" to "%s"',
            str_replace('_', ' ', $label),
            Str::limit($old, 60),
            Str::limit($new, 60),
        );
    }

    /**
     * Compared as plain dates: the cast attribute is not a string.
     *
     * @param  list<string>  $changes
     */
    private function correctExpectedDeliveryDate(Order $order, mixed $value, array &$changes): void
    {
        $new = filled($value) ? Carbon::parse($value)->toDateString() : null;
        $old = $order->expected_delivery_date?->toDateString();

        if ($new === $old) {
            return;
        }

        $order->expected_delivery_date = $new;
        $changes[] = sprintf('expected delivery date "%s" to "%s"', $old, $new);
    }

    /**
     * @param  list<string>  $changes
     */
    private function correctDeliveryCharges(Order $order, string $deliveryCharges, array &$changes): void
    {
        $old = bcadd((string) $order->delivery_charges, '0', 2);
        $new = bcadd($deliveryCharges, '0', 2);

        if (bccomp($old, $new, 2) === 0) {
            return;
        }

        if ($this->deliveryChargesLocked($order)) {
            throw new BusinessException(
                'Delivery charges can no longer be changed for this order.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if (bccomp($new, '0', 2) < 0) {
            throw new BusinessException('Delivery charges cannot be negative.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $totals = $this->orderTotalsCalculator->withDeliveryCharges(
            (string) $order->subtotal,
            $new,
            (string) $order->discount_amount,
            (string) $order->tax_percent,
        );

        $changes[] = sprintf(
            'delivery charges %s to %s (total %s to %s)',
            $old,
            $new,
            bcadd((string) $order->grand_total, '0', 2),
            $totals['grand_total'],
        );

        $rise = bcsub($totals['grand_total'], (string) $order->grand_total, 2);
        $refundDue = (string) ($order->refund_due ?? '0');

        // A higher total first cancels out any refund still owed.
        if (bccomp($rise, '0', 2) > 0 && bccomp($refundDue, '0', 2) > 0) {
            $order->refund_due = bccomp($refundDue, $rise, 2) > 0 ? bcsub($refundDue, $rise, 2) : '0.00';
        }

        $order->fill($totals);
    }

    /**
     * @param  array<string, mixed>  $gatewayResponse
     */
    public function markOnlinePaymentPaid(
        Payment $payment,
        ?string $transactionId,
        array $gatewayResponse,
    ): Order {
        return DB::transaction(function () use ($payment, $transactionId, $gatewayResponse): Order {
            $order = $payment->order()->lockForUpdate()->firstOrFail();
            $payment->refresh();

            if ($payment->payment_status === PaymentStatus::Paid) {
                return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
            }

            if ($order->order_status === OrderStatus::Cancelled) {
                if ($payment->paid_at !== null) {
                    return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
                }

                $payment->update([
                    'payment_status' => PaymentStatus::Paid,
                    'transaction_id' => $transactionId,
                    'gateway_response' => $gatewayResponse,
                    'failure_reason' => 'Payment received after cancellation. Manual refund or review required.',
                    'paid_at' => now(),
                    'failed_at' => null,
                ]);
                $order->update([
                    'payment_status' => OrderPaymentStatus::Pending,
                    'refund_due' => bcadd((string) $order->refund_due, (string) $payment->amount, 2),
                ]);

                return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
            }

            $payment->update([
                'payment_status' => PaymentStatus::Paid,
                'transaction_id' => $transactionId,
                'gateway_response' => $gatewayResponse,
                'failure_reason' => null,
                'paid_at' => now(),
                'failed_at' => null,
            ]);

            $order->update([
                'payment_status' => OrderPaymentStatus::Paid,
            ]);

            return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
        });
    }

    /**
     * @param  array<string, mixed>  $gatewayResponse
     */
    public function markOnlinePaymentFailed(
        Payment $payment,
        string $reason,
        array $gatewayResponse,
        ?string $transactionId = null,
    ): Order {
        return DB::transaction(function () use ($payment, $reason, $gatewayResponse, $transactionId): Order {
            $payment->refresh();
            $order = $payment->order()->lockForUpdate()->firstOrFail();

            if ($payment->payment_status === PaymentStatus::Paid) {
                return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
            }

            $payment->update([
                'payment_status' => PaymentStatus::Failed,
                'transaction_id' => $transactionId,
                'gateway_response' => $gatewayResponse,
                'failure_reason' => $reason,
                'failed_at' => now(),
            ]);

            $order->update([
                'payment_status' => OrderPaymentStatus::Failed,
            ]);

            return $order->fresh(['items', 'payments', 'statusLogs', 'user']);
        });
    }

    /**
     * @param  list<array{
     *     product_id: int,
     *     product_name: string,
     *     sku_code: string,
     *     unit?: string|null,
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
     */
    public function createOrder(
        ?User $user,
        ?int $guestCustomerId,
        array $delivery,
        array $lines,
        string $subtotal,
        string $deliveryCharges,
        string $taxPercent,
        string $taxAmount,
        string $grandTotal,
        PaymentMethod $paymentMethod,
        ?string $notes = null,
        string $discountAmount = '0.00',
    ): Order {
        $orderPaymentStatus = $this->resolveOrderPaymentStatus($paymentMethod);
        $paymentRecordStatus = $this->resolvePaymentRecordStatus($paymentMethod);
        $cancelLimitMinutes = $this->settingsService->orderCancelLimitMinutes();

        $order = Order::query()->create([
            'order_number' => $this->generateOrderNumber(),
            'user_id' => $user?->id,
            'guest_customer_id' => $guestCustomerId,
            'is_guest' => $user === null,
            'customer_name' => $delivery['name'],
            'customer_phone' => $delivery['phone'],
            'customer_email' => $delivery['email'] ?? null,
            'delivery_address' => $delivery['address'],
            'city' => $delivery['city'] ?? null,
            'area' => $delivery['area'] ?? null,
            'account_type' => $user?->account_type ?? AccountType::Shop,
            'delivery_latitude' => $delivery['latitude'] ?? null,
            'delivery_longitude' => $delivery['longitude'] ?? null,
            'subtotal' => $subtotal,
            'delivery_charges' => $deliveryCharges,
            'discount_amount' => $discountAmount,
            'tax_percent' => $taxPercent,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            'payment_method' => $paymentMethod,
            'payment_status' => $orderPaymentStatus,
            'order_status' => OrderStatus::Received,
            'notes' => $notes,
            'cancellation_deadline' => now()->addMinutes($cancelLimitMinutes),
            'expected_delivery_date' => $this->expectedDeliveryDate(),
        ]);

        foreach ($lines as $line) {
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $line['product_id'],
                'product_name' => $line['product_name'],
                'sku_code' => $line['sku_code'],
                'unit' => $line['unit'] ?? null,
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'original_unit_price' => $line['original_unit_price'] ?? null,
                'unit_savings' => $line['unit_savings'] ?? null,
                'offer_id_snapshot' => $line['offer_id_snapshot'] ?? null,
                'offer_title_snapshot' => $line['offer_title_snapshot'] ?? null,
                'total_price' => $line['line_total'],
            ]);
        }

        Payment::query()->create([
            'order_id' => $order->id,
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentRecordStatus,
            'amount' => $grandTotal,
            'currency' => $this->settingsService->currency(),
            'paid_at' => $paymentRecordStatus === PaymentStatus::Paid ? now() : null,
        ]);

        $this->recordStatusChange(
            order: $order,
            oldStatus: null,
            newStatus: OrderStatus::Received,
            changedBy: $user?->id,
            changedByType: $user !== null ? ChangedByType::Customer : ChangedByType::System,
            note: 'Order placed.',
        );

        $this->notifyAdminsOfNewOrder($order);

        return $order->load(['items.product', 'statusLogs']);
    }

    public function recordStatusChange(
        Order $order,
        ?OrderStatus $oldStatus,
        OrderStatus $newStatus,
        ?int $changedBy,
        ChangedByType $changedByType,
        ?string $note = null,
    ): OrderStatusLog {
        $transition = OrderStatusLog::query()->create([
            'order_id' => $order->id,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'changed_by' => $changedBy,
            'changed_by_type' => $changedByType,
            'note' => $note,
        ]);

        if ($order->user_id !== null) {
            $this->notificationService->queueOrderStatusChange($order->user_id, $transition);
        }

        return $transition;
    }

    private function performCancellation(
        Order $order,
        ?int $changedBy,
        ChangedByType $changedByType,
        string $note,
    ): Order {
        $this->restoreStockForCancelledOrder($order);
        $this->loyaltyService->returnForOrder($order);

        $oldStatus = $order->order_status;

        $order->update([
            'order_status' => OrderStatus::Cancelled,
            'cancelled_at' => now(),
            'payment_status' => OrderPaymentStatus::Refunded,
        ]);

        $order->payments()->update([
            'payment_status' => PaymentStatus::Refunded,
        ]);

        $this->recordStatusChange(
            order: $order,
            oldStatus: $oldStatus,
            newStatus: OrderStatus::Cancelled,
            changedBy: $changedBy,
            changedByType: $changedByType,
            note: $note,
        );

        return $order->fresh(['items.product', 'payments', 'statusLogs']);
    }

    public function otherOpenOrdersForProduct(int $productId, int $exceptOrderId): int
    {
        return Order::query()
            ->whereKeyNot($exceptOrderId)
            ->whereIn('order_status', [
                OrderStatus::Received,
                OrderStatus::Packed,
                OrderStatus::OnWay,
            ])
            ->whereHas('items', function ($query) use ($productId): void {
                $query->where('product_id', $productId)
                    ->where('is_out_of_stock', false);
            })
            ->count();
    }

    public function markItemOutOfStock(Order $order, OrderItem $item, Admin $admin): Order
    {
        return DB::transaction(function () use ($order, $item, $admin): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $lockedItem = OrderItem::query()->lockForUpdate()->findOrFail($item->id);

            if ($lockedItem->order_id !== $lockedOrder->id) {
                throw new BusinessException(
                    'This item does not belong to the order.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if (! in_array($lockedOrder->order_status, [
                OrderStatus::Received,
                OrderStatus::Packed,
                OrderStatus::OnWay,
            ], true)) {
                throw new BusinessException(
                    'This order can no longer be changed.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($lockedItem->is_out_of_stock) {
                throw new BusinessException(
                    'This item is already out of stock.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if ($lockedItem->product_id === null) {
                throw new BusinessException(
                    'This item is no longer linked to a product.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $product = Product::withTrashed()->find($lockedItem->product_id);

            if ($product === null) {
                throw new BusinessException(
                    'This item is no longer linked to a product.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $this->inventoryService->zeroForOutOfStock($product, $lockedOrder->id, $admin);
            $lockedItem->update(['is_out_of_stock' => true]);

            return $this->recalculateAfterOutOfStock($lockedOrder, $lockedItem, $admin);
        });
    }

    /** Runs before any order delete, single or bulk. */
    public function releaseDeletedOrder(Order $order): void
    {
        // Lock before any plain read, so a concurrent status change or delete is seen.
        $locked = Order::query()->lockForUpdate()->find($order->id);

        if ($locked === null) {
            return;
        }

        $order->setRawAttributes($locked->getAttributes(), true);

        $this->restoreStockHeldByOrder($order);
        // Only reserved redemptions come back, so a delivered order keeps its reward.
        $this->loyaltyService->returnForOrder($order);
        $this->loyaltyService->syncOrderEarnings($order, deleting: true);
    }

    /**
     * Put pieces back when an order that still holds stock is removed.
     * Cancelled orders already restored stock. Delivered orders consumed it.
     */
    public function restoreStockHeldByOrder(Order $order): void
    {
        if (in_array($order->order_status, [OrderStatus::Cancelled, OrderStatus::Delivered], true)) {
            return;
        }

        $this->restoreStockForCancelledOrder($order);
    }

    private function restoreStockForCancelledOrder(Order $order): void
    {
        $order->load(['items.product']);

        foreach ($order->items as $item) {
            if ($item->is_out_of_stock || $item->product_id === null) {
                continue;
            }

            $product = Product::query()
                ->lockForUpdate()
                ->whereKey($item->product_id)
                ->first();

            if ($product !== null) {
                $this->inventoryService->restoreForCancelledOrder(
                    product: $product,
                    quantity: $item->quantity,
                    orderId: $order->id,
                );
            }
        }
    }

    private function recalculateAfterOutOfStock(Order $order, OrderItem $item, Admin $admin): Order
    {
        $order->load('items');
        $previousGrand = bcadd((string) $order->grand_total, '0', 2);
        $oldStatus = $order->order_status;
        $supplied = $order->items->where('is_out_of_stock', false);
        $allOut = $supplied->isEmpty();

        if ($allOut) {
            $this->loyaltyService->returnForOrder($order);
            $newGrand = '0.00';
            $order->update([
                'subtotal' => '0.00',
                'delivery_charges' => '0.00',
                'discount_amount' => '0.00',
                'tax_amount' => '0.00',
                'grand_total' => $newGrand,
                'order_status' => OrderStatus::OutOfStock,
            ]);
        } else {
            $subtotal = '0.00';

            foreach ($supplied as $suppliedItem) {
                $subtotal = bcadd($subtotal, (string) $suppliedItem->total_price, 2);
            }

            $this->loyaltyService->capDiscount($order, $subtotal);

            $totals = $this->orderTotalsCalculator->withDeliveryCharges(
                $subtotal,
                (string) $order->delivery_charges,
                (string) $order->discount_amount,
                (string) $order->tax_percent,
            );
            $newGrand = $totals['grand_total'];
            $order->update(['subtotal' => $subtotal, ...$totals]);
        }

        $this->syncPaymentToNewTotal($order, $previousGrand, $newGrand);

        $note = $allOut
            ? 'All remaining items are out of stock.'
            : sprintf('%s is out of stock and will not be supplied.', $item->product_name);

        $this->recordStatusChange(
            order: $order,
            oldStatus: $oldStatus,
            newStatus: $order->order_status ?? $oldStatus,
            changedBy: $admin->id,
            changedByType: ChangedByType::Admin,
            note: $note,
        );

        if ($oldStatus !== $order->order_status) {
            $this->notifyAdminsOfStatusChange(
                order: $order,
                oldStatus: $oldStatus,
                newStatus: $order->order_status,
            );
        }

        return $order->fresh(['items.product', 'payments', 'statusLogs', 'user']);
    }

    private function notifyAdminsOfNewOrder(Order $order): void
    {
        $this->notifyAdminsAfterCommit(
            orderId: $order->id,
            title: 'New order '.$order->order_number,
            message: sprintf(
                '%s placed %s for PKR %s.',
                $order->customer_name,
                $order->order_number,
                number_format((float) $order->grand_total, 2),
            ),
            data: [
                'event' => 'order_created',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ],
        );
    }

    private function notifyAdminsOfStatusChange(
        Order $order,
        ?OrderStatus $oldStatus,
        ?OrderStatus $newStatus,
        ?int $excludedAdminId = null,
    ): void {
        if ($newStatus === null) {
            return;
        }

        $this->notifyAdminsAfterCommit(
            orderId: $order->id,
            title: 'Order status updated',
            message: sprintf(
                '%s changed from %s to %s.',
                $order->order_number,
                $oldStatus?->label() ?? 'Unknown',
                $newStatus->label(),
            ),
            data: [
                'event' => 'order_status_changed',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'old_status' => $oldStatus?->value,
                'new_status' => $newStatus->value,
            ],
            excludedAdminId: $excludedAdminId,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notifyAdminsAfterCommit(
        int $orderId,
        string $title,
        string $message,
        array $data,
        ?int $excludedAdminId = null,
    ): void {
        DB::afterCommit(function () use ($orderId, $title, $message, $data, $excludedAdminId): void {
            Admin::query()
                ->where('status', AdminStatus::Active->value)
                ->when(
                    $excludedAdminId !== null,
                    fn ($query) => $query->whereKeyNot($excludedAdminId),
                )
                ->each(function (Admin $admin) use ($orderId, $title, $message, $data): void {
                    $this->notificationService->createForAdmin(
                        admin: $admin,
                        title: $title,
                        message: $message,
                        type: NotificationType::Order,
                        data: $data,
                        referenceType: 'order',
                        referenceId: $orderId,
                    );
                });
        });
    }

    private function syncPaymentToNewTotal(Order $order, string $previousGrand, string $newGrand): void
    {
        $drop = bcsub($previousGrand, $newGrand, 2);

        if (bccomp($drop, '0', 2) === 0) {
            return;
        }

        $order->load('payments');
        $alreadyPaid = $order->payment_status === OrderPaymentStatus::Paid
            || $order->payments->contains(
                fn (Payment $payment): bool => $payment->payment_status === PaymentStatus::Paid
            );

        if ($alreadyPaid) {
            // A higher total leaves the paid amount as it was.
            if (bccomp($drop, '0', 2) < 0) {
                return;
            }

            $order->update([
                'refund_due' => bcadd((string) $order->refund_due, $drop, 2),
            ]);

            return;
        }

        foreach ($order->payments as $payment) {
            if ($payment->payment_status === PaymentStatus::Pending) {
                $payment->update(['amount' => $newGrand]);
            }
        }
    }

    private function resolveOrderPaymentStatus(PaymentMethod $paymentMethod): OrderPaymentStatus
    {
        if ($paymentMethod !== PaymentMethod::Cod) {
            return OrderPaymentStatus::Pending;
        }

        return $this->settingsService->autoConfirmCod()
            ? OrderPaymentStatus::Paid
            : OrderPaymentStatus::CodPending;
    }

    private function resolvePaymentRecordStatus(PaymentMethod $paymentMethod): PaymentStatus
    {
        if ($paymentMethod !== PaymentMethod::Cod) {
            return PaymentStatus::Pending;
        }

        return $this->settingsService->autoConfirmCod()
            ? PaymentStatus::Paid
            : PaymentStatus::Pending;
    }
}
