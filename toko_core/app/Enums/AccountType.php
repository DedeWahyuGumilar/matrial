<?php

namespace App\Enums;

enum AccountType: string
{
    case CASH_DRAWER = 'CASH_DRAWER';
    case SAFE = 'SAFE';
    case BANK = 'BANK';
}
