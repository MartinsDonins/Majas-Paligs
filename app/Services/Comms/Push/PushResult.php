<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

/**
 * Outcome of one delivery attempt: delivered, `gone` (404 / 410 — the browser unsubscribed; delete the row) or a
 * temporary failure (counted; the row is dropped after 10 in a row).
 */
enum PushResult: string
{
    case Delivered = 'delivered';
    case Gone = 'gone';
    case Failed = 'failed';
}
