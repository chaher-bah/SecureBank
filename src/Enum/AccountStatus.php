<?php

namespace App\Enum;

enum AccountStatus: string
{
    case ACTIVE = 'active';
    case PENDING = 'pending';
    case FROZEN = 'frozen';
    case CLOSED = 'closed';
    case CLOSURE_REQUESTED = 'closure_requested';
}
?>