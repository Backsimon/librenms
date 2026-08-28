<?php

/**
 * LatestValueStore.php
 *
 * Kho "mẫu thô gần nhất" của mỗi item — tương đương value cache của Zabbix
 * server, nhưng nằm trên DB vì LibreNMS không có tiến trình thường trú giữ
 * trạng thái (mỗi lần poll là một tiến trình mới, xem README mục Rào cản 1).
 *
 * ĐÂY LÀ CHỖ SỬA LỖI "GẤP DỮ LIỆU", không phải ở phép chia trong RateProcessor.
 *
 * Cơ chế lỗi (suy ra từ code thật, xem README mục "Gấp dữ liệu — cơ chế 1"):
 *
 *   Khoá poll của LibreNMS là `redis.set(key, owner, ex=poller.frequency, nx=True)`
 *   (LibreNMS/__init__.py:546) và KHÔNG được gia hạn trong lúc poll. Nếu một
 *   vòng poll chạy lâu hơn `frequency` thì khoá tự hết hạn, vòng dispatch kế
 *   tiếp thấy thiết bị "rảnh" và bắn thêm một tiến trình poll THỨ HAI trên cùng
 *   thiết bị. Ở nhịp 300s chuyện này hiếm; ở nhịp 10s nó là mặc định với bất kỳ
 *   thiết bị nào nhiều cổng.
 *
 *   Khi đó, với trạng thái "mẫu trước" ghi đè vô điều kiện (đúng như
 *   ports.inc.php:948-950 đang làm với cột poll_time/`*_prev`):
 *
 *     t=0    A đọc prev = (v0, t0)          B chưa chạy
 *     t=1    B đọc prev = (v0, t0)          <- cùng một mốc, A chưa ghi xong
 *     t=2    B đo (v2, t2), phát rate (v2-v0)/(t2-t0), ghi prev = (v2, t2)
 *     t=3    A đo (v1, t1) với t1 < t2, phát rate (v1-v0)/(t1-t0),
 *            GHI ĐÈ prev = (v1, t1)         <- lùi trạng thái về mốc cũ hơn
 *     t=10   vòng sau đo (v3, t3), tính (v3-v1)/(t3-t1)
 *
 *   Đoạn [t1, t2] bị tính HAI LẦN: một lần trong rate của B, một lần nữa trong
 *   rate của vòng sau. Trên đồ thị là một đỉnh cao gần gấp đôi. Phép chia ở mọi
 *   bước đều đúng — cái sai là prev bị lùi.
 *
 * Cách chặn: ghi prev bằng compare-and-set ĐƠN ĐIỆU. Chỉ ghi đè khi mẫu mới
 * thực sự mới hơn mẫu đang lưu; nếu không thì mẫu đó là mẫu muộn của một tiến
 * trình chậm và phải bị BỎ, cả giá trị lẫn rate. Đây chính là thứ mà Zabbix
 * được miễn phí nhờ chỉ có một tiến trình ghi mỗi item.
 *
 * `putIfNewer()` phải trả về mẫu trước đó VÀ quyết định ghi/không ghi trong
 * MỘT thao tác nguyên tử. Tách thành get() rồi put() là tự dựng lại đúng cuộc
 * đua vừa mô tả.
 */

declare(strict_types=1);

namespace LibreNMS\Data\Metrics;

/**
 * Kết quả của một lần nạp mẫu thô.
 */
final class LatestSwapResult
{
    public function __construct(
        /** true = mẫu này mới nhất và đã được ghi; false = mẫu muộn, phải bỏ. */
        public readonly bool $accepted,
        /** Mẫu ngay trước đó, null nếu đây là mẫu đầu tiên của item. */
        public readonly ?Sample $previous,
    ) {
    }
}

interface LatestValueStore
{
    /**
     * Nguyên tử: nếu $sample mới hơn mẫu đang lưu thì ghi đè và trả về mẫu cũ
     * kèm accepted=true; ngược lại KHÔNG ghi gì và trả về accepted=false.
     */
    public function putIfNewer(int $itemId, Sample $sample): LatestSwapResult;
}

