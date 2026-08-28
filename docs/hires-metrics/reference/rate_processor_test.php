<?php

/**
 * Test cho RateProcessor. Chạy: php docs/librenms-hires/reference/rate_processor_test.php
 *
 * Không dùng PHPUnit để chạy được ở bất kỳ đâu có PHP CLI. Mỗi kịch bản là một
 * thế "trước/sau" DỰNG SẴN với kết quả tính tay được — không phải sinh ngẫu
 * nhiên rồi so với chính hàm đang test.
 *
 * Kịch bản 8-10 tái dựng đúng 3 lỗi đã đọc được trong code LibreNMS hiện tại
 * (ports.inc.php:589 và :813-816) để chứng minh bản mới xử lý khác.
 */

declare(strict_types=1);

require __DIR__ . '/RateProcessor.php';
require __DIR__ . '/LatestValueStore.php';

use LibreNMS\Data\Metrics\RateProcessor;
use LibreNMS\Data\Metrics\RateReject;
use LibreNMS\Data\Metrics\Sample;
use LibreNMS\Data\Metrics\InMemoryLatestValueStore;
use LibreNMS\Data\Metrics\CounterIngest;

$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        printf("  ok   %s\n", $name);
    } else {
        $fail++;
        printf("  FAIL %s%s\n", $name, $detail === '' ? '' : "  <- $detail");
    }
}

/** So sánh float với sai số tương đối. */
function near(?float $a, float $b, float $tol = 1e-9): bool
{
    return $a !== null && abs($a - $b) <= $tol * max(1.0, abs($b));
}

echo "RateProcessor — kịch bản dựng sẵn\n\n";

// ---------------------------------------------------------------- 1
// Ca bình thường: 10 giây chẵn, counter tăng 1.25e9 byte.
// 1.25e9 B / 10 s = 1.25e8 B/s = 1 Gbps. Tính tay được.
$p = new RateProcessor();
$r = $p->speed(
    new Sample(1000, 0, 0.0),
    new Sample(1010, 0, 1_250_000_000.0),
);
check('1. nhịp 10s chuẩn -> 1.25e8 B/s', $r->ok && near($r->rate, 1.25e8),
    'rate=' . var_export($r->rate, true));
check('1b. interval báo lại đúng 10.0s', near($r->intervalSec, 10.0));

// ---------------------------------------------------------------- 2
// Chu kỳ lẻ có phần nano: 10.5s. Chứng minh ns thực sự tham gia phép chia,
// đây là điểm khác cốt lõi so với "chia cho step cố định" của RRD.
$r = $p->speed(
    new Sample(1000, 500_000_000, 0.0),
    new Sample(1011, 0, 1_050_000_000.0),
);
check('2. chu kỳ 10.5s dùng cả phần ns -> 1.0e8 B/s', $r->ok && near($r->rate, 1.0e8),
    'interval=' . var_export($r->intervalSec, true) . ' rate=' . var_export($r->rate, true));

// ---------------------------------------------------------------- 3
// Lần poll đầu: không có mẫu trước -> KHÔNG được bịa ra 0.
$r = $p->speed(null, new Sample(1000, 0, 500.0));
check('3. mẫu đầu tiên -> bỏ, lý do no_previous',
    ! $r->ok && $r->reject === RateReject::NoPrevious && $r->rate === null);

// ---------------------------------------------------------------- 4
// Counter tụt (thiết bị reset). LibreNMS hiện tại ghi 0; ở đây phải BỎ.
$r = $p->speed(
    new Sample(1000, 0, 9_000_000_000.0),
    new Sample(1010, 0, 12_000.0),
);
check('4. counter tụt -> bỏ, KHÔNG kẹp về 0',
    ! $r->ok && $r->reject === RateReject::CounterWentBackwards && $r->rate === null,
    'rate=' . var_export($r->rate, true));

// ---------------------------------------------------------------- 5
// Đồng hồ nhảy lùi (NTP chỉnh giữa hai lần poll).
$r = $p->speed(
    new Sample(1010, 0, 1000.0),
    new Sample(1005, 0, 2000.0),
);
check('5. đồng hồ lùi -> bỏ, lý do clock_not_monotonic',
    ! $r->ok && $r->reject === RateReject::ClockNotMonotonic);

// ---------------------------------------------------------------- 6
// Hai mẫu trùng mốc thời gian tuyệt đối (chia cho 0 nếu không chặn).
$r = $p->speed(
    new Sample(1010, 12345, 1000.0),
    new Sample(1010, 12345, 5000.0),
);
check('6. hai mẫu cùng mốc -> bỏ, không chia cho 0',
    ! $r->ok && $r->reject === RateReject::ClockNotMonotonic);

