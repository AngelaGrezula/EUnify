<?php
namespace App\Models\Concerns;

use DateTimeInterface;

/**
 * Serialize model dates with an explicit timezone offset.
 *
 * Laravel serializes model dates as UTC ("...Z") by default. EUnify stores
 * institution wall-clock time in DATETIME columns, so emitting "Z" told the
 * browser the value was UTC and it added the local offset - a session entered
 * as 09:10 was displayed as 17:10.
 *
 * toIso8601String() emits the application timezone's real offset (+08:00), so
 * the browser converts back to exactly the time that was typed.
 *
 * Applied to the models whose dates are rendered directly by a client.
 */
trait SerializesLocalDates
{
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->toIso8601String();
    }
}
