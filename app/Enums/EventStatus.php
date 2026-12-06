<?php

namespace App\Enums;

enum EventStatus: string
{
    case Pending = 'pending';
    case Delivered = 'delivered';
    case Retrying = 'retrying';
    case Failed = 'failed';   // also the "dead-letter" state
}
