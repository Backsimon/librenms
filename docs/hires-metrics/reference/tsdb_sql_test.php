<?php

/**
 * Chạy ĐÚNG các câu SQL trong LibreNMS/Data/Store/Tsdb.php trên PostgreSQL thật.
 *
 * Không boot được Laravel ở đây, nên test này trích nguyên văn SQL ra khỏi
 * Tsdb.php (bằng cách đọc chính file đó, không chép tay — nếu file đổi mà test
 * không đổi thì test sẽ hỏng, đúng như mong muốn) và chạy qua PDO.
 *
 * Chạy:  php tsdb_sql_test.php "pgsql:host=127.0.0.1;dbname=tsdbtest" lnms lnms
 */

declare(strict_types=1);

$dsn = $argv[1] ?? 'pgsql:host=127.0.0.1;dbname=tsdbtest';
$user = $argv[2] ?? 'lnms';
$pass = $argv[3] ?? 'lnms';

$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pass_n = 0;
$fail_n = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass_n, $fail_n;
    if ($ok) { $pass_n++; printf("  ok   %s\n", $name); }
    else     { $fail_n++; printf("  FAIL %s%s\n", $name, $detail === '' ? '' : "  <- $detail"); }
}

// ---------------------------------------------------------------------------
// Trích SQL từ chính Tsdb.php, để test không trôi khỏi code thật.
// ---------------------------------------------------------------------------
$src = @file_get_contents(__DIR__ . '/Tsdb.php')
    ?: @file_get_contents('/workspace/librenms/librenms/LibreNMS/Data/Store/Tsdb.php');
if ($src === false) {
    fwrite(STDERR, "Khong doc duoc Tsdb.php\n");
    exit(2);
}

function extractSql(string $src, string $marker, string $terminator): string
{
    $i = strpos($src, $marker);
    if ($i === false) { throw new RuntimeException("Khong tim thay SQL: $marker"); }
    $j = strpos($src, $terminator, $i);

    return substr($src, $i, $j - $i);
}

$swapSql = "WITH incoming" . explode("WITH incoming", explode("';", explode('$sql = \'WITH incoming', $src)[1])[0])[0];
$swapSql = 'WITH incoming' . explode("';", explode('$sql = \'WITH incoming', $src)[1])[0];
$itemSql = "INSERT INTO metric_item" . explode('RETURNING item_id', explode("'INSERT INTO metric_item", $src)[1])[0] . 'RETURNING item_id';

echo "Da trich SQL tu Tsdb.php:\n";
echo "  swapLatest : " . strlen($swapSql) . " ky tu\n";
echo "  itemId     : " . strlen($itemSql) . " ky tu\n\n";

// ---------------------------------------------------------------------------
$pdo->exec('TRUNCATE metric_item, metric_latest RESTART IDENTITY CASCADE');
$pdo->exec('DROP TABLE IF EXISTS history_p1699920000, history_p1700006400');

echo "A. Dang ky item (itemId)\n";

function itemId(PDO $pdo, string $sql, int $dev, string $meas, string $inst, string $ds, int $kind): int
{
    $st = $pdo->prepare($sql);
    $st->execute([$dev, $meas, $inst, $ds, $kind, 10000]);

    return (int) $st->fetchColumn();
}

$in = itemId($pdo, $itemSql, 1, 'ports', 'port-id-1', 'INOCTETS', 1);
$out = itemId($pdo, $itemSql, 1, 'ports', 'port-id-1', 'OUTOCTETS', 1);
$temp = itemId($pdo, $itemSql, 1, 'sensors', 'temp-1', 'sensor', 0);
check('A1. ba item nhan ba id khac nhau', count(array_unique([$in, $out, $temp])) === 3);

$again = itemId($pdo, $itemSql, 1, 'ports', 'port-id-1', 'INOCTETS', 1);
check('A2. goi lai tra ve CUNG id (khong tao trung)', $again === $in, "in=$in again=$again");
check('A3. bang metric_item co dung 3 hang',
    (int) $pdo->query('SELECT count(*) FROM metric_item')->fetchColumn() === 3);

// ---------------------------------------------------------------------------
echo "\nB. Cong CAS don dieu (swapLatest)\n";

/** @return array<int, array{accepted:bool,prev_clock:?int,prev_ns:?int,prev_value:?float}> */
function swap(PDO $pdo, string $tpl, array $rows, int $sec, int $ns): array
{
    $values = [];
    $bind = [];
    foreach ($rows as [$itemId, $value]) {
        $values[] = '(?::bigint, ?::bigint, ?::integer, ?::double precision)';
        array_push($bind, $itemId, $sec, $ns, $value);
    }
    $sql = str_replace('VALUES ' . "' . implode(',', \$values) . '", 'VALUES ' . implode(',', $values), $tpl);
    // template trong nguon la chuoi PHP noi bang implode; dung lai o day:
    $sql = preg_replace('/VALUES \(\?[^\)]*\)/', 'VALUES ' . implode(',', $values), $tpl, 1) ?? $sql;
    if (! str_contains($sql, 'VALUES (')) {
        throw new RuntimeException('Khong dung duoc template SQL');
    }
    $st = $pdo->prepare($sql);
    $st->execute($bind);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $o[(int) $r['item_id']] = [
            'accepted' => in_array($r['accepted'], [true, 't', 1, '1'], true),
            'prev_clock' => $r['prev_clock'] === null ? null : (int) $r['prev_clock'],
            'prev_ns' => $r['prev_ns'] === null ? null : (int) $r['prev_ns'],
            'prev_value' => $r['prev_value'] === null ? null : (float) $r['prev_value'],
        ];
    }

    return $o;
}

