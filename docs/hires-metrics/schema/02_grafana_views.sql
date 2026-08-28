-- =============================================================================
-- Lớp đọc cho Grafana.
--
-- Grafana nói SQL trực tiếp qua datasource PostgreSQL — không cần plugin, không
-- cần API trung gian. Cái nó cần là: một cột thời gian, một cột giá trị, và một
-- cột nhãn để tách series.
--
-- Ba view dưới đây là ba TẦNG, không phải ba cách nhìn khác nhau. Chọn tầng theo
-- độ rộng cửa sổ (bảng ở mục 4 của README), hoặc dùng metric_auto() để nó tự
-- chọn.
-- =============================================================================

-- -----------------------------------------------------------------------------
-- Nhãn series. Tách riêng để ba view không lặp lại phép nối.
--
-- `label` gộp sẵn thành một chuỗi đọc được vì Grafana đặt tên series theo cột
-- `metric`; giữ các thành phần rời ở dưới để lọc/nhóm bằng biến dashboard.
-- -----------------------------------------------------------------------------
CREATE OR REPLACE VIEW metric_series AS
SELECT
    i.item_id,
    i.device_id,
    i.measurement,
    i.instance,
    i.dataset,
    i.kind,
    i.units,
    i.measurement || '.' || i.instance || '.' || i.dataset AS label
FROM metric_item i
WHERE i.enabled;

-- -----------------------------------------------------------------------------
-- Tầng thô. Cửa sổ tới ~6 giờ.
--
-- `to_timestamp(clock)` trả timestamptz, đúng kiểu Grafana đòi ở cột thời gian.
-- Cộng phần ns vào để hai mẫu trong cùng một giây không chồng lên nhau — ở nhịp
-- 10s điều đó chưa xảy ra, nhưng dữ liệu đã lưu ns thì không có lý do vứt đi.
-- -----------------------------------------------------------------------------
CREATE OR REPLACE VIEW metric_raw AS
SELECT
    to_timestamp(h.clock + h.ns / 1000000000.0) AS "time",
    s.label AS metric,
    h.value,
    s.item_id, s.device_id, s.measurement, s.instance, s.dataset
FROM history h
JOIN metric_series s ON s.item_id = h.item_id;

-- -----------------------------------------------------------------------------
-- Tầng 5 phút và 1 giờ.
--
-- Trả cả ba value_min/avg/max chứ không chỉ avg: ở dữ liệu đã gộp, avg một mình
-- che mất đỉnh. Một cổng chạm trần 1s mỗi 5 phút nhìn hoàn toàn nhàn rỗi nếu chỉ
-- vẽ avg — mà đỉnh mới là thứ người ta đi tìm khi xem biến động lưu lượng.
--
-- `num` được giữ để phân biệt "khoảng này thật sự bằng phẳng" với "khoảng này
-- chỉ còn 1 mẫu sống sót".
-- -----------------------------------------------------------------------------
CREATE OR REPLACE VIEW metric_5m AS
SELECT
    to_timestamp(t.clock) AS "time",
    s.label AS metric,
    t.value_avg AS value,
    t.value_min, t.value_avg, t.value_max, t.num,
    s.item_id, s.device_id, s.measurement, s.instance, s.dataset
FROM trend_5m t
JOIN metric_series s ON s.item_id = t.item_id;

CREATE OR REPLACE VIEW metric_1h AS
SELECT
    to_timestamp(t.clock) AS "time",
    s.label AS metric,
    t.value_avg AS value,
    t.value_min, t.value_avg, t.value_max, t.num,
    s.item_id, s.device_id, s.measurement, s.instance, s.dataset
FROM trend_1h t
JOIN metric_series s ON s.item_id = t.item_id;

-- -----------------------------------------------------------------------------
-- Chọn tầng tự động.
--
-- Một panel Grafana rộng khoảng 1000 px, nên mục tiêu là trả về cỡ đó số điểm.
-- Ngưỡng suy từ chính số điểm mỗi tầng sinh ra (bảng ở mục 4 README):
--
--   cửa sổ    thô@10s   5m      1h
--   6 giờ      2.160     72      6     -> thô
--   24 giờ     8.640    288     24     -> 5m
--   7 ngày    60.480  2.016    168     -> 5m
--   90 ngày        -  25.920  2.160    -> 1h
--
-- Ranh giới đặt ở 6 giờ và 30 ngày. KHÔNG cố nội suy hay làm mượt chỗ chuyển
-- tầng: điểm ở hai tầng là hai phép đo khác nhau, ghép mượt chúng lại là bịa ra
-- dữ liệu không tồn tại.
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION metric_auto(
    p_from  timestamptz,
    p_to    timestamptz,
    p_items bigint[]
) RETURNS TABLE (
    "time"    timestamptz,
    metric    text,
    value     double precision,
    value_min double precision,
    value_max double precision,
    tier      text
)
LANGUAGE plpgsql STABLE AS $$
DECLARE
    span interval := p_to - p_from;
BEGIN
    IF span <= interval '6 hours' THEN
        RETURN QUERY
        SELECT r."time", r.metric, r.value, r.value, r.value, 'raw'::text
        FROM metric_raw r
        WHERE r.item_id = ANY(p_items) AND r."time" >= p_from AND r."time" < p_to
        ORDER BY 1;
    ELSIF span <= interval '30 days' THEN
        RETURN QUERY
        SELECT t."time", t.metric, t.value_avg, t.value_min, t.value_max, '5m'::text
        FROM metric_5m t
        WHERE t.item_id = ANY(p_items) AND t."time" >= p_from AND t."time" < p_to
        ORDER BY 1;
    ELSE
        RETURN QUERY
        SELECT t."time", t.metric, t.value_avg, t.value_min, t.value_max, '1h'::text
        FROM metric_1h t
        WHERE t.item_id = ANY(p_items) AND t."time" >= p_from AND t."time" < p_to
        ORDER BY 1;
    END IF;
END;
$$;

-- -----------------------------------------------------------------------------
-- Ví dụ truy vấn dùng thẳng trong Grafana.
--
--   SELECT "time", metric, value
--   FROM metric_raw
--   WHERE device_id = $device
--     AND measurement = 'ports'
--     AND dataset IN ('INOCTETS','OUTOCTETS')
--     AND $__timeFilter("time")
--   ORDER BY 1;
--
-- Biến dashboard cho danh sách cổng:
--
--   SELECT DISTINCT instance FROM metric_series
--   WHERE device_id = $device AND measurement = 'ports';
-- -----------------------------------------------------------------------------