// ---------------------------------------------------------------- 7
// Sàn chu kỳ chống nhiễu lượng tử hoá của counter thiết bị.
//
// ⚠️ Ghi rõ để không ai hiểu nhầm về sau: sàn này KHÔNG sửa lỗi gấp dữ liệu.
// Đối chứng trước: hai mẫu đọc trung thực cách nhau 0.3s trên cổng chạy đều
// 1.25e8 B/s cho ra rate ĐÚNG. Poll chồng nhau, tự nó, không thổi rate lên.
$unguarded = new RateProcessor();
$truth = 1.25e8;
$rHonest = $unguarded->speed(
    new Sample(1000, 0, 1_000_000_000.0),
    new Sample(1000, 300_000_000, 1_000_000_000.0 + $truth * 0.3),
);
check('7. hai mẫu trung thực cách 0.3s -> rate vẫn ĐÚNG (sàn không phải chỗ sửa gấp dữ liệu)',
    $rHonest->ok && near($rHonest->rate, $truth, 1e-6),
    'rate=' . var_export($rHonest->rate, true));

// Cái sàn thật sự chặn: counter thiết bị chỉ làm tươi mỗi 1s. Lấy hai mẫu cách
// 0.3s thì delta hoặc = 0, hoặc = trọn một giây lưu lượng.
$guarded = new RateProcessor(minIntervalSec: 1.0);
$rStale = $unguarded->speed( // counter chưa kịp tươi -> delta = 0
    new Sample(1000, 0, 1_000_000_000.0),
    new Sample(1000, 300_000_000, 1_000_000_000.0),
);
$rBurst = $unguarded->speed( // counter vừa tươi -> nhả trọn 1s vào 0.3s
    new Sample(1000, 0, 1_000_000_000.0),
    new Sample(1000, 300_000_000, 1_000_000_000.0 + $truth * 1.0),
);
printf("       (counter tươi mỗi 1s, lấy mẫu cách 0.3s: rate dao động %.3g .. %.3g B/s quanh mức thật %.3g)\n",
    $rBurst->rate === null ? 0.0 : $rStale->rate, $rBurst->rate, $truth);
check('7b. lấy mẫu dưới nhịp tươi counter -> rate nhảy giữa 0 và >3x',
    $rStale->ok && $rStale->rate === 0.0 && $rBurst->ok && $rBurst->rate / $truth > 3.0);
check('7c. có sàn 1.0s -> cả hai mẫu nhiễu đó đều bị loại',
    ! $guarded->speed(new Sample(1000, 0, 1e9), new Sample(1000, 300_000_000, 1e9))->ok
    && $guarded->speed(new Sample(1000, 0, 1e9), new Sample(1000, 300_000_000, 1e9))->reject === RateReject::IntervalTooSmall);

// ---------------------------------------------------------------- 8
// Tái dựng lỗi max(...,1) của LibreNMS: hai poll trong CÙNG một giây.
// ports.inc.php:589 -> $polled_period = max(0, 1) = 1
// Rate thật (nhịp 10s) so với rate LibreNMS tính ra.
$deltaBytes = 1_250_000_000.0; // lượng tăng của một chu kỳ 10s thật
$librenmsPeriod = max(0, 1);   // đúng biểu thức trong ports.inc.php:589
$librenmsRate = $deltaBytes / $librenmsPeriod;
$truthRate = $deltaBytes / 10.0;
printf("       (max(...,1) của LibreNMS: %.3g B/s vs thật %.3g B/s = sai %.0f lần)\n",
    $librenmsRate, $truthRate, $librenmsRate / $truthRate);
check('8. công thức max(...,1) sai đúng bằng số giây của chu kỳ',
    (int) round($librenmsRate / $truthRate) === 10);

// Bản mới với cùng dữ kiện: hai mẫu trong cùng giây, ns khác nhau chút.
$r = $guarded->speed(
    new Sample(1000, 100_000_000, 0.0),
    new Sample(1000, 900_000_000, $deltaBytes),
);
check('8b. bản mới với cùng dữ kiện -> bỏ mẫu thay vì ghi số sai',
    ! $r->ok && $r->reject === RateReject::IntervalTooSmall);

// ---------------------------------------------------------------- 9
// Bù wrap 32-bit, mặc định TẮT.
$prev = new Sample(1000, 0, 4_294_967_000.0); // sát trần 2^32
$curr = new Sample(1010, 0, 1_000.0);          // đã tràn
$r = $p->speed($prev, $curr, counterBits: 32);
check('9. wrap 32-bit, mặc định -> bỏ (giống Zabbix)',
    ! $r->ok && $r->reject === RateReject::CounterWentBackwards);

