<?php

/**
 * Kiểm chứng SQL roll-up của app/Console/Commands/TsdbMaintain.php trên
 * PostgreSQL thật.
 *
 * Chạy: php tsdb_rollup_test.php "pgsql:host=127.0.0.1;dbname=tsdbtest" lnms lnms
 *
 * ⚠️ Mốc thời gian phải CHIA HẾT cho độ rộng khung. 1700000000 % 300 = 200, nên
 * dùng nó làm mốc đầu sẽ cắt đôi khung ở hai đầu và cho ra 13 khung không đều
 * thay vì 12 — bản test đầu của tôi dính đúng lỗi này và tưởng SQL sai. Trong
 * TsdbMaintain thì $cutoff = intdiv(time(), $bucket) * $bucket và $start được
 * suy ra từ một mốc khung đã có, nên luôn căn chỉnh; ở đây phải căn tay.
 */

declare(strict_types=1);

$pdo = new PDO(
    $argv[1] ?? 'pgsql:host=127.0.0.1;dbname=tsdbtest',
    $argv[2] ?? 'lnms',
    $argv[3] ?? 'lnms',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pass = 0;
$fail = 0;
function ck(string $n, bool $ok, string $d = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; printf("  ok   %s\n", $n); }
    else     { $fail++; printf("  FAIL %s%s\n", $n, $d === '' ? '' : "  <- $d"); }
}

$SQL_5M = 'INSERT INTO trend_5m (item_id, clock, num, value_min, value_avg, value_max)
     SELECT item_id, (clock / ?) * ?, count(*), min(value), avg(value), max(value)
     FROM history WHERE clock >= ? AND clock < ?
     GROUP BY 1, 2 ON CONFLICT (item_id, clock) DO NOTHING';

$SQL_1H = 'INSERT INTO trend_1h (item_id, clock, num, value_min, value_avg, value_max)
     SELECT item_id, (clock / ?) * ?, sum(num), min(value_min),
            sum(value_avg * num) / nullif(sum(num), 0), max(value_max)
     FROM trend_5m WHERE clock >= ? AND clock < ?
     GROUP BY 1, 2 ON CONFLICT (item_id, clock) DO NOTHING';

$pdo->exec('DELETE FROM history; DELETE FROM trend_5m; DELETE FROM trend_1h;');
$item = (int) $pdo->query('SELECT item_id FROM metric_item LIMIT 1')->fetchColumn();

// Mốc căn chỉnh với cả 300 lẫn 3600.
$T0 = intdiv(1700000000, 3600) * 3600;
$T1 = $T0 + 3600;
printf("moc bat dau %d (chia het cho 3600: %s)\n\n", $T0, $T0 % 3600 === 0 ? 'co' : 'KHONG');

foreach (['history' => 86400, 'trend_5m' => 2592000, 'trend_1h' => 31536000] as $t => $w) {
    $pdo->prepare('SELECT metric_ensure_partition(?, ?, ?)')->execute([$t, $T0, $w]);
}

function insertHistory(PDO $pdo, array $rows): void
{
    $ph = implode(',', array_fill(0, count($rows), '(?,?,?,?)'));
    $pdo->prepare("INSERT INTO history (item_id,clock,ns,value) VALUES $ph ON CONFLICT DO NOTHING")
        ->execute(array_merge(...$rows));
}

echo "A. Roll-up 5 phut tu mau tho\n";

// Đúng 1 giờ nhịp 10s = 360 mẫu, giá trị biến thiên để min/avg/max khác nhau.
$rows = [];
for ($i = 0; $i < 360; $i++) {
    $rows[] = [$item, $T0 + $i * 10, 0, 100.0 + ($i % 60)];
}
insertHistory($pdo, $rows);

$pdo->prepare($SQL_5M)->execute([300, 300, $T0, $T1]);

$n = (int) $pdo->query('SELECT count(*) FROM trend_5m')->fetchColumn();
ck('A1. 1 gio nhip 10s -> dung 12 khung 5 phut', $n === 12, "n=$n");

$nums = $pdo->query('SELECT DISTINCT num FROM trend_5m')->fetchAll(PDO::FETCH_COLUMN);
ck('A2. moi khung dung 30 mau (300s / 10s)', array_map('intval', $nums) === [30], json_encode($nums));

echo "\nB. Roll-up 1 gio TU tang 5 phut (trung binh co trong so)\n";

