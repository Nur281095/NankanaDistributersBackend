<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\ChangedByType;
use App\Enums\ShopVerificationStatus;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'phone', 'area', 'shop_name', 'password', 'status'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /** @var array<string, mixed> */
    protected $attributes = [
        'shop_verification_status' => 'unverified',
        'account_type' => 'shop',
        'must_change_password' => false,
    ];

    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            if ($user->isDirty('phone')) {
                $user->phone_verified_at = null;
                $user->phone_verified_method = null;
            }
        });

        static::deleting(function (User $user): void {
            $user->tokens()->delete();
        });

        static::forceDeleting(function (User $user): void {
            OrderStatusLog::query()
                ->where('changed_by_type', ChangedByType::Customer)
                ->where('changed_by', $user->id)
                ->update(['changed_by' => null]);
        });
    }

    /**
     * @return HasMany<PointTransaction, $this>
     */
    public function pointTransactions(): HasMany
    {
        return $this->hasMany(PointTransaction::class);
    }

    /**
     * @return HasMany<CustomerAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    /**
     * @return HasOne<Cart, $this>
     */
    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<DeviceToken, $this>
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * @return HasMany<AppNotification, $this>
     */
    public function notifications(): HasMany
    {
        return $this->hasMany(AppNotification::class);
    }

    /**
     * @return HasMany<ShopVerification, $this>
     */
    public function shopVerifications(): HasMany
    {
        return $this->hasMany(ShopVerification::class);
    }

    public function canEditHomeLayout(): bool
    {
        return $this->status === UserStatus::Active && $this->can_edit_home_layout === true;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'offer_notifications_opted_in_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'status' => UserStatus::class,
            'can_edit_home_layout' => 'boolean',
            'shop_verification_status' => ShopVerificationStatus::class,
            'shop_verified_at' => 'datetime',
            'account_type' => AccountType::class,
            'must_change_password' => 'boolean',
            'password' => 'hashed',
        ];
    }
}
