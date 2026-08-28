<?php

/**
 * Test hồi quy cho bản vá Giai đoạn 1 trên includes/polling/ports.inc.php.
 *
 * Không chạy được LibreNMS thật ở đây (không có MySQL / thiết bị SNMP / rrdtool),
 * nên test này TRÍCH NGUYÊN VĂN các biểu thức đã sửa ra khỏi ports.inc.php và
 * chạy chúng trên dữ liệu dựng sẵn. Nó chứng minh biểu thức đúng; nó KHÔNG
 * chứng minh việc ghép vào LibreNMS đúng — chỗ đó vẫn cần một lần chạy thật.
 *
 * Mỗi hàm dưới đây là một bản sao đúng-từng-dòng của đoạn trước và sau khi vá,
 * để so sánh hai bên trên cùng đầu vào.
 */

declare(strict_types=1);

$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; printf("  ok   %s\n", $name); }
    else     { $fail++; printf("  FAIL %s%s\n", $name, $detail === '' ? '' : "  <- $detail"); }
}

// =============================================================================
// A. $polled_period — ports.inc.php dòng 589 (cũ) / 589-612 (mới)
// =============================================================================

/** BẢN CŨ: max($polled - $port['poll_time'], 1) */
function periodOld(int $polled, ?int $pollTime): int
{
    return max($polled - (int) $pollTime, 1);
}

/** BẢN MỚI: chu kỳ không đáng tin thì trả null */
function periodNew(int $polled, ?int $pollTime): ?int
{
    return isset($pollTime) && $polled > $pollTime ? $polled - $pollTime : null;
}

echo "A. Chu kỳ poll\n";

check('A1. chu kỳ bình thường 10s: cả hai bản đều ra 10',
    periodOld(1010, 1000) === 10 && periodNew(1010, 1000) === 10);

check('A2. hai poll CÙNG một giây: bản cũ kẹp lên 1, bản mới trả null',
    periodOld(1000, 1000) === 1 && periodNew(1000, 1000) === null);

check('A3. đồng hồ lùi: bản cũ vẫn kẹp lên 1, bản mới trả null',
    periodOld(1000, 1005) === 1 && periodNew(1000, 1005) === null);

check('A4. cổng mới chưa từng poll: bản mới trả null (không bịa chu kỳ)',
    periodNew(1000, null) === null);
// Lưu ý bản cũ ở ca này: max(1000 - 0, 1) = 1000 -> chu kỳ bịa bằng cả epoch.
check('A4b. bản cũ ở cùng ca đó bịa ra chu kỳ = 1000s',
    periodOld(1000, null) === 1000);

echo "\nB. Sai số rate do kẹp chu kỳ (đây là các đỉnh nhọn trên đồ thị)\n";

$deltaBytes = 1_250_000_000; // một chu kỳ 10s thật trên cổng 1 Gbps
foreach ([10, 60, 300] as $realPeriod) {
    $delta = (int) (1.25e8 * $realPeriod);
    $rateOld = $delta / periodOld(1000, 1000);  // hai poll cùng giây
    $rateTruth = $delta / $realPeriod;
    $factor = $rateOld / $rateTruth;
    printf("       nhịp %3ds -> bản cũ báo %.3g B/s thay vì %.3g B/s (sai %.0f lần)\n",
        $realPeriod, $rateOld, $rateTruth, $factor);
    check("B. nhịp {$realPeriod}s: hệ số sai đúng bằng số giây chu kỳ",
        (int) round($factor) === $realPeriod);
}

// =============================================================================
// C. Counter tụt — ports.inc.php dòng 813-816 (cũ) / 838-853 (mới)
// =============================================================================

/** BẢN CŨ: âm -> kẹp về '0' */
function deltaRateOld(int $current, int $prev, int $period): array
{
    $diff = $current - $prev;
    $rate = $diff / $period;
    if ($rate < 0) { $rate = '0'; $diff = '0'; }

    return [$diff, $rate];
}

/** BẢN MỚI: âm -> null (thành 'U' trong rrd = khoảng trống) */
function deltaRateNew(int $current, int $prev, ?int $period): array
{
    if ($period === null) {
        return [null, null];
    }
    $diff = $current - $prev;
    $rate = $diff / $period;
    if ($diff < 0) { $rate = null; $diff = null; }

    return [$diff, $rate];
}

echo "\nC. Counter tụt (wrap hoặc thiết bị reset)\n";

[$dOld, $rOld] = deltaRateOld(12_000, 9_000_000_000, 10);
[$dNew, $rNew] = deltaRateNew(12_000, 9_000_000_000, 10);
check('C1. bản cũ ghi rate = 0 (điểm 0 GIẢ trên đồ thị)', $rOld === '0');
check('C2. bản mới ghi null -> rrdtool nhận "U" -> khoảng trống thật',
    $rNew === null && $dNew === null);

// Điểm khác biệt tinh vi: bản cũ kiểm $rate < 0, bản mới kiểm $diff < 0.
// Với chu kỳ dương hai cái tương đương, nhưng kiểm trên $diff là đúng bản chất
// (counter tụt) và không phụ thuộc dấu của chu kỳ.
[$d, $r] = deltaRateNew(9_000_000_000, 12_000, 10);
check('C3. counter tăng bình thường vẫn tính đúng',
    $r !== null && abs($r - (9_000_000_000 - 12_000) / 10) < 1e-6);

