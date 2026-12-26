<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Received = 'received';
    case Packed = 'packed';
    case OnWay = 'on_way';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case OutOfStock = 'out_of_stock';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Just placed',
            self::Packed => 'In progress',
            self::OnWay => 'On way',
            self::Delivered => 'Delivered',
            self::Cancelled => 'Cancelled',
            self::OutOfStock => 'Out of stock',
        };
    }
}
