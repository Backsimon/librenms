<?php

/**
 * Tsdb.php
 *
 * High-resolution metric store, modelled on Zabbix's history/trends split.
 *
 * Why this exists alongside RRD:
 *   - RRD's geometry is fixed at create time. The default RRA keeps 2016 raw
 *     rows, which is 7 days at a 300s step but only 5.6 hours at 10s.
 *   - RRD normalises every sample onto its step. A rate divided by a nominal
 *     step instead of the interval that actually elapsed is wrong by exactly
 *     the jitter -- 4% at 10s with 0.4s of drift.
 *   - One file per port, read-modify-written on every update, does not survive
 *     a 30x increase in write rate.
 *
 * What it does NOT try to be: a replacement for RRD's graph rendering. This
 * writes data. Reading is SQL, which Grafana speaks natively.
 *
 * Two invariants, both load-bearing:
 *
 *  1. Counters are turned into rates using the REAL elapsed time between two
 *     samples, at nanosecond precision, never a nominal interval.
 *  2. The "previous sample" mark only ever moves FORWARD. A slow poller that
 *     finishes late cannot drag it back and make the next interval re-count
 *     traffic that was already reported. This is the anti-double-count gate,
 *     and it is enforced in SQL rather than in PHP so that two poller processes
 *     racing on one device are serialised by the database.
 *
 * @link       https://www.librenms.org
 */

declare(strict_types=1);

namespace LibreNMS\Data\Store;

use App\Facades\LibrenmsConfig;
use App\Polling\Measure\Measurement;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Data\Metrics\Timestamp;
use LibreNMS\RRD\RrdDefinition;

class Tsdb extends BaseDatastore
{
    /** rrd types that represent a monotonically increasing counter. */
    private const COUNTER_TYPES = ['COUNTER', 'DERIVE', 'DCOUNTER', 'DDERIVE'];

    private const KIND_GAUGE = 0;
    private const KIND_COUNTER = 1;

    /** Resolved item ids, keyed by the natural key. Lives for one poll process. */
    private array $itemCache = [];

    /** Partition windows already ensured this process, keyed "table:start". */
    private array $partitionCache = [];

    /** Pending history rows, flushed in batches. */
    private array $pending = [];

    private bool $disabled = false;

    /**
     * Connection override for tests, set via useConnection(). Deliberately
     * NOT a constructor parameter.
     *
     * A real bug caught by actually running this class through Laravel's
     * container (not just unit-testing its SQL against raw PDO, which never
     * exercises the container at all): a constructor parameter typed
     * `?ConnectionInterface $db = null` looks like an optional override, but
     * Laravel's container auto-wires ANY class/interface-typed constructor
     * parameter it can resolve -- and ConnectionInterface IS resolvable, to
     * the default connection. The `null` default is only used if resolution
     * FAILS; since it never fails, `$db` was silently populated with the
     * MySQL connection on every single construction, and `$this->db ?? $conn`
     * always took the (wrong) injected branch. Every write from a live poll
     * hit MySQL with PostgreSQL syntax and failed with a 1064 error that
     * `Tsdb::write()`'s own catch-all swallowed -- so nothing crashed, and
     * `[0;32mTSDB[0m [0/0.00s]` in the poller summary was the only visible
     * symptom. Caught only by running device:poll against a live database
     * and checking that rows actually landed, not by testing SQL strings.
     *
     * Fix: remove the type hint from DI's reach entirely. A plain, untyped
     * property cannot be auto-wired -- the container only introspects typed
     * parameters -- so it is simply left at its default.
     */
    private ?ConnectionInterface $testConnection = null;

    public function __construct(
        private readonly int $batchSize = 500,
        /** Reject a rate computed over an interval shorter than this. */
        private readonly float $minIntervalSec = 1.0,
    ) {
        parent::__construct();
    }

    /** Returns a clone bound to $db, for tests. Never used in production. */
    public function useConnection(ConnectionInterface $db): static
    {
        $clone = clone $this;
        $clone->testConnection = $db;

        return $clone;
    }

    public function getName(): string
    {
        return 'TSDB';
    }

    public static function isEnabled(): bool
    {
        return LibrenmsConfig::get('tsdb.enable', false);
    }

    private function connection(): ConnectionInterface
    {
        return $this->testConnection ?? DB::connection(LibrenmsConfig::get('tsdb.connection', 'tsdb'));
    }