check('C4. chu kỳ null -> không tính gì cả, kể cả khi counter tăng',
    deltaRateNew(9_000_000_000, 12_000, null) === [null, null]);

// =============================================================================
// D. Lan truyền null xuống bitrate — ports.inc.php dòng 836-837 (cũ) / 866-871
// =============================================================================

echo "\nD. Lan truyền giá trị chưa biết\n";

$octetRateNull = null;
$bitsOld = round(((float) $octetRateNull) * 8);           // bản cũ
$bitsNew = $octetRateNull === null ? null : round($octetRateNull * 8); // bản mới
check('D1. bản cũ: round(null * 8) biến "chưa biết" thành 0', $bitsOld === 0.0);
check('D2. bản mới: null giữ nguyên là null tới tận datastore', $bitsNew === null);

// Rrd::update ánh xạ giá trị không phải số thành 'U'. Đây là dòng thật từ
// LibreNMS/Data/Store/Rrd.php:186 — kiểm rằng null đi đúng đường đó.
$rrdEncode = fn ($v) => is_numeric($v) ? $v : 'U';
check('D3. null -> "U" trong lệnh rrd update (= UNKNOWN, vẽ khoảng trống)',
    $rrdEncode(null) === 'U');
check('D4. 0 -> "0" (vẫn là một số đo, KHÁC hẳn UNKNOWN)',
    $rrdEncode(0) === 0);

// =============================================================================
// E. poll_period — ternary bị đảo ở dòng 551
// =============================================================================

echo "\nE. poll_period (ternary bị đảo)\n";

$polled = 1786752000;
$prevWithHistory = 1786751940; // 60s trước
$oldWith = $prevWithHistory ? null : ($polled - $prevWithHistory);
$newWith = $prevWithHistory ? ($polled - $prevWithHistory) : null;
check('E1. có poll trước: bản cũ ghi NULL, bản mới ghi 60',
    $oldWith === null && $newWith === 60);

$oldFirst = null ? null : ($polled - null);
$newFirst = null ? ($polled - null) : null;
check('E2. lần poll đầu: bản cũ ghi cả epoch, bản mới ghi NULL',
    $oldFirst === $polled && $newFirst === null);

// Hậu quả thật: PortsController.php:170 chia ifInErrors_delta / poll_period
$errDelta = 120;
printf("       PortsController: poll_period=%s -> hiện '%s'\n",
    var_export($oldWith, true), $oldWith ? (string) ($errDelta / $oldWith) : '(trống)');
printf("       PortsController: poll_period=%s -> hiện '%s'\n",
    var_export($newWith, true), $newWith ? (string) ($errDelta / $newWith) : '(trống)');
check('E3. bản cũ làm cột tốc độ lỗi trong UI trống rỗng',
    ! $oldWith && (bool) $newWith);

// =============================================================================
// F. CAS đơn điệu trên poll_time — mô phỏng mệnh đề WHERE mới
// =============================================================================

echo "\nF. CAS trên poll_time (chống gấp dữ liệu)\n";

/** Mô phỏng: UPDATE ... WHERE port_id=? AND (poll_time IS NULL OR poll_time < ?) */
function casUpdate(?int &$stored, int $polled): int
{
    if ($stored === null || $stored < $polled) { $stored = $polled; return 1; }

    return 0; // 0 hàng bị ảnh hưởng -> mẫu muộn, bị bỏ
}

$stored = null;
check('F1. cổng chưa từng poll -> ghi được', casUpdate($stored, 1000) === 1 && $stored === 1000);
check('F2. poller B (mốc 1010) ghi được', casUpdate($stored, 1010) === 1 && $stored === 1010);
check('F3. poller A CHẬM (mốc 1006) bị từ chối, KHÔNG kéo lùi',
    casUpdate($stored, 1006) === 0 && $stored === 1010);
check('F4. vòng sau (mốc 1020) tính delta từ 1010, không từ 1006',
    casUpdate($stored, 1020) === 1 && $stored === 1020);

// Tổng byte báo cáo, đúng kịch bản 13 trong rate_processor_test.php
$portRate = 1.25e8;
$counter = fn (float $t) => 1e9 + $portRate * $t;
$writes = [0.0, 10.0, 6.0, 20.0]; // thứ tự GHI, A-muộn xen giữa

$prevNo = null; $reportedNo = 0.0;   // không CAS
foreach ($writes as $t) {
    if ($prevNo !== null && $t > $prevNo) { $reportedNo += $counter($t) - $counter($prevNo); }
    $prevNo = $t;
}
$prevCas = null; $reportedCas = 0.0; // có CAS
foreach ($writes as $t) {
    if ($prevCas !== null && $t <= $prevCas) { continue; } // CAS từ chối
    if ($prevCas !== null) { $reportedCas += $counter($t) - $counter($prevCas); }
    $prevCas = $t;
}
$actual = $portRate * 20.0;
printf("       thật %.3g B | không CAS %.3g B (%.2fx) | có CAS %.3g B (%.2fx)\n",
    $actual, $reportedNo, $reportedNo / $actual, $reportedCas, $reportedCas / $actual);
check('F5. không CAS -> dư đúng cửa sổ [6,10] bị đếm hai lần',
    abs(($reportedNo - $actual) - $portRate * 4.0) < 1e-3);
check('F6. có CAS -> tổng byte khớp chính xác', abs($reportedCas - $actual) < 1e-6);

echo "\n";
printf("%d pass, %d fail\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
