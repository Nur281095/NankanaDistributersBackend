<?php

namespace App\Filament\Support;

use App\Enums\CustomerArea;
use App\Models\AppNotification;
use App\Models\GuestCustomer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Closure;
use Filament\Infolists\Components\ViewEntry;
use Filament\Tables\Columns\ViewColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

final class CustomerIdentity
{
    public static function column(string $name): ViewColumn
    {
        return ViewColumn::make($name)->view('filament.customer-identity.column',
            fn (Model $record): array => ['identity' => self::forRecord($record)],
        );
    }

    public static function entry(string $name, ?Closure $relatedRecord = null): ViewEntry
    {
        return ViewEntry::make($name)->view('filament.customer-identity.entry',
            fn (Model $record): array => [
                'identity' => self::forRecord($relatedRecord === null ? $record : $relatedRecord($record)),
            ],
        );
    }

    public static function title(Model $record): HtmlString
    {
        return new HtmlString(view('filament.customer-identity.profile', ['identity' => self::forRecord($record)])->render());
    }

    public static function searchOrder(Builder $query, string $search): Builder
    {
        $term = "%{$search}%";

        return $query->whereLike('customer_name', $term)
            ->orWhereHas('user', fn (Builder $user): Builder => $user
                ->whereLike('name', $term)
                ->orWhereLike('shop_name', $term)
                ->orWhereLike('area', $term));
    }

    /** @return array{name: ?string, shop: ?string, area: ?string, initials: string, photo: ?string} */
    public static function forRecord(?Model $record): array
    {
        if ($record instanceof Payment) {
            $record = $record->order;
        }

        $user = match (true) {
            $record instanceof User => $record,
            $record instanceof Order, $record instanceof AppNotification => $record->user,
            default => null,
        };

        $name = $user?->name ?? match (true) {
            $record instanceof Order => $record->customer_name,
            $record instanceof GuestCustomer => $record->name,
            default => null,
        };
        $area = $user?->area;
        $areaLabel = $area === null ? null : (CustomerArea::tryFrom($area)?->label() ?? $area);
        $photo = $user?->profile_photo_path;

        return [
            'name' => $name,
            'shop' => $user?->shop_name,
            'area' => $areaLabel ?? match (true) {
                $record instanceof Order && $user === null => $record->area,
                $record instanceof GuestCustomer => $record->city,
                default => null,
            },
            'initials' => Str::of($name ?? '')->squish()->explode(' ')->take(2)
                ->map(fn (string $word): string => Str::substr($word, 0, 1))->implode(''),
            'photo' => $photo !== null && ! $user->trashed()
                ? route('filament.admin.customers.photo', [$user, basename($photo)])
                : null,
        ];
    }
}
