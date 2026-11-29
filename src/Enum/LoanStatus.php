<?php

namespace App\Enum;

enum LoanStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case ACTIVE = 'active';
    case PAID_OFF = 'paid_off';
}
?>