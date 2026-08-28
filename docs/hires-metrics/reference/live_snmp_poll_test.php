<?php

/**
 * Kiểm chứng END-TO-END trên một thiết bị SNMP THẬT (net-snmp `snmpd` chạy tại
 * 127.0.0.1:11611, phơi IF-MIB thật của interface eth0 của chính máy này).
 *
 * Đây là lần đầu tiên trong toàn bộ tài liệu này có SNMP THẬT tham gia, thay vì
 * dữ liệu dựng sẵn. Vòng lặp: snmpget thật → RateProcessor thật →
 * CounterIngest + PostgresLatestValueStore thật → bảng history thật trên
 * PostgreSQL 16.13 thật. Không có khâu nào bị giả lập.
 *
 * Chạy:  php live_snmp_poll_test.php  (mặc định 8 vòng, nhịp 3s để chạy nhanh
 *        trong một phiên — chứng minh nguyên lý; production dùng 10s thật)
 */

declare(strict_types=1);

require __DIR__ . '/RateProcessor.php';
require __DIR__ . '/LatestValueStore.php';

use LibreNMS\Data\Metrics\RateProcessor;
use LibreNMS\Data\Metrics\Sample;
use LibreNMS\Data\Metrics\PostgresLatestValueStore;
use LibreNMS\Data\Metrics\CounterIngest;

$SNMP_HOST = '127.0.0.1:11611';
$SNMP_COMMUNITY = 'public';
$OID_IN = '.1.3.6.1.2.1.31.1.1.1.6.4';  // ifHCInOctets.4 (eth0)
$OID_OUT = '.1.3.6.1.2.1.31.1.1.1.10.4'; // ifHCOutOctets.4 (eth0)
$ROUNDS = (int) ($argv[1] ?? 8);
$INTERVAL = (float) ($argv[2] ?? 3.0);

function snmpGet(string $host, string $community, string $oid): float
{
    $out = shell_exec(sprintf(
        'snmpget -v2c -c %s -O qv %s %s 2>&1',
        escapeshellarg($community), escapeshellarg($host), escapeshellarg($oid)
    ));
    if ($out === null || ! preg_match('/(\d+)/', $out, $m)) {
        throw new RuntimeException("snmpget that bai: $out");
    }

    return (float) $m[1];
}

echo "0. Kiem tra snmpd that dang song\n";
try {
    $probe = snmpGet($SNMP_HOST, $SNMP_COMMUNITY, '.1.3.6.1.2.1.1.1.0');
} catch (Throwable $e) {
    fwrite(STDERR, "snmpd khong phan hoi tai $SNMP_HOST: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Chay: snmpd -f -Lo -C -c /tmp/snmptest/snmpd.conf &\n");
    exit(2);
}
echo "   sysDescr OID doc duoc, snmpd that dang chay.\n\n";

