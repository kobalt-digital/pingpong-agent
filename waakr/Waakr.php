<?php

namespace KobaltDigital\Waakr;

use Closure;
use KobaltDigital\PingPong\Metrics;

/**
 * What an app calls to tell Waakr about itself.
 *
 *     Waakr::metric('orders.pending', fn () => Order::pending()->count());
 *     Waakr::metric('import.lag', fn () => Import::lagInSeconds(), unit: 'seconds');
 */
class Waakr
{
    /**
     * Report a number of the app with every tick, read by `$resolve` on the
     * server that ticks. Registering a name again replaces it.
     *
     * @param  Closure(): (int|float)  $resolve
     * @param  'count'|'percent'|'ms'|'seconds'|'bytes'  $unit
     */
    public static function metric(string $name, Closure $resolve, string $unit = 'count'): void
    {
        app(Metrics::class)->register($name, $resolve, $unit);
    }
}
