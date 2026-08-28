<?php

/**
 * RateProcessor.php
 *
 * Tính rate (change-per-second) cho counter, theo đúng ngữ nghĩa Zabbix
 * ZBX_PREPROC_DELTA_SPEED, thay cho cách LibreNMS đang làm.
 *
 * Đối chiếu nguồn thật:
 *   - Zabbix  src/libs/zbxpreproc/item_preproc.c :182-240 (item_preproc_delta_float
 *             / item_preproc_delta_uint64) — commit 30d91f5.
 *   - LibreNMS includes/polling/ports.inc.php :589, :813-816 — commit bb01e35.
 *
 * Ba khác biệt có chủ đích so với LibreNMS hiện tại:
 *
 *  1. KHÔNG kẹp chu kỳ về tối thiểu 1 giây.
 *     LibreNMS: `$polled_period = max($polled - $port['poll_time'], 1)`.
 *     Khi hai tiến trình poll cùng thiết bị (lock Redis hết hạn, xem README),
 *     hiệu thời gian có thể là 0 hoặc âm; `max(...,1)` biến nó thành 1 giây và
 *     rate bị nhân lên đúng bằng số giây của chu kỳ thật. Đây chính là "gấp dữ
 *     liệu". Ở đây: chu kỳ không hợp lệ ⇒ BỎ mẫu, không đoán.
 *
 *  2. Counter tụt (wrap / thiết bị reset) ⇒ BỎ mẫu, không kẹp về 0.
 *     LibreNMS đặt `$oid_rate = '0'`, tạo ra một điểm 0 GIẢ trên đồ thị. Zabbix
 *     trả FAIL và không lưu gì — đồ thị có khoảng trống, đúng với sự thật là
 *     "không tính được", chứ không phải "lưu lượng bằng 0".
 *
 *  3. Có sàn chu kỳ tối thiểu (`minIntervalSec`) — phần THÊM so với Zabbix,
 *     chống NHIỄU LƯỢNG TỬ HOÁ, không phải chống poll chồng.
 *     Thiết bị mạng cập nhật counter nội bộ theo nhịp riêng (thường 1-5s), độc
 *     lập với nhịp ta hỏi. Lấy hai mẫu cách nhau 0.3s trên một counter chỉ làm
 *     tươi mỗi 1s thì delta là 0 hoặc bằng trọn một giây lưu lượng — rate nhảy
 *     giữa 0 và ~3x tuỳ mẫu rơi vào đâu. Sàn này loại các cặp mẫu quá gần để
 *     phép chia còn có nghĩa.
 *
 * ⚠️ Sàn ở trên KHÔNG phải là chỗ sửa lỗi "gấp dữ liệu" khi hai poller cùng
 *    chạy trên một thiết bị. Đã kiểm bằng số: hai mẫu đọc trung thực tại
 *    t=1000.0 và t=1000.3 trên một cổng chạy 1.25e8 B/s cho ra đúng 1.25e8 B/s
 *    — phép chia hoàn toàn đúng. Lỗi gấp đôi nằm ở THỨ TỰ GHI trạng thái
 *    "mẫu trước", và chỗ sửa là LatestValueStore::putIfNewer() (xem file
 *    LatestValueStore.php) chứ không phải ở đây.
 *
 * Không có nhánh nào trả về một con số khi chưa tính được: hoặc `ok = true` kèm
 * rate thật, hoặc `ok = false` kèm lý do máy đọc được.
 */

declare(strict_types=1);

namespace LibreNMS\Data\Metrics;

/**
 * Lý do một mẫu không tạo ra được rate. Là hằng chuỗi để ghi thẳng vào
 * eventlog / cột `drop_reason` mà không cần map thêm lần nữa.
 */
enum RateReject: string
{
    /** Chưa có mẫu trước — lần poll đầu tiên của item. Bình thường, không phải lỗi. */
    case NoPrevious = 'no_previous';

    /** Counter nhỏ đi: wrap 32/64-bit, hoặc agent/thiết bị vừa reset. */
    case CounterWentBackwards = 'counter_backwards';

    /** Mốc thời gian mới không lớn hơn mốc cũ: đồng hồ nhảy lùi, hoặc mẫu trùng. */
    case ClockNotMonotonic = 'clock_not_monotonic';

    /** Hai mẫu quá gần nhau so với nhịp cấu hình — dấu hiệu poll chồng nhau. */
    case IntervalTooSmall = 'interval_too_small';
}

final class RateResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?float $rate,
        public readonly ?RateReject $reject,
        /** Chu kỳ thật đã dùng để chia, tính bằng giây (null khi bị loại). */
        public readonly ?float $intervalSec,
    ) {
    }

    public static function value(float $rate, float $intervalSec): self
    {
        return new self(true, $rate, null, $intervalSec);
    }

    public static function drop(RateReject $reject, ?float $intervalSec = null): self
    {
        return new self(false, null, $reject, $intervalSec);
    }
}

/**
 * Một mẫu đo thô, gắn mốc thời gian độ phân giải nano giây.
 *
 * `ns` tách riêng khỏi `clock` (giống cột `ns` của bảng `history` Zabbix,
 * create/src/schema.tmpl) thay vì dùng một float epoch: ở nhịp 10s, một float
 * 64-bit chứa epoch giây (~1.7e9) chỉ còn ~2e-7 s độ phân giải phần lẻ — vẫn đủ,
 * nhưng tách ra thì không phụ thuộc vào việc đó và khớp thẳng với schema.
 */
