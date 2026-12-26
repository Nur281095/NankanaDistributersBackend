<?php

namespace App\Enums;

enum PointTransactionType: string
{
    case Earn = 'earn';
    case Bonus = 'bonus';
    case Redeem = 'redeem';
    case Return = 'return';
    case Reversal = 'reversal';
    case Adjust = 'adjust';
}