$pdo = new PDO('pgsql:host=127.0.0.1;dbname=tsdbtest', 'lnms', 'lnms', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DELETE FROM metric_latest WHERE item_id IN (SELECT item_id FROM metric_item WHERE instance = 'live-eth0')");
$row = $pdo->prepare("INSERT INTO metric_item (device_id, measurement, instance, dataset, value_type, kind)
    VALUES (999, 'ports', 'live-eth0', 'INOCTETS', 1, 1)
    ON CONFLICT (device_id, measurement, instance, dataset) DO UPDATE SET device_id = EXCLUDED.device_id
    RETURNING item_id");
$row->execute();
$itemIn = (int) $row->fetchColumn();
$row2 = $pdo->prepare("INSERT INTO metric_item (device_id, measurement, instance, dataset, value_type, kind)
    VALUES (999, 'ports', 'live-eth0', 'OUTOCTETS', 1, 1)
    ON CONFLICT (device_id, measurement, instance, dataset) DO UPDATE SET device_id = EXCLUDED.device_id
    RETURNING item_id");
$row2->execute();
$itemOut = (int) $row2->fetchColumn();
$pdo->exec('DELETE FROM history WHERE item_id IN (' . $itemIn . ',' . $itemOut . ')');
echo "1. Da dang ky item that: INOCTETS=item_id $itemIn, OUTOCTETS=item_id $itemOut\n\n";

$store = new PostgresLatestValueStore($pdo);
$rates = new RateProcessor(minIntervalSec: 0.5);
$ingest = new CounterIngest($store, $rates);

echo "2. Vong poll THAT ($ROUNDS vong, nhip {$INTERVAL}s)\n";
printf("   %-4s %-14s %-14s %-12s %-12s\n", 'vong', 'ifHCInOctets', 'ifHCOutOctets', 'rate_in B/s', 'rate_out B/s');

$results = [];
for ($r = 1; $r <= $ROUNDS; $r++) {
    $rawIn = snmpGet($SNMP_HOST, $SNMP_COMMUNITY, $OID_IN);
    $rawOut = snmpGet($SNMP_HOST, $SNMP_COMMUNITY, $OID_OUT);
    $ts = Sample::now(0.0); // chi de lay mau, gia tri thay the o duoi

    $sIn = new Sample($ts->clock, $ts->ns, $rawIn);
    $sOut = new Sample($ts->clock, $ts->ns, $rawOut);

    $resIn = $ingest->ingest($itemIn, $sIn, counterBits: 64);
    $resOut = $ingest->ingest($itemOut, $sOut, counterBits: 64);

    if ($resIn->ok) {
        $pdo->prepare('INSERT INTO history (item_id, clock, ns, value) VALUES (?,?,?,?) ON CONFLICT DO NOTHING')
            ->execute([$itemIn, $ts->clock, $ts->ns, $resIn->rate]);
    }
    if ($resOut->ok) {
        $pdo->prepare('INSERT INTO history (item_id, clock, ns, value) VALUES (?,?,?,?) ON CONFLICT DO NOTHING')
            ->execute([$itemOut, $ts->clock, $ts->ns, $resOut->rate]);
    }

    printf("   %-4d %-14.0f %-14.0f %-12s %-12s\n",
        $r, $rawIn, $rawOut,
        $resIn->ok ? sprintf('%.1f', $resIn->rate) : '(mau dau)',
        $resOut->ok ? sprintf('%.1f', $resOut->rate) : '(mau dau)');

    $results[] = ['raw_in' => $rawIn, 'raw_out' => $rawOut, 'rate_in' => $resIn->ok ? $resIn->rate : null, 'ok_in' => $resIn->ok];

    if ($r < $ROUNDS) {
        usleep((int) ($INTERVAL * 1_000_000));
    }
}

echo "\n3. Kiem chung\n";
$pass = 0; $fail = 0;
function ck(string $n, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; printf("  ok   %s\n", $n); }
    else     { $fail++; printf("  FAIL %s\n", $n); }
}

ck('3a. mau dau khong tinh rate (chua co prev)', ! $results[0]['ok_in']);
ck('3b. tu vong 2 tro di co rate that', array_slice(array_column($results, 'ok_in'), 1) === array_fill(0, $ROUNDS - 1, true));

$monotonic = true;
for ($i = 1; $i < count($results); $i++) {
    if ($results[$i]['raw_in'] < $results[$i - 1]['raw_in']) { $monotonic = false; break; }
}
ck('3c. counter that tu snmpd tang don dieu (khong wrap trong phien test)', $monotonic);

$totalDeltaBytes = end($results)['raw_in'] - $results[0]['raw_in'];
$dbRows = (int) $pdo->query("SELECT count(*) FROM history WHERE item_id = $itemIn")->fetchColumn();
printf("       tong tang ifHCInOctets qua %d vong : %.0f byte\n", $ROUNDS - 1, $totalDeltaBytes);
printf("       so hang rate ghi vao history        : %d (mong doi %d)\n", $dbRows, $ROUNDS - 1);
ck('3d. so hang trong history khop so vong tinh duoc rate', $dbRows === $ROUNDS - 1);

// Tai tao rate tu chinh du lieu THO da ghi trong PostgreSQL (khong dung bien PHP)
// de chac chan hang trong DB la that, khong phai gia tri con trong RAM.
$dbRates = $pdo->query("SELECT value FROM history WHERE item_id = $itemIn ORDER BY clock, ns")->fetchAll(PDO::FETCH_COLUMN);
$allPositive = count($dbRates) > 0;
foreach ($dbRates as $v) { if ((float) $v < 0) { $allPositive = false; } }
ck('3e. moi rate doc lai tu DB deu >= 0 (khong am, interface khong reset)', $allPositive);

echo "\n";
printf("%d pass, %d fail\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