// Chuan hoa template: thay doan noi chuoi PHP bang mot placeholder de preg thay duoc
$tpl = str_replace("' . implode(',', \$values) . '", '(?::bigint, ?::bigint, ?::integer, ?::double precision)', $swapSql);

$r = swap($pdo, $tpl, [[$in, 1000.0], [$out, 2000.0]], 1000, 0);
check('B1. mau dau: accepted, prev NULL',
    $r[$in]['accepted'] && $r[$in]['prev_clock'] === null
    && $r[$out]['accepted'] && $r[$out]['prev_clock'] === null);

$r = swap($pdo, $tpl, [[$in, 3000.0], [$out, 5000.0]], 1010, 0);
check('B2. mau moi hon: accepted, tra ve prev dung',
    $r[$in]['accepted'] && $r[$in]['prev_value'] === 1000.0 && $r[$in]['prev_clock'] === 1000
    && $r[$out]['prev_value'] === 2000.0,
    json_encode($r[$in]));

$r = swap($pdo, $tpl, [[$in, 99999.0]], 1005, 0);
check('B3. mau MUON (clock cu hon): accepted=false',
    $r[$in]['accepted'] === false, json_encode($r[$in]));
$stored = $pdo->query("SELECT value FROM metric_latest WHERE item_id=$in")->fetchColumn();
check('B4. trang thai KHONG bi keo lui', (float) $stored === 3000.0, "stored=$stored");

$r = swap($pdo, $tpl, [[$in, 4000.0]], 1010, 500000000);
check('B5. cung clock, ns lon hon: accepted', $r[$in]['accepted'] === true);

// ---------------------------------------------------------------------------
echo "\nC. Gap du lieu: hai poller chong nhau, do tong byte\n";

$pdo->exec('TRUNCATE metric_latest');
$pdo->exec('DELETE FROM history');
$portRate = 1.25e8;
$counter = fn (float $t) => 1e9 + $portRate * $t;

// Thu tu GHI: 0 -> 10.0 -> 6.0 (poller cham) -> 20.0
$reported = 0.0;
$rejected = 0;
foreach ([0.0, 10.0, 6.0, 20.0] as $t) {
    $sec = 1000 + (int) floor($t);
    $ns = (int) round(($t - floor($t)) * 1e9);
    $res = swap($pdo, $tpl, [[$in, $counter($t)]], $sec, $ns);
    $s = $res[$in];
    if (! $s['accepted']) { $rejected++; continue; }
    if ($s['prev_clock'] === null) { continue; }
    $interval = ($sec - $s['prev_clock']) + ($ns - $s['prev_ns']) / 1e9;
    if ($interval <= 0) { continue; }
    $delta = $counter($t) - $s['prev_value'];
    if ($delta < 0) { continue; }
    $reported += ($delta / $interval) * $interval; // rate x chu ky = byte bao cao
}
$actual = $portRate * 20.0;
printf("       that %.4g B | bao cao %.4g B (%.2fx) | tu choi %d mau muon\n",
    $actual, $reported, $reported / $actual, $rejected);
check('C1. tong byte khop chinh xac, khong gap', abs($reported - $actual) < 1e-6);
check('C2. dung 1 mau muon bi tu choi', $rejected === 1, "rejected=$rejected");

// ---------------------------------------------------------------------------
echo "\nD. Ghi lo vao history + tu tao partition\n";

$pdo->query("SELECT metric_ensure_partition('history', 1700000000, 86400)");
$rows = [];
for ($i = 0; $i < 500; $i++) {
    $rows[] = [$in, 1700000000 + $i * 10, 0, 1000.0 + $i];
}
$ph = implode(',', array_fill(0, count($rows), '(?,?,?,?)'));
$bind = array_merge(...$rows);
$st = $pdo->prepare("INSERT INTO history (item_id, clock, ns, value) VALUES $ph ON CONFLICT DO NOTHING");
$t0 = microtime(true);
$st->execute($bind);
$elapsed = microtime(true) - $t0;
printf("       ghi 500 diem trong %.1f ms (%.0f diem/giay)\n", $elapsed * 1000, 500 / $elapsed);
check('D1. 500 diem vao duoc history',
    (int) $pdo->query('SELECT count(*) FROM history')->fetchColumn() === 500);

$st->execute($bind); // gui lai y het
check('D2. gui lai lo y het -> khong them hang nao (ON CONFLICT DO NOTHING)',
    (int) $pdo->query('SELECT count(*) FROM history')->fetchColumn() === 500);

// Mau lech ra ngoai partition -> phai roi vao DEFAULT, khong lam hong ca lo
$st2 = $pdo->prepare('INSERT INTO history (item_id, clock, ns, value) VALUES (?,?,?,?),(?,?,?,?) ON CONFLICT DO NOTHING');
$ok = true;
try {
    $st2->execute([$in, 1700000000, 5, 1.0, $in, 1999999999, 0, 2.0]);
} catch (PDOException $e) {
    $ok = false;
}
check('D3. mau lech dong ho KHONG lam hong ca lo (nho DEFAULT partition)', $ok);
$def = (int) $pdo->query("SELECT count(*) FROM history_default")->fetchColumn();
check('D4. mau lech nam trong history_default', $def === 1, "default=$def");

echo "\n";
printf("%d pass, %d fail\n", $pass_n, $fail_n);
exit($fail_n === 0 ? 0 : 1);
