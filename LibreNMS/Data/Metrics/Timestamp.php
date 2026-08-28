<?php

/**
 * Timestamp.php
 *
 * The moment a measurement was taken, as opposed to the moment a datastore got
 * around to writing it.
 *
 * Every datastore in LibreNMS used to invent this value at write time, because
 * WriteInterface::write() had nowhere to carry it:
 *
 *   Rrd.php          'N:'                            (rrdtool's own now)
 *   InfluxDB.php     (int) floor(microtime(true))
 *   InfluxDBv2.php   microtime(true), client precision S
 *   Graphite.php     Carbon::now()->timestamp
 *   OpenTSDB.php     time()
 *
 * The gap between measuring and writing is noise at a 300s step. At 10s it is
 * the dominant error: a device with several hundred ports is walked once, then
 * written port by port, so the last write can land many seconds after the SNMP
 * response that produced it. The sample then lands in the wrong bucket, or gets
 * rejected outright for going backwards relative to a neighbouring write.
 *
 * The real measurement time already existed at the call sites -- $polled in
 * includes/polling/ports.inc.php is set immediately after the walk completes.
 * It simply had no route to the datastore. This class is that route.
 *
 * @link       https://www.librenms.org
 */

declare(strict_types=1);

namespace LibreNMS\Data\Metrics;

final class Timestamp
{
    /**
     * @param  int  $sec  Unix epoch seconds.
     * @param  int  $ns  Nanoseconds within that second, [0, 1e9).
     */
    public function __construct(
        public readonly int $sec,
        public readonly int $ns = 0,
    ) {
        if ($ns < 0 || $ns >= 1_000_000_000) {
            throw new \InvalidArgumentException("Timestamp ns out of range: $ns");
        }
    }

    /**
     * Wall clock now.
     *
     * Deliberately microtime() and not hrtime(): hrtime is monotonic but its
     * epoch is arbitrary (typically boot), so it cannot produce the absolute
     * seconds every backend stores. Real resolution here is microseconds, so ns
     * is always a multiple of 1000, and the value can step backwards when NTP
     * adjusts the clock. Consumers that care must compare timestamps rather
     * than assume monotonicity -- see RateProcessor.
     */
    public static function now(): self
    {
        return self::fromFloat(microtime(true));
    }

    public static function fromFloat(float $unix): self
    {
        $sec = (int) floor($unix);

        // round() can carry to 1e9 exactly at the top of a second; fold it.
        $ns = (int) round(($unix - $sec) * 1_000_000_000);
        if ($ns >= 1_000_000_000) {
            $sec++;
            $ns -= 1_000_000_000;
        }

        return new self($sec, $ns);
    }

    /** For call sites holding a plain `time()` value, such as $polled. */
    public static function fromUnix(int $seconds): self
    {
        return new self($seconds, 0);
    }

    public function toFloat(): float
    {
        return $this->sec + $this->ns / 1_000_000_000;
    }

    public function toMillis(): int
    {
        return $this->sec * 1_000 + intdiv($this->ns, 1_000_000);
    }

    public function toMicros(): int
    {
        return $this->sec * 1_000_000 + intdiv($this->ns, 1_000);
    }

    public function toNanos(): int
    {
        return $this->sec * 1_000_000_000 + $this->ns;
    }

    /**
     * Seconds since $earlier, keeping sub-second precision. May be negative.
     */
    public function secondsSince(self $earlier): float
    {
        return ($this->sec - $earlier->sec) + ($this->ns - $earlier->ns) / 1_000_000_000;
    }

    public function isAfter(self $other): bool
    {
        return $this->sec > $other->sec
            || ($this->sec === $other->sec && $this->ns > $other->ns);
    }

    /**
     * The timestamp field of an `rrdtool update` line.
     *
     * rrdtool takes whole seconds only, so sub-second precision is dropped
     * here. That is a limit of RRD, not of this class -- which is one more
     * reason the high-resolution tier does not live in RRD.
     */
    public function forRrd(): string
    {
        return (string) $this->sec;
    }

    public function __toString(): string
    {
        return sprintf('%d.%09d', $this->sec, $this->ns);
    }
}
