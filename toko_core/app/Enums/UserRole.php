<?php

namespace App\Enums;

enum UserRole: string
{
    case OWNER = 'OWNER';
    case ADMIN_GUDANG = 'ADMIN_GUDANG';
    case KASIR = 'KASIR';
    case SUPIR = 'SUPIR';
}
