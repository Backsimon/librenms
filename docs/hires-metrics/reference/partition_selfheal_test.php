<?php

/**
 * Kiểm chứng metric_ensure_partition() tự phục hồi khỏi trạng thái kẹt thật.
 *
 * Kịch bản này KHÔNG phải dựng sẵn trên giấy — nó tái tạo chính xác sự cố gặp
 * phải khi chạy `device:poll` thật lần đầu trong phiên làm việc: một script
 * ghi thẳng vào bảng `history` cho một cửa sổ thời gian CHƯA có partition,
 * quên gọi metric_ensure_partition() trước. Lưới an toàn (DEFAULT partition)
 * bắt đúng những hàng đó — nhưng sau đó, khi mã sản xuất (Tsdb::flush()) gọi
 * metric_ensure_partition() cho đúng cửa sổ đó, PostgreSQL từ chối tạo/gắn
 * partition vì DEFAULT đang giữ hàng thuộc về khoảng đó:
 *
 *   ERROR: updated partition constraint for default partition "history_default"
 *          would be violated by some row
 *
 * và sẽ từ chối MÃI MÃI — không tự phục hồi — cho tới khi có người dọn tay.
 * Đây là lần đầu bug này lộ ra, trong lúc chạy `device:poll` thật với dữ liệu
 * SNMP thật; không kịch bản dựng sẵn nào trước đó bắt được vì tất cả đều gọi
 * đúng thứ tự (ensure trước, ghi sau).
 *
 * Chạy: php partition_selfheal_test.php "pgsql:host=127.0.0.1;dbname=DBNAME" USER PASS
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

$item = (int) $pdo->query('SELECT item_id FROM metric_item LIMIT 1')->fetchColumn();
if ($item === 0) {
    $pdo->exec("INSERT INTO metric_item (device_id, measurement, instance, dataset, value_type, kind)
        VALUES (1, 'ports', 'p1', 'INOCTETS', 1, 1)");
    $item = (int) $pdo->lastInsertId('metric_item_item_id_seq') ?: (int) $pdo->query('SELECT item_id FROM metric_item LIMIT 1')->fetchColumn();
}

// Doc lap voi moi lan chay: neu partition cua lan chay TRUOC con ton tai,
// hang moi se roi dung vao no thay vi vao DEFAULT, va kich ban khong con
// tai tao duoc su co. Phai DROP no truoc (neu co) o dau moi lan chay.
$WIN_START = intdiv(1_800_000_000, 86400) * 86400; // moc gia lap, khong dung ngay hom nay de khong dung do voi du lieu that khac
$WIN_END = $WIN_START + 86400;
$pdo->exec("DROP TABLE IF EXISTS history_p{$WIN_START}");
$pdo->exec("DELETE FROM history_default WHERE clock >= $WIN_START AND clock < $WIN_END");
$pdo->exec("DELETE FROM history WHERE clock >= $WIN_START AND clock < $WIN_END");

echo "1. Tai tao dung su co: ghi THANG vao history cho cua so CHUA co partition\n";

// Giong het loi that: khong goi metric_ensure_partition() truoc. Voi schema da
// co DEFAULT partition, cac hang nay PHAI roi vao do (luoi an toan hoat dong).
$strayClocks = [$WIN_START + 10, $WIN_START + 20, $WIN_START + 30];
foreach ($strayClocks as $i => $c) {
    $pdo->prepare('INSERT INTO history (item_id, clock, ns, value) VALUES (?,?,?,?) ON CONFLICT DO NOTHING')
        ->execute([$item, $c, 0, 100.0 + $i]);
}

$strayCount = (int) $pdo->query("SELECT count(*) FROM history_default WHERE clock >= $WIN_START AND clock < $WIN_END")->fetchColumn();
ck('1a. ca 3 hang roi vao DEFAULT (luoi an toan bat dung)', $strayCount === 3, "count=$strayCount");

echo "\n2. Ham san xuat co tu phuc hoi duoc khong (KHONG xoa du lieu truoc)?\n";

$partName = $pdo->query("SELECT metric_ensure_partition('history', $WIN_START, 86400)")->fetchColumn();
ck('2a. ham chay khong loi, tra ve ten partition dung', $partName === "history_p$WIN_START", "got=$partName");

$stillInDefault = (int) $pdo->query("SELECT count(*) FROM history_default WHERE clock >= $WIN_START AND clock < $WIN_END")->fetchColumn();
ck('2b. DEFAULT sach hoan toan sau khi doi', $stillInDefault === 0, "con lai=$stillInDefault");

$inNewPartition = (int) $pdo->query("SELECT count(*) FROM {$partName} WHERE item_id = $item")->fetchColumn();
ck('2c. ca 3 hang chuyen dung sang partition moi', $inNewPartition === 3, "count=$inNewPartition");

// Kiem tra khong mat / khong sai gia tri qua qua trinh doi.
$values = $pdo->query("SELECT value FROM {$partName} WHERE item_id = $item ORDER BY clock")->fetchAll(PDO::FETCH_COLUMN);
ck('2d. gia tri KHONG bi sai lech qua qua trinh doi', $values === ['100', '101', '102'] || array_map('floatval', $values) === [100.0, 101.0, 102.0]);

echo "\n3. Idempotent: goi lai lan hai co an toan khong?\n";

$partName2 = $pdo->query("SELECT metric_ensure_partition('history', $WIN_START, 86400)")->fetchColumn();
ck('3a. goi lai tra ve cung ten, khong loi', $partName2 === $partName);
$after = (int) $pdo->query("SELECT count(*) FROM {$partName} WHERE item_id = $item")->fetchColumn();
ck('3b. so hang khong doi sau lan goi thu hai', $after === 3, "count=$after");

echo "\n4. Truong hop KHONG co gi kẹt (duong di binh thuong 99% thoi gian)\n";

$normalStart = $WIN_START + 86400 * 5;
$pdo->exec('DROP TABLE IF EXISTS history_p' . $normalStart);
$normalPart = $pdo->query("SELECT metric_ensure_partition('history', $normalStart, 86400)")->fetchColumn();
ck('4a. khong co DEFAULT lien quan -> tao thang, khong qua nhanh doi', $normalPart === "history_p$normalStart");
$pdo->prepare('INSERT INTO history (item_id, clock, ns, value) VALUES (?,?,?,?) ON CONFLICT DO NOTHING')
    ->execute([$item, $normalStart + 5, 0, 999.0]);
$landedRight = (int) $pdo->query("SELECT count(*) FROM {$normalPart} WHERE item_id=$item")->fetchColumn();
ck('4b. mau moi vao dung partition, khong cham DEFAULT', $landedRight === 1);

echo "\n";
printf("%d pass, %d fail\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