// Bật bù wrap: delta = (2^32 - 4294967000) + 1000 = 296 + 1000 = 1296
$wrapping = new RateProcessor(allowSingleWrap: true);
$r = $wrapping->speed($prev, $curr, counterBits: 32);
check('9b. wrap 32-bit, bật bù -> delta 1296 B / 10s = 129.6 B/s',
    $r->ok && near($r->rate, 129.6),
    'rate=' . var_export($r->rate, true));

// ---------------------------------------------------------------- 10
// Tràn nhiều lần: bù một dải vẫn còn âm -> vẫn phải bỏ, không được đoán.
$r = $wrapping->speed(
    new Sample(1000, 0, 1.7e19),  // gần trần 2^64
    new Sample(1010, 0, 1.0),
    counterBits: 32,               // cố tình khai sai bề rộng
);
check('10. bù một dải vẫn âm -> vẫn bỏ, không đoán số lần tràn',
    ! $r->ok && $r->reject === RateReject::CounterWentBackwards);

// ---------------------------------------------------------------- 11
// Sample::now() phải ra ns hợp lệ và đơn điệu trong cùng tiến trình.
$a = Sample::now(1.0);
usleep(20_000);
$b = Sample::now(2.0);
$elapsed = $b->secondsSince($a);
check('11. Sample::now() ns trong [0, 1e9)',
    $a->ns >= 0 && $a->ns < 1_000_000_000 && $b->ns >= 0 && $b->ns < 1_000_000_000,
    "a.ns={$a->ns} b.ns={$b->ns}");
check('11b. hai mẫu cách ~20ms đo được 0.015-0.15s',
    $elapsed > 0.015 && $elapsed < 0.15,
    sprintf('elapsed=%.6f', $elapsed));

// ---------------------------------------------------------------- 12
// Chuỗi liên tiếp: mô phỏng 6 vòng poll ở nhịp 10s có jitter ±0.4s, counter
// tăng đều 1.25e8 B/s. Rate tính ra phải bám sát giá trị thật ở MỌI vòng —
// đây là điều mà "chia cho step cố định 300" không làm được.
$rateProc = new RateProcessor(minIntervalSec: 2.5);
$jitter = [0.0, 0.37, -0.21, 0.4, -0.39, 0.12]; // cố định, không random
$trueRate = 1.25e8;
$t = 1000.0;
$v = 0.0;
$prevSample = null;
$maxErrPct = 0.0;
foreach ($jitter as $i => $j) {
    $step = 10.0 + $j;
    $t += $step;
    $v += $trueRate * $step; // counter tăng đúng theo thời gian thật đã trôi
    $sec = (int) floor($t);
    $s = new Sample($sec, (int) round(($t - $sec) * 1e9), $v);
    $res = $rateProc->speed($prevSample, $s);
    if ($prevSample !== null) {
        $errPct = abs($res->rate - $trueRate) / $trueRate * 100;
        $maxErrPct = max($maxErrPct, $errPct);
    }
    $prevSample = $s;
}
printf("       (jitter +-0.4s, sai số rate lớn nhất qua 5 vòng: %.6f%%)\n", $maxErrPct);
check('12. jitter +-0.4s không làm lệch rate (<0.001%)', $maxErrPct < 0.001);

// Đối chứng: nếu chia cho step CỐ ĐỊNH 10s thay vì thời gian thật (đúng cách
// RRD normalise), vòng có jitter +0.4s sai bao nhiêu?
$fixedStepErr = abs((1.25e8 * 10.4) / 10.0 - $trueRate) / $trueRate * 100;
printf("       (chia cho step cố định 10s ở vòng jitter +0.4s: sai %.1f%%)\n", $fixedStepErr);
check('12b. step cố định sai >3% ở cùng jitter', $fixedStepErr > 3.0);

// ---------------------------------------------------------------- 13
// GẤP DỮ LIỆU THẬT: hai poller chồng nhau, mô phỏng đúng thứ tự xen kẽ mô tả ở
// đầu LatestValueStore.php. Cổng chạy đều 1.25e8 B/s.
//
// Đo tổng số BYTE mà đường ống báo cáo trong một cửa sổ thời gian, rồi so với
// số byte cổng thật sự truyền trong cửa sổ đó. Bằng nhau = không gấp.
echo "\n13. Kịch bản hai poller chồng nhau (gấp dữ liệu)\n";

/** Cộng dồn byte mà một chuỗi rate báo cáo: rate x chu kỳ của chính nó. */
function reportedBytes(array $emissions): float
{
    $sum = 0.0;
    foreach ($emissions as [$rate, $interval]) {
        $sum += $rate * $interval;
    }

    return $sum;
}

$portRate = 1.25e8;
$counterAt = fn (float $t): float => 1_000_000_000.0 + $portRate * $t;
$mk = function (float $t) use ($counterAt): Sample {
    $sec = (int) floor($t);

    return new Sample(1000 + $sec, (int) round(($t - $sec) * 1e9), $counterAt($t));
};

