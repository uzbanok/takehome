<?php

declare(strict_types=1);

namespace App\Api\Order;

/**
 * Calendar granularity of grouped order statistics, backed by the value
 * the API reports in meta.groupBy.
 */
enum GroupBy: string
{
    case Year = 'year';
    case Month = 'month';
    case Day = 'day';
}
