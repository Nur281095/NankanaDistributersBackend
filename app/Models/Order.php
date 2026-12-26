<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Services\OrderService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'order_number',
    'user_id',
    'guest_customer_id',
    'is_guest',
    'customer_name',
    'customer_phone',
    'customer_email',
    'delivery_address',
    'city',
    'area',
    'account_type',
    'delivery_latitude',
    'delivery_longitude',
    'subtotal',
    'delivery_charges',
    'discount_amount',
    'points_redeemed',
    'tax_percent',
    'tax_amount',
    'grand_total',
    'refund_due',
    'payment_method',
    'payment_status',
    'order_status',
    'notes',
    'admin_note',
    'cancellation_deadline',
    'cancelled_at',
    'delivered_at',
    'expected_delivery_date',
])]
class Order extends Model
{
    protected static function booted(): void
    {
        static::deleting(function (Order $order): void {
            app(OrderService::class)->releaseDeletedOrder($order);
        });
    }

    /** Stock and points released on delete must roll back if the delete fails. */
    public function delete(): ?bool
    {
        return DB::transaction(fn (): ?bool => parent::delete());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<GuestCustomer, $this>
     */
    public function guestCustomer(): BelongsTo
    {
        return $this->belongsTo(GuestCustomer::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<RewardRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(RewardRedemption::class);
    }

    /**
     * @return HasMany<PointTransaction, $this>
     */
    public function pointTransactions(): HasMany
    {
        return $this->hasMany(PointTransaction::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<OrderStatusLog, $this>
     */
    public function statusLogs(): HasMany
    {
        return $this->hasMany(OrderStatusLog::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_guest' => 'boolean',
            'account_type' => AccountType::class,
            'delivery_latitude' => 'decimal:7',
            'delivery_longitude' => 'decimal:7',
            'subtotal' => 'decimal:2',
            'delivery_charges' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'points_redeemed' => 'integer',
            'tax_percent' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'refund_due' => 'decimal:2',
            'payment_method' => PaymentMethod::class,
            'payment_status' => OrderPaymentStatus::class,
            'order_status' => OrderStatus::class,
            'cancellation_deadline' => 'datetime',
            'cancelled_at' => 'datetime',
            'delivered_at' => 'datetime',
            'expected_delivery_date' => 'date:Y-m-d',
        ];
    }
}