/**
 * Bản PostgreSQL. Một câu lệnh duy nhất, khoá hàng bằng chính UPDATE.
 *
 * `INSERT ... ON CONFLICT DO UPDATE ... WHERE` là chỗ mấu chốt: mệnh đề WHERE
 * trên DO UPDATE chạy sau khi hàng đã bị khoá, nên hai tiến trình cùng chạy câu
 * này sẽ được tuần tự hoá bởi chính Postgres. Cái thua sẽ không cập nhật hàng
 * nào và RETURNING không trả dòng nào.
 *
 * `EXCLUDED` là hàng định chèn, `metric_latest` là hàng đang có. RETURNING trả
 * giá trị CŨ nhờ đọc từ bảng đích trước khi UPDATE hiện hình — trong Postgres,
 * RETURNING của DO UPDATE trả giá trị MỚI, nên phải lấy giá trị cũ bằng một CTE
 * đọc trước. Xem ghi chú trong SQL bên dưới.
 */
final class PostgresLatestValueStore implements LatestValueStore
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function putIfNewer(int $itemId, Sample $sample): LatestSwapResult
    {
        // CTE `before` chụp lại hàng cũ TRƯỚC khi UPSERT chạy. Postgres đánh giá
        // mọi CTE trên cùng một snapshot, nên `before` luôn là trạng thái trước
        // lệnh này. FOR UPDATE trong CTE khoá hàng để lần chạy song song thứ hai
        // phải chờ, thay vì cả hai cùng đọc trạng thái cũ.
        $sql = <<<'SQL'
            WITH before AS (
                SELECT clock, ns, value
                FROM metric_latest
                WHERE item_id = :item_id
                FOR UPDATE
            ), upsert AS (
                INSERT INTO metric_latest (item_id, clock, ns, value)
                VALUES (:item_id2, :clock, :ns, :value)
                ON CONFLICT (item_id) DO UPDATE
                    SET clock = EXCLUDED.clock,
                        ns    = EXCLUDED.ns,
                        value = EXCLUDED.value
                    WHERE (metric_latest.clock, metric_latest.ns)
                        < (EXCLUDED.clock, EXCLUDED.ns)
                RETURNING 1 AS written
            )
            SELECT
                (SELECT count(*) FROM upsert) AS written,
                before.clock, before.ns, before.value
            FROM (SELECT 1) AS one
            LEFT JOIN before ON true
        SQL;

        $st = $this->pdo->prepare($sql);
        $st->execute([
            'item_id' => $itemId,
            'item_id2' => $itemId,
            'clock' => $sample->clock,
            'ns' => $sample->ns,
            'value' => $sample->value,
        ]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);

        $previous = $row !== false && $row['clock'] !== null
            ? new Sample((int) $row['clock'], (int) $row['ns'], (float) $row['value'])
            : null;

        return new LatestSwapResult(
            accepted: $row !== false && (int) $row['written'] === 1,
            previous: $previous,
        );
    }
}

/**
 * Bản trong RAM, dùng cho test và cho chế độ chạy một tiến trình.
 *
 * Không thread-safe và không cần: PHP-FPM/CLI mỗi tiến trình một không gian
 * nhớ. Nó có mặt để test được ngữ nghĩa putIfNewer mà không cần dựng DB, và để
 * kịch bản interleaving trong test mô phỏng được đúng cuộc đua.
 */
final class InMemoryLatestValueStore implements LatestValueStore
{
    /** @var array<int, Sample> */
    private array $latest = [];

    public function putIfNewer(int $itemId, Sample $sample): LatestSwapResult
    {
        $previous = $this->latest[$itemId] ?? null;

        if ($previous !== null && $sample->secondsSince($previous) <= 0.0) {
            return new LatestSwapResult(accepted: false, previous: $previous);
        }

        $this->latest[$itemId] = $sample;

        return new LatestSwapResult(accepted: true, previous: $previous);
    }
}

/**
 * Ghép kho mẫu trước với bộ tính rate. Đây là toàn bộ đường đi của một mẫu
 * counter, từ SNMP tới điểm sẽ ghi vào bảng history.
 */
final class CounterIngest
{
    public function __construct(
        private readonly LatestValueStore $store,
        private readonly RateProcessor $rates,
    ) {
    }

    /**
     * @return RateResult ok=true kèm rate để ghi vào history; ok=false thì
     *                    KHÔNG ghi gì cả — không ghi 0, không ghi giá trị cũ.
     */
    public function ingest(int $itemId, Sample $raw, ?int $counterBits = null): RateResult
    {
        $swap = $this->store->putIfNewer($itemId, $raw);

        if (! $swap->accepted) {
            // Một tiến trình khác đã xử lý khoảng thời gian này rồi. Nếu vẫn
            // phát rate ở đây thì chính là gấp dữ liệu.
            return RateResult::drop(RateReject::ClockNotMonotonic);
        }

        return $this->rates->speed($swap->previous, $raw, $counterBits);
    }
}
