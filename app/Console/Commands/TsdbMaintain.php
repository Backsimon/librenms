<?php

/**
 * TsdbMaintain.php
 *
 * Rolls raw samples up into the two trend tiers and drops expired partitions.
 *
 * Equivalent to Zabbix's trend writer plus its housekeeper, with one deliberate
 * difference: Zabbix keeps a single hourly trend tier, which suits its 1-minute
 * default interval. At a 10s interval an hourly tier is too coarse to bridge to
 * -- a 7 day window is 60480 raw rows or 168 hourly points, with nothing usable
 * in between -- so there is a 5 minute tier as well.
 *
 * Deletion is DROP PARTITION, never DELETE. A rolling DELETE on a table taking
 * thousands of inserts per second produces bloat faster than autovacuum can
 * reclaim it; dropping a partition is a catalogue operation.
 */

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use App\Facades\LibrenmsConfig;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\InputOption;

class TsdbMaintain extends LnmsCommand
{
    protected $name = 'tsdb:maintain';

    /** Tier definitions: table, bucket width, partition width, default retention. */
    private const TIERS = [
        'trend_5m' => ['bucket' => 300, 'partition' => 2592000, 'retention_key' => 'tsdb.retention.trend_5m', 'retention' => 7776000],
        'trend_1h' => ['bucket' => 3600, 'partition' => 31536000, 'retention_key' => 'tsdb.retention.trend_1h', 'retention' => 63072000],
    ];

    public function __construct()
    {
        parent::__construct();
        $this->addOption('no-rollup', null, InputOption::VALUE_NONE, 'Only run housekeeping');
        $this->addOption('no-housekeeping', null, InputOption::VALUE_NONE, 'Only run rollup');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would happen, change nothing');
    }

    public function handle(): int
    {
        $db = DB::connection(LibrenmsConfig::get('tsdb.connection', 'tsdb'));
        $dry = (bool) $this->option('dry-run');

        if (! $this->option('no-rollup')) {
            // 5m is built from raw history; 1h is built from the 5m tier rather
            // than from raw. Re-aggregating an average of averages is only valid
            // because each 5m row carries `num`, so the 1h average is weighted
            // by it. Dropping num would silently bias every hourly figure
            // whenever a bucket had fewer samples than its neighbours.
            $this->rollup($db, 'history', 'trend_5m', 300, $dry);
            $this->rollupFromTrend($db, 'trend_5m', 'trend_1h', 3600, $dry);
        }

        if (! $this->option('no-housekeeping')) {
            $this->housekeep($db, 'history', (int) LibrenmsConfig::get('tsdb.retention.history', 172800), $dry);
            foreach (self::TIERS as $table => $tier) {
                $this->housekeep($db, $table, (int) LibrenmsConfig::get($tier['retention_key'], $tier['retention']), $dry);
            }
        }

        return 0;
    }

    /**
     * Aggregate closed buckets from the raw table into a trend tier.
     *
     * Only buckets that have fully elapsed are written. Rolling up the bucket
     * currently being filled would store a partial average and then never
     * revisit it, so recent history would read lower than it really was.
     */
    private function rollup(\Illuminate\Database\ConnectionInterface $db, string $from, string $to, int $bucket, bool $dry): void
    {
        $last = (int) ($db->selectOne("SELECT coalesce(max(clock), 0) AS c FROM $to")->c ?? 0);
        $cutoff = (intdiv(time(), $bucket) * $bucket); // start of the open bucket
        $start = $last > 0 ? $last + $bucket : $cutoff - $bucket * 288;

        if ($start >= $cutoff) {
            $this->line("$to: up to date");

            return;
        }

        if ($dry) {
            $this->line(sprintf('%s: would aggregate %d buckets (%d..%d)', $to, intdiv($cutoff - $start, $bucket), $start, $cutoff));

            return;
        }

        $this->ensureTrendPartitions($db, $to, $start, $cutoff);

        $written = $db->affectingStatement(
            // GROUP BY 1, 2 rather than repeating the bucket expression.
            // PostgreSQL matches GROUP BY expressions syntactically, and a
            // placeholder is not equal to a different placeholder even when
            // both are bound to the same value -- repeating "(clock / ?) * ?"
            // in GROUP BY fails with "column clock must appear in the GROUP BY
            // clause". Positional references sidestep it and cannot drift.
            "INSERT INTO $to (item_id, clock, num, value_min, value_avg, value_max)
             SELECT item_id, (clock / ?) * ?, count(*), min(value), avg(value), max(value)
             FROM $from
             WHERE clock >= ? AND clock < ?
             GROUP BY 1, 2
             ON CONFLICT (item_id, clock) DO NOTHING",
            [$bucket, $bucket, $start, $cutoff]
        );

        $this->info("$to: wrote $written buckets");
    }

    /** Same, but weighted by `num` because the source is already aggregated. */
    private function rollupFromTrend(\Illuminate\Database\ConnectionInterface $db, string $from, string $to, int $bucket, bool $dry): void
    {
        $last = (int) ($db->selectOne("SELECT coalesce(max(clock), 0) AS c FROM $to")->c ?? 0);
        $cutoff = intdiv(time(), $bucket) * $bucket;
        $start = $last > 0 ? $last + $bucket : $cutoff - $bucket * 24;

        if ($start >= $cutoff) {
            $this->line("$to: up to date");

            return;
        }

        if ($dry) {
            $this->line(sprintf('%s: would aggregate %d buckets', $to, intdiv($cutoff - $start, $bucket)));

            return;
        }

        $this->ensureTrendPartitions($db, $to, $start, $cutoff);

        $written = $db->affectingStatement(
            "INSERT INTO $to (item_id, clock, num, value_min, value_avg, value_max)
             SELECT item_id, (clock / ?) * ?, sum(num), min(value_min),
                    sum(value_avg * num) / nullif(sum(num), 0), max(value_max)
             FROM $from
             WHERE clock >= ? AND clock < ?
             GROUP BY 1, 2
             ON CONFLICT (item_id, clock) DO NOTHING",
            [$bucket, $bucket, $start, $cutoff]
        );

        $this->info("$to: wrote $written buckets");
    }

    private function ensureTrendPartitions(\Illuminate\Database\ConnectionInterface $db, string $table, int $start, int $end): void
    {
        $width = self::TIERS[$table]['partition'];
        for ($t = intdiv($start, $width) * $width; $t <= $end; $t += $width) {
            $db->select('SELECT metric_ensure_partition(?, ?, ?)', [$table, $t, $width]);
        }
    }

    private function housekeep(\Illuminate\Database\ConnectionInterface $db, string $table, int $retentionSec, bool $dry): void
    {
        if ($retentionSec <= 0) {
            $this->line("$table: retention disabled, keeping everything");

            return;
        }

        $cutoff = time() - $retentionSec;

        if ($dry) {
            $this->line("$table: would drop partitions ending before $cutoff");

            return;
        }

        $dropped = $db->select('SELECT * FROM metric_drop_partitions_before(?, ?)', [$table, $cutoff]);

        // Report the real list rather than "cleaned up": if nothing was
        // eligible that is worth knowing, and so is which partitions went.
        $this->info($dropped === []
            ? "$table: no partitions past retention"
            : "$table: dropped " . implode(', ', array_map(fn ($r) => reset($r), array_map('get_object_vars', $dropped))));
    }
}