final class Sample
{
    public function __construct(
        public readonly int $clock,
        public readonly int $ns,
        public readonly float $value,
    ) {
    }

    /**
     * ⚠️ `microtime()` là CLOCK_REALTIME nên độ phân giải thực tế là micro giây
     * (ns luôn là bội của 1000), và nó CÓ THỂ nhảy lùi khi NTP chỉnh đồng hồ.
     * Không dùng `hrtime()` cho mốc này: hrtime là đồng hồ đơn điệu nhưng epoch
     * của nó tuỳ ý (thường là uptime), không ghép được với `clock` epoch thật mà
     * cột `clock` trong DB cần. Nhánh nhảy lùi đã được speed() bắt bằng
     * ClockNotMonotonic thay vì giả vờ không có.
     */
    public static function now(float $value): self
    {
        $wall = microtime(true);
        $sec = (int) floor($wall);

        return new self($sec, (int) round(($wall - $sec) * 1_000_000_000), $value);
    }

    /** Hiệu thời gian tới mẫu $earlier, tính bằng giây (có thể âm). */
    public function secondsSince(self $earlier): float
    {
        return ($this->clock - $earlier->clock) + ($this->ns - $earlier->ns) / 1_000_000_000;
    }
}

final class RateProcessor
{
    /**
     * @param  float  $minIntervalSec  Chu kỳ nhỏ hơn mức này thì loại mẫu, để
     *                                 tránh chia trên khoảng ngắn hơn nhịp làm
     *                                 tươi counter của chính thiết bị. Đặt theo
     *                                 thiết bị chứ không theo nhịp poll; với
     *                                 SNMP thực tế 1.0-2.0 là hợp lý.
     *                                 0.0 = tắt (giữ đúng ngữ nghĩa Zabbix gốc).
     * @param  bool  $allowSingleWrap  Bù đúng MỘT lần wrap khi biết bề rộng
     *                                 counter. Mặc định false = giống Zabbix.
     *                                 Xem ghi chú ở correctWrap().
     */
    public function __construct(
        private readonly float $minIntervalSec = 0.0,
        private readonly bool $allowSingleWrap = false,
    ) {
    }

    /**
     * @param  Sample|null  $prev  Mẫu THÔ trước đó (giá trị counter gốc, không
     *                             phải rate đã tính). null = chưa có.
     * @param  int|null  $counterBits  32 hoặc 64 khi biết bề rộng counter, dùng
     *                                 cho bù wrap. null = không biết.
     */
    public function speed(?Sample $prev, Sample $current, ?int $counterBits = null): RateResult
    {
        if ($prev === null) {
            return RateResult::drop(RateReject::NoPrevious);
        }

        $interval = $current->secondsSince($prev);

        // Zabbix: `if (0 <= zbx_timespec_compare(history_ts, ts)) return FAIL;`
        if ($interval <= 0.0) {
            return RateResult::drop(RateReject::ClockNotMonotonic, $interval);
        }

        if ($interval < $this->minIntervalSec) {
            return RateResult::drop(RateReject::IntervalTooSmall, $interval);
        }

        $delta = $current->value - $prev->value;

        if ($delta < 0.0) {
            $corrected = $this->correctWrap($delta, $counterBits);

            if ($corrected === null) {
                // Zabbix: `if (history_value > value) return FAIL;`
                return RateResult::drop(RateReject::CounterWentBackwards, $interval);
            }

            $delta = $corrected;
        }

        return RateResult::value($delta / $interval, $interval);
    }

    /**
     * Bù một lần tràn counter.
     *
     * MẶC ĐỊNH TẮT, và đây là lựa chọn có lý do chứ không phải thiếu sót:
     * không thể phân biệt "tràn một lần" với "tràn N lần" hay "thiết bị reset".
     * Đoán sai thì sinh ra một đỉnh giả — đúng loại kết quả bịa mà việc thay RRD
     * này đang muốn dẹp. Zabbix chọn bỏ mẫu, và đó là mặc định ở đây.
     *
     * Chỉ bật khi đã chắc chắn về nhịp poll và tốc độ cổng, và CHỈ với counter
     * 32-bit chậm. Với đường 10G, ifInOctets 32-bit tràn sau ~3.4 giây
     * (2^32 byte ÷ 1.25e9 byte/s) — nhịp 10s thì tràn nhiều lần giữa hai mẫu và
     * hàm này sẽ trả số SAI. Ở nhịp dưới 10s bắt buộc dùng ifHCInOctets 64-bit.
     */
    private function correctWrap(float $negativeDelta, ?int $counterBits): ?float
    {
        if (! $this->allowSingleWrap || $counterBits === null) {
            return null;
        }

        $range = match ($counterBits) {
            32 => 4294967296.0,       // 2^32
            64 => 18446744073709551616.0, // 2^64
            default => null,
        };

        if ($range === null) {
            return null;
        }

        $corrected = $negativeDelta + $range;

        // Vẫn âm sau khi cộng một dải ⇒ tràn nhiều lần hoặc reset ⇒ chịu.
        return $corrected >= 0.0 ? $corrected : null;
    }
}
