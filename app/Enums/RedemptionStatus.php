<?php

namespace App\Enums;

enum RedemptionStatus: string
{
    case Reserved = 'reserved';
    case Given = 'given';
    case Returned = 'returned';
}
