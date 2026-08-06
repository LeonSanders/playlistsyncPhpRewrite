<?php

namespace App\Enums;

enum SyncTrigger: string
{
    case Manual = 'Manual';
    case Scheduled = 'Scheduled';
    case Webhook = 'Webhook';
}