    /**
     * @inheritDoc
     */
    public function write(string $measurement, array $fields, array $tags = [], array $meta = [], ?Timestamp $timestamp = null): void
    {
        if ($this->disabled) {
            return;
        }

        $stat = Measurement::start('write');
        $timestamp ??= Timestamp::now();
        $device = $this->getDevice($meta);

        // The rrd definition is the only place that records gauge vs counter.
        // Without it we cannot tell a byte counter from a temperature, and
        // guessing would silently turn counters into meaningless raw graphs.
        $types = $meta['rrd_def'] instanceof RrdDefinition
            ? $meta['rrd_def']->getDatasetTypes()
            : [];

        $instance = $this->instanceName($meta, $measurement);

        $samples = [];
        foreach ($fields as $name => $value) {
            // null is "not measured this round" and must stay absent, not
            // become a zero that reads as a real observation.
            if ($value === null || ! is_numeric($value)) {
                continue;
            }

            // Fields absent from the rrd definition are derived extras that the
            // Rrd store filters out (Rrd.php filters on isValidDataset). Two of
            // them, ifInBits_rate and friends, are rates this store computes
            // itself from the raw counters -- storing both would duplicate the
            // series and freeze in whatever the poller happened to calculate.
            if ($types !== [] && ! isset($types[$name])) {
                continue;
            }

            $type = $types[$name] ?? 'GAUGE';
            $samples[] = [
                'dataset' => (string) $name,
                'value' => (float) $value,
                'kind' => in_array($type, self::COUNTER_TYPES, true)
                    ? self::KIND_COUNTER
                    : self::KIND_GAUGE,
            ];
        }

        if ($samples === []) {
            return;
        }

        try {
            $this->ingest($device->device_id, $measurement, $instance, $samples, $timestamp);
            $this->recordStatistic($stat->end());
        } catch (\Throwable $e) {
            // Never let a metric store take the poll down with it.
            Log::error('TSDB write failed: ' . $e->getMessage());
        }
    }

    /**
     * Resolve items, apply the monotonic gate, turn counters into rates, and
     * queue the resulting points.
     */
    private function ingest(int $deviceId, string $measurement, string $instance, array $samples, Timestamp $ts): void
    {
        $itemIds = [];
        foreach ($samples as $i => $s) {
            $itemIds[$i] = $this->itemId($deviceId, $measurement, $instance, $s['dataset'], $s['kind']);
        }

        // Gauges need no previous value, so they skip the round trip entirely.
        $counters = array_filter($samples, fn ($s) => $s['kind'] === self::KIND_COUNTER);

        $swapped = $counters === []
            ? []
            : $this->swapLatest(array_map(fn ($i) => [
                'item_id' => $itemIds[$i],
                'value' => $samples[$i]['value'],
            ], array_keys($counters)), $ts);

        foreach ($samples as $i => $s) {
            $itemId = $itemIds[$i];

            if ($s['kind'] === self::KIND_GAUGE) {
                $this->queue($itemId, $ts, $s['value']);
                continue;
            }

            $state = $swapped[$itemId] ?? null;

            // Not accepted means another process already wrote a newer sample
            // for this item. Emitting anything here is precisely the
            // double-count: the interval is already accounted for.
            if ($state === null || ! $state['accepted']) {
                continue;
            }

            $rate = $this->rate($state, $s['value'], $ts);
            if ($rate !== null) {
                $this->queue($itemId, $ts, $rate);
            }
        }

        if (count($this->pending) >= $this->batchSize) {
            $this->flush();
        }
    }

    /**
     * Change-per-second, with the same rejection rules Zabbix applies in
     * item_preproc.c: no previous sample, a counter that went backwards, or a
     * non-advancing clock all yield null. Null means "write nothing" -- a gap
     * is the truth, a zero is a fabricated observation.
     */
    private function rate(array $state, float $value, Timestamp $ts): ?float
    {
        if ($state['prev_clock'] === null) {
            return null; // first ever sample for this item
        }

        $prev = new Timestamp((int) $state['prev_clock'], (int) $state['prev_ns']);
        $interval = $ts->secondsSince($prev);

        if ($interval <= 0.0 || $interval < $this->minIntervalSec) {
            return null;
        }

        $delta = $value - (float) $state['prev_value'];

        // Wrapped, or the device reset its counters. One wrap and N wraps are
        // indistinguishable from here, so we do not guess.
        if ($delta < 0.0) {
            return null;
        }

        return $delta / $interval;
    }

    /**
     * Atomically advance metric_latest for a batch of items, returning each
     * item's PREVIOUS sample and whether the new one won.
     *
     * The WHERE on DO UPDATE is the whole point: PostgreSQL takes a row lock
     * for the conflicting row, so two poller processes hitting the same item
     * are serialised, and the one carrying the older timestamp updates nothing.
     *
     * @return array<int, array{accepted: bool, prev_clock: ?int, prev_ns: ?int, prev_value: ?float}>
     */
    private function swapLatest(array $rows, Timestamp $ts): array
    {
        $values = [];
        $bindings = [];
        foreach ($rows as $r) {
            $values[] = '(?::bigint, ?::bigint, ?::integer, ?::double precision)';
            array_push($bindings, $r['item_id'], $ts->sec, $ts->ns, $r['value']);
        }

        $sql = 'WITH incoming (item_id, clock, ns, value) AS (VALUES ' . implode(',', $values) . '),
            before AS (
                SELECT l.item_id, l.clock, l.ns, l.value
                FROM metric_latest l
                JOIN incoming i ON i.item_id = l.item_id
            ),
            upsert AS (
                INSERT INTO metric_latest (item_id, clock, ns, value)
                SELECT item_id, clock, ns, value FROM incoming
                ON CONFLICT (item_id) DO UPDATE
                    SET clock = EXCLUDED.clock, ns = EXCLUDED.ns, value = EXCLUDED.value
                    WHERE (metric_latest.clock, metric_latest.ns)
                        < (EXCLUDED.clock, EXCLUDED.ns)
                RETURNING item_id
            )
            SELECT i.item_id,
                   (EXISTS (SELECT 1 FROM upsert u WHERE u.item_id = i.item_id)) AS accepted,
                   b.clock AS prev_clock, b.ns AS prev_ns, b.value AS prev_value
            FROM incoming i
            LEFT JOIN before b ON b.item_id = i.item_id';

        $out = [];
        foreach ($this->connection()->select($sql, $bindings) as $row) {
            $out[(int) $row->item_id] = [
                'accepted' => (bool) $row->accepted,
                'prev_clock' => $row->prev_clock === null ? null : (int) $row->prev_clock,
                'prev_ns' => $row->prev_ns === null ? null : (int) $row->prev_ns,
                'prev_value' => $row->prev_value === null ? null : (float) $row->prev_value,
            ];
        }

        return $out;
    }