$pdo->prepare($SQL_1H)->execute([3600, 3600, $T0, $T1]);
$r = $pdo->query('SELECT num, value_min, value_avg, value_max FROM trend_1h')->fetch(PDO::FETCH_ASSOC);
$truth = $pdo->query("SELECT count(*) n, min(value) mn, avg(value) av, max(value) mx
                      FROM history WHERE clock >= $T0 AND clock < $T1")->fetch(PDO::FETCH_ASSOC);

printf("       trend_1h    : num=%s min=%s avg=%.9f max=%s\n", $r['num'], $r['value_min'], $r['value_avg'], $r['value_max']);
printf("       tu mau tho  : num=%s min=%s avg=%.9f max=%s\n", $truth['n'], $truth['mn'], $truth['av'], $truth['mx']);

ck('B1. num cong don khop so mau tho', (int) $r['num'] === (int) $truth['n'], "{$r['num']} vs {$truth['n']}");
ck('B2. min/max giu nguyen qua hai tang',
    (float) $r['value_min'] === (float) $truth['mn'] && (float) $r['value_max'] === (float) $truth['mx']);
ck('B3. avg hai tang KHOP avg tinh thang tu mau tho',
    abs((float) $r['value_avg'] - (float) $truth['av']) < 1e-9,
    sprintf('%.12f vs %.12f', $r['value_avg'], $truth['av']));

echo "\nC. Vi sao cot `num` la bat buoc\n";

// Hai khung KHÔNG đều nhau: 30 mẫu giá trị 10, rồi 3 mẫu giá trị 100.
$pdo->exec('DELETE FROM history; DELETE FROM trend_5m; DELETE FROM trend_1h;');
$rows = [];
for ($i = 0; $i < 30; $i++) { $rows[] = [$item, $T0 + $i * 10, 0, 10.0]; }
for ($i = 0; $i < 3; $i++)  { $rows[] = [$item, $T0 + 300 + $i * 10, 0, 100.0]; }
insertHistory($pdo, $rows);
$pdo->prepare($SQL_5M)->execute([300, 300, $T0, $T0 + 600]);

$weighted = (float) $pdo->query('SELECT sum(value_avg * num) / sum(num) FROM trend_5m')->fetchColumn();
$naive = (float) $pdo->query('SELECT avg(value_avg) FROM trend_5m')->fetchColumn();
$truth = (float) $pdo->query('SELECT avg(value) FROM history')->fetchColumn();

printf("       khung 1: 30 mau x 10 | khung 2: 3 mau x 100\n");
printf("       co trong so    = %.6f\n", $weighted);
printf("       KHONG trong so = %.6f\n", $naive);
printf("       su that        = %.6f\n", $truth);

ck('C1. avg co trong so dung tuyet doi', abs($weighted - $truth) < 1e-9);
ck('C2. bo `num` di thi sai lech thay ro', abs($naive - $truth) > 1.0,
    sprintf('lech %.4f', abs($naive - $truth)));

echo "\nD. Roll-up chay lai khong nhan doi\n";

$before = (int) $pdo->query('SELECT count(*) FROM trend_5m')->fetchColumn();
$pdo->prepare($SQL_5M)->execute([300, 300, $T0, $T0 + 600]);
$after = (int) $pdo->query('SELECT count(*) FROM trend_5m')->fetchColumn();
ck('D1. chay lai cung khoang -> so khung khong doi', $before === $after, "$before -> $after");

echo "\nE. Housekeeper\n";

$pdo->prepare('SELECT metric_ensure_partition(?, ?, ?)')->execute(['history', $T0 - 86400 * 3, 86400]);
$parts = fn () => (int) $pdo->query("SELECT count(*) FROM pg_class c
    JOIN pg_inherits i ON i.inhrelid=c.oid JOIN pg_class p ON p.oid=i.inhparent
    WHERE p.relname='history'")->fetchColumn();
$b = $parts();
$dropped = $pdo->prepare('SELECT * FROM metric_drop_partitions_before(?, ?)');
$dropped->execute(['history', $T0 - 86400]);
$list = $dropped->fetchAll(PDO::FETCH_COLUMN);
$a = $parts();
printf("       partition truoc=%d sau=%d, da bo: %s\n", $b, $a, $list ? implode(', ', $list) : '(khong co)');
ck('E1. housekeeper bo dung partition qua han', count($list) >= 1 && $a === $b - count($list));
ck('E2. housekeeper tra ve TEN partition da bo, khong phai bao "da don dep"',
    $list !== [] && is_string($list[0]) && str_starts_with($list[0], 'history_p'));

echo "\n";
printf("%d pass, %d fail\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