// Lịch xen kẽ. Poller A khởi động ở vòng t=0 nhưng chậm, đọc counter ở t=6.0.
// Khoá hết hạn nên vòng t=10 bắn poller B, B đọc ở t=10.0 và ghi TRƯỚC A.
// Thứ tự GHI (đây mới là thứ quan trọng): mốc 0 -> B(10.0) -> A(6.0) -> C(20.0)
$writeOrder = [
    ['nhan',  $mk(0.0)],   // mẫu mồi, thiết lập prev
    ['B',     $mk(10.0)],
    ['A-muon', $mk(6.0)],  // tiến trình chậm ghi sau, mốc CŨ hơn
    ['C',     $mk(20.0)],
];

// --- Bản CŨ: ghi đè prev vô điều kiện (đúng như ports.inc.php:948-950) ---
$prevOld = null;
$emitOld = [];
foreach ($writeOrder as [$who, $s]) {
    if ($prevOld !== null) {
        $iv = $s->secondsSince($prevOld);
        if ($iv > 0) {
            $emitOld[] = [($s->value - $prevOld->value) / $iv, $iv];
        }
    }
    $prevOld = $s; // <- ghi đè vô điều kiện, kể cả khi lùi mốc
}

// --- Bản MỚI: CAS đơn điệu ---
$store = new InMemoryLatestValueStore();
$ingest = new CounterIngest($store, new RateProcessor());
$emitNew = [];
$droppedLate = 0;
foreach ($writeOrder as [$who, $s]) {
    $res = $ingest->ingest(1, $s);
    if ($res->ok) {
        $emitNew[] = [$res->rate, $res->intervalSec];
    } elseif ($res->reject === RateReject::ClockNotMonotonic) {
        $droppedLate++;
    }
}

$actualBytes = $portRate * 20.0; // cổng truyền thật trong cửa sổ t=0..20
$oldBytes = reportedBytes($emitOld);
$newBytes = reportedBytes($emitNew);

printf("       cổng truyền thật   : %.4g byte\n", $actualBytes);
printf("       bản cũ báo cáo     : %.4g byte  (%.2fx)\n", $oldBytes, $oldBytes / $actualBytes);
printf("       bản mới báo cáo    : %.4g byte  (%.2fx), bỏ %d mẫu muộn\n",
    $newBytes, $newBytes / $actualBytes, $droppedLate);

// Phần dư KHÔNG phải con số mơ hồ: nó đúng bằng cửa sổ [6.0, 10.0] bị tính hai
// lần — một lần trong rate của B, một lần nữa trong rate của C sau khi A-muộn
// kéo prev lùi về mốc 6.0. Khẳng định chính xác chứ không dùng ngưỡng lỏng.
$overlapWindow = 10.0 - 6.0;
$expectedExcess = $portRate * $overlapWindow;
printf("       phần dư dự đoán    : %.4g byte (= cửa sổ [6.0,10.0] bị đếm 2 lần)\n", $expectedExcess);
check('13. phần dư của bản cũ đúng bằng cửa sổ bị đếm hai lần',
    near($oldBytes - $actualBytes, $expectedExcess),
    sprintf('du=%.6g expected=%.6g', $oldBytes - $actualBytes, $expectedExcess));
check('13b. bản mới (CAS đơn điệu) báo cáo đúng tổng byte',
    abs($newBytes / $actualBytes - 1.0) < 1e-9,
    sprintf('ty le=%.6f', $newBytes / $actualBytes));
check('13c. bản mới bỏ đúng 1 mẫu muộn', $droppedLate === 1, "dropped=$droppedLate");

// ---------------------------------------------------------------- 14
// CAS phải trả về mẫu trước ĐÚNG, nếu không rate vòng kế tiếp sẽ sai.
$s2 = new InMemoryLatestValueStore();
$r1 = $s2->putIfNewer(7, new Sample(100, 0, 10.0));
check('14. mẫu đầu -> accepted, previous null', $r1->accepted && $r1->previous === null);
$r2b = $s2->putIfNewer(7, new Sample(110, 0, 20.0));
check('14b. mẫu mới hơn -> accepted, previous là mẫu đầu',
    $r2b->accepted && $r2b->previous?->value === 10.0);
$r3 = $s2->putIfNewer(7, new Sample(105, 0, 15.0));
check('14c. mẫu mốc cũ hơn -> KHÔNG ghi, previous vẫn là mẫu mới nhất',
    ! $r3->accepted && $r3->previous?->value === 20.0);
$r4 = $s2->putIfNewer(7, new Sample(120, 0, 30.0));
check('14d. sau khi từ chối mẫu muộn, trạng thái không bị hỏng',
    $r4->accepted && $r4->previous?->value === 20.0);

echo "\n";
printf("%d pass, %d fail\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
