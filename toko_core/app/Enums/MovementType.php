<?php

namespace App\Enums;

enum MovementType: string
{
    case IN_PURCHASE = 'IN_PURCHASE';
    case OUT_DELIVERY = 'OUT_DELIVERY';
    case IN_RETURN = 'IN_RETURN';
    case TRANSFER_OUT = 'TRANSFER_OUT';
    case TRANSFER_IN = 'TRANSFER_IN';
    case ADJUSTMENT = 'ADJUSTMENT';
    case OFFCUT_CONVERSION = 'OFFCUT_CONVERSION';
}