    /**
     * Look up, or lazily register, the item id for one series.
     *
     * The registry replaces the (rrd filename, dataset name) pair, which only
     * ever existed inside the rrd files themselves -- nothing in LibreNMS could
     * enumerate the metrics that exist.
     */
    private function itemId(int $deviceId, string $measurement, string $instance, string $dataset, int $kind): int
    {
        $key = "$deviceId|$measurement|$instance|$dataset";
        if (isset($this->itemCache[$key])) {
            return $this->itemCache[$key];
        }

        $db = $this->connection();

        // ON CONFLICT DO UPDATE rather than DO NOTHING: DO NOTHING returns no
        // row on conflict, which would need a second round trip on every
        // existing item. The no-op SET makes RETURNING always fire.
        $row = $db->selectOne(
            'INSERT INTO metric_item (device_id, measurement, instance, dataset, kind, interval_ms)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (device_id, measurement, instance, dataset)
                 DO UPDATE SET device_id = EXCLUDED.device_id
             RETURNING item_id',
            [$deviceId, $measurement, $instance, $dataset, $kind,
                (int) LibrenmsConfig::get('tsdb.default_interval_ms', 300000)]
        );

        return $this->itemCache[$key] = (int) $row->item_id;
    }

    private function queue(int $itemId, Timestamp $ts, float $value): void
    {
        $this->pending[] = [$itemId, $ts->sec, $ts->ns, $value];
    }

    /**
     * Write queued points.
     *
     * ON CONFLICT DO NOTHING against the (item_id, clock, ns) primary key makes
     * a replayed batch a no-op instead of a duplicate.
     */
    public function flush(): void
    {
        if ($this->pending === []) {
            return;
        }

        $rows = $this->pending;
        $this->pending = [];

        try {
            $this->ensurePartitions($rows);

            $placeholders = implode(',', array_fill(0, count($rows), '(?,?,?,?)'));
            $bindings = array_merge(...array_map(fn ($r) => $r, $rows));

            $this->connection()->statement(
                "INSERT INTO history (item_id, clock, ns, value) VALUES $placeholders
                 ON CONFLICT DO NOTHING",
                $bindings
            );
        } catch (\Throwable $e) {
            Log::error('TSDB flush failed, ' . count($rows) . ' points dropped: ' . $e->getMessage());
        }
    }

    /**
     * Create the daily partitions the queued rows need.
     *
     * Not optional. Measured on PostgreSQL 16: an INSERT where a SINGLE row has
     * no matching partition fails the WHOLE statement -- a batch of 500 points
     * is lost because one device's clock drifted. The schema also declares a
     * DEFAULT partition as a second line of defence, but relying on it alone
     * would quietly pile skewed samples into one unpartitioned heap.
     */
    private function ensurePartitions(array $rows): void
    {
        $width = 86400;
        $windows = [];
        foreach ($rows as $r) {
            $windows[intdiv($r[1], $width) * $width] = true;
        }

        foreach (array_keys($windows) as $start) {
            $key = "history:$start";
            if (isset($this->partitionCache[$key])) {
                continue;
            }

            $this->connection()->select('SELECT metric_ensure_partition(?, ?, ?)', ['history', $start, $width]);
            $this->partitionCache[$key] = true;
        }
    }

    public function terminate(): void
    {
        $this->flush();
    }

    /**
     * Instance name: what distinguishes two series of the same measurement on
     * one device. rrd_name is already exactly that discriminator (it is what
     * makes the filenames unique), so reuse it rather than inventing a second
     * naming scheme that would drift from it.
     */
    private function instanceName(array $meta, string $measurement): string
    {
        $name = $meta['rrd_name'] ?? $measurement;

        if (is_array($name)) {
            $name = implode('-', array_filter($name, fn ($p) => $p !== null && $p !== ''));
        }

        return (string) $name;
    }
}
