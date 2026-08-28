-- =============================================================================
-- Kho metric kiểu Zabbix cho LibreNMS, thay cho RRD.
--
-- Đối chiếu schema Zabbix thật: zabbix/create/src/schema.tmpl (commit 30d91f5)
--   TABLE|history|itemid,clock,ns|0    -> history bên dưới
--   TABLE|trends|itemid,clock|0        -> trend_1h bên dưới
-- Khác biệt có chủ đích so với Zabbix được ghi rõ tại từng bảng.
--
-- Chạy được trên PostgreSQL thuần (phân vùng khai báo sẵn có từ PG 10).
-- TimescaleDB là TUỲ CHỌN chồng lên trên, không bắt buộc — xem 02_timescale.sql.
-- =============================================================================

-- -----------------------------------------------------------------------------
-- metric_item — sổ đăng ký item. Thay cho cặp (tên file .rrd, tên dataset).
--
-- Ở LibreNMS hiện tại một "dataset" chỉ tồn tại bên trong file RRD; không có
-- bảng nào biết danh sách metric đang tồn tại. Đo trên code thật: 357 chỗ gọi
-- RrdDefinition::make() và 2268 lượt addDataset(). Toàn bộ số đó phải trở thành
-- hàng trong bảng này.
-- -----------------------------------------------------------------------------
CREATE TABLE metric_item (
    item_id      bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    device_id    integer  NOT NULL,

    -- Bộ ba định danh, ánh xạ 1-1 từ lời gọi Datastore::put() hiện tại:
    --   measurement <- tham số $measurement  ('ports', 'processors', ...)
    --   instance    <- $tags['rrd_name']     ('port-id-1234')
    --   dataset     <- khoá trong $fields    ('INOCTETS')
    measurement  text     NOT NULL,
    instance     text     NOT NULL DEFAULT '',
    dataset      text     NOT NULL,

    -- 0 = float (bảng history), 1 = unsigned integer (bảng history_uint).
    -- Tách hai bảng như Zabbix: bigint nén tốt hơn hẳn double, và counter octet
    -- vượt 2^53 sẽ mất chính xác nếu ép về double.
    value_type   smallint NOT NULL DEFAULT 0,

    -- 0 = gauge (lưu thẳng), 1 = counter (phải qua RateProcessor trước khi lưu).
    -- Đo trên code thật, 2268 dataset chia ra: GAUGE 1293, DERIVE 606,
    -- COUNTER 351, DDERIVE 3, DCOUNTER 1, ABSOLUTE 1.
    -- Tức 961 dataset thuộc nhóm counter và ĐỀU đang dựa vào việc RRD tự tính
    -- rate bên trong. Bỏ RRD thì 961 chỗ đó phải có bộ tính rate thay thế.
    kind         smallint NOT NULL DEFAULT 0,

    interval_ms  integer  NOT NULL DEFAULT 10000,
    units        text,

    -- Retention theo từng item, như Zabbix. Housekeeper đọc cột này.
    history_sec  integer  NOT NULL DEFAULT 172800,    -- 2 ngày mẫu thô
    trend_sec    integer  NOT NULL DEFAULT 63072000,  -- 2 năm trend 1h

    enabled      boolean  NOT NULL DEFAULT true,
    created_at   timestamptz NOT NULL DEFAULT now(),

    CONSTRAINT metric_item_uniq UNIQUE (device_id, measurement, instance, dataset),
    CONSTRAINT metric_item_value_type_ck CHECK (value_type IN (0, 1)),
    CONSTRAINT metric_item_kind_ck       CHECK (kind IN (0, 1)),
    -- Nhịp dưới 1s không có ý nghĩa với SNMP và sẽ vượt nhịp làm tươi counter
    -- của chính thiết bị (xem RateProcessor::$minIntervalSec).
    CONSTRAINT metric_item_interval_ck   CHECK (interval_ms >= 1000)
);

CREATE INDEX metric_item_device_idx ON metric_item (device_id, measurement);

-- -----------------------------------------------------------------------------
-- metric_latest — mẫu THÔ gần nhất của mỗi item.
--
-- Tương đương value cache trong RAM của Zabbix server, nhưng phải nằm trên đĩa
-- vì LibreNMS không có tiến trình poll thường trú (mỗi lần poll là một tiến
-- trình mới — xem README, Rào cản 1).
--
-- `value` là giá trị THÔ đọc từ thiết bị (counter chưa chia), KHÔNG phải rate.
-- Rate được suy ra từ cặp (mẫu này, mẫu kế tiếp); lưu rate ở đây thì mất mất
-- gốc để tính vòng sau.
--
-- Đây là bảng chống gấp dữ liệu. Xem reference/LatestValueStore.php.
-- -----------------------------------------------------------------------------
CREATE TABLE metric_latest (
    item_id    bigint  PRIMARY KEY REFERENCES metric_item (item_id) ON DELETE CASCADE,
    clock      bigint  NOT NULL,   -- epoch giây
    ns         integer NOT NULL,   -- phần nano trong giây đó, [0, 1e9)
    value      double precision NOT NULL,

    CONSTRAINT metric_latest_ns_ck CHECK (ns >= 0 AND ns < 1000000000)
);

-- -----------------------------------------------------------------------------
-- history / history_uint — mẫu thô, phân vùng theo thời gian.
--
-- Khớp Zabbix: khoá chính (itemid, clock, ns).
--
-- Vì sao PHÂN VÙNG chứ không phải một bảng phẳng: housekeeper phải xoá dữ liệu
-- cũ liên tục. DELETE hàng loạt trên bảng phẳng sinh bloat và ép autovacuum
-- chạy nặng; DROP một partition là thao tác metadata, gần như tức thời. Đây
-- cũng chính là lý do Zabbix khuyến nghị TimescaleDB cho tải cao.
--
-- clock là bigint epoch giây (không phải timestamptz) để khớp Zabbix và để
-- biểu thức phân vùng là số học thuần, không phụ thuộc timezone của session.
-- -----------------------------------------------------------------------------
CREATE TABLE history (
    item_id bigint  NOT NULL,
    clock   bigint  NOT NULL,
    ns      integer NOT NULL,
    value   double precision NOT NULL,
    PRIMARY KEY (item_id, clock, ns)
) PARTITION BY RANGE (clock);

CREATE TABLE history_uint (
    item_id bigint  NOT NULL,
    clock   bigint  NOT NULL,
    ns      integer NOT NULL,
    value   bigint  NOT NULL,
    PRIMARY KEY (item_id, clock, ns)
) PARTITION BY RANGE (clock);

-- -----------------------------------------------------------------------------
-- trend_5m / trend_1h — hai tầng tổng hợp.
--
-- ⚠️ KHÁC Zabbix có chủ đích. Zabbix chỉ có MỘT tầng trend, gộp theo giờ, vì
-- item Zabbix mặc định nhịp 1 phút — 60 mẫu một giờ là hợp lý. Ở nhịp 10s một
-- giờ có 360 mẫu, và nhảy thẳng từ mẫu thô sang trend 1h tạo một hố:
--
--   cửa sổ 7 ngày  = 60.480 mẫu thô  -> quá nhiều để đọc thô
--                  = 168 điểm 1h     -> mất hết mọi biến động dưới một giờ
--
-- Tầng 5 phút lấp hố đó: 7 ngày = 2.016 điểm, vừa đúng độ rộng một đồ thị.
--
-- num = số mẫu thô đã gộp. Bắt buộc phải có: thiếu nó thì không phân biệt được
-- "khoảng này thật sự bằng phẳng" với "khoảng này chỉ có 1 mẫu sống sót".
-- -----------------------------------------------------------------------------
CREATE TABLE trend_5m (
    item_id   bigint  NOT NULL,
    clock     bigint  NOT NULL,   -- mốc đầu khung, bội của 300
    num       integer NOT NULL,
    value_min double precision NOT NULL,
    value_avg double precision NOT NULL,
    value_max double precision NOT NULL,
    PRIMARY KEY (item_id, clock)
) PARTITION BY RANGE (clock);

CREATE TABLE trend_1h (
    item_id   bigint  NOT NULL,
    clock     bigint  NOT NULL,   -- mốc đầu khung, bội của 3600
    num       integer NOT NULL,
    value_min double precision NOT NULL,
    value_avg double precision NOT NULL,
    value_max double precision NOT NULL,
    PRIMARY KEY (item_id, clock)
) PARTITION BY RANGE (clock);

-- -----------------------------------------------------------------------------
-- Tạo partition. Trên PG thuần phải tự sinh trước; TimescaleDB làm tự động.
--
-- Chọn độ rộng partition: mục tiêu là mỗi partition đủ nhỏ để DROP không gây
-- khựng, và đủ lớn để số partition không phình (planner phải duyệt hết danh
-- sách partition ở mỗi truy vấn).
--   history  : 1 ngày  -> giữ 2 ngày = 2-3 partition sống
--   trend_5m : 30 ngày -> giữ 90 ngày = 3-4 partition
--   trend_1h : 1 năm   -> giữ 2 năm  = 2-3 partition
-- -----------------------------------------------------------------------------
-- DEFAULT partition — LƯỚI AN TOÀN, KHÔNG PHẢI TUỲ CHỌN.
--
-- Đã đo thật trên PG 16.13: chèn một lô 3 mẫu mà có ĐÚNG MỘT mẫu rơi ngoài mọi
-- partition thì Postgres báo
--     ERROR: no partition of relation "history" found for row
-- và số mẫu vào được là 0 — HỎNG CẢ LÔ, không phải bỏ riêng mẫu lệch.
--
-- Ở nhịp 10s, một thiết bị lệch đồng hồ đủ để giết mọi lần ghi lô của cả hệ
-- thống. DEFAULT partition hứng các mẫu lệch đó (đã kiểm: mẫu lệch rơi vào
-- history_default, hai mẫu còn lại vào đúng partition ngày của chúng).
--
-- Cái giá phải trả: khi ATTACH một partition mới, Postgres phải quét DEFAULT để
-- chắc không có hàng nào thuộc về khoảng mới. Vì vậy DEFAULT phải được theo dõi
-- và dọn — nó là nơi báo động, không phải nơi chứa dữ liệu bình thường.
CREATE TABLE history_default      PARTITION OF history      DEFAULT;
CREATE TABLE history_uint_default PARTITION OF history_uint DEFAULT;
CREATE TABLE trend_5m_default     PARTITION OF trend_5m     DEFAULT;
CREATE TABLE trend_1h_default     PARTITION OF trend_1h     DEFAULT;

CREATE OR REPLACE FUNCTION metric_ensure_partition(
    p_parent text,
    p_from   bigint,
    p_width  bigint
) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE
    v_start   bigint := (p_from / p_width) * p_width;
    v_end     bigint := ((p_from / p_width) * p_width) + p_width;
    v_name    text   := format('%s_p%s', p_parent, v_start);
    v_default text   := format('%s_default', p_parent);
    v_stray   bigint;
BEGIN
    IF to_regclass(quote_ident(v_name)) IS NOT NULL THEN
        RETURN v_name; -- da co, idempotent
    END IF;

    IF to_regclass(quote_ident(v_default)) IS NULL THEN
        EXECUTE format(
            'CREATE TABLE %I PARTITION OF %I FOR VALUES FROM (%s) TO (%s)',
            v_name, p_parent, v_start, v_end
        );
        RETURN v_name;
    END IF;

    EXECUTE format('SELECT count(*) FROM %I WHERE clock >= %s AND clock < %s', v_default, v_start, v_end)
        INTO v_stray;

    IF v_stray = 0 THEN
        EXECUTE format(
            'CREATE TABLE %I PARTITION OF %I FOR VALUES FROM (%s) TO (%s)',
            v_name, p_parent, v_start, v_end
        );
        RETURN v_name;
    END IF;

    -- ĐÃ XẢY RA THẬT trong phiên kiểm chứng bằng poll thật (xem README, mục
    -- "Giai đoạn 2c"): một script khác ghi thẳng vào bảng cha cho cửa sổ
    -- CHƯA có partition, quên gọi hàm này trước. 14 hàng rơi vào DEFAULT theo
    -- đúng thiết kế (lưới an toàn hoạt động) — nhưng sau đó, khi Tsdb::flush()
    -- gọi hàm này để tạo partition thật cho đúng cửa sổ đó, PostgreSQL từ
    -- chối:
    --   "updated partition constraint for default partition would be violated"
    -- và sẽ từ chối MÃI MÃI cho tới khi có người dọn tay — một vùng chết
    -- không tự phục hồi, y hệt loại "kết quả giả/im lặng hỏng" mà dự án này
    -- muốn dẹp.
    --
    -- Cách sửa: dùng LIKE để tạo bảng cùng cấu trúc, DỜI đúng các hàng lệch
    -- ra khỏi DEFAULT bằng một câu lệnh nguyên tử (DELETE ... RETURNING * làm
    -- nguồn cho INSERT), rồi ATTACH vào bảng cha. Đã kiểm thật: dời đúng 14/14
    -- hàng, không mất dữ liệu, gọi lại lần hai idempotent.
    RAISE NOTICE 'metric_ensure_partition(%): % hàng lệch nằm trong % thuộc cửa sổ [%,%), đang dời ra partition riêng',
        p_parent, v_stray, v_default, v_start, v_end;

    EXECUTE format('CREATE TABLE %I (LIKE %I INCLUDING ALL)', v_name, p_parent);
    EXECUTE format(
        'WITH moved AS (DELETE FROM %I WHERE clock >= %s AND clock < %s RETURNING *)
         INSERT INTO %I SELECT * FROM moved',
        v_default, v_start, v_end, v_name
    );
    EXECUTE format(
        'ALTER TABLE %I ATTACH PARTITION %I FOR VALUES FROM (%s) TO (%s)',
        p_parent, v_name, v_start, v_end
    );

    RETURN v_name;
END;
$$;

-- -----------------------------------------------------------------------------
-- Housekeeper. Xoá bằng DROP PARTITION, không phải DELETE.
--
-- Trả về tên các partition đã bỏ để gọi được từ code và LOG SỐ THẬT, thay vì
-- báo "đã dọn dẹp" mà không biết dọn được gì.
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION metric_drop_partitions_before(
    p_parent text,
    p_cutoff bigint
) RETURNS SETOF text
LANGUAGE plpgsql AS $$
DECLARE
    r record;
BEGIN
    FOR r IN
        SELECT c.relname,
               -- Cận trên của partition, moi từ biểu thức FOR VALUES.
               (regexp_match(
                   pg_get_expr(c.relpartbound, c.oid),
                   E'TO \\(''?(-?\\d+)''?\\)'
               ))[1]::bigint AS upper_bound
        FROM pg_class c
        JOIN pg_inherits i ON i.inhrelid = c.oid
        JOIN pg_class p ON p.oid = i.inhparent
        WHERE p.relname = p_parent
    LOOP
        IF r.upper_bound IS NOT NULL AND r.upper_bound <= p_cutoff THEN
            EXECUTE format('DROP TABLE %I', r.relname);
            RETURN NEXT r.relname;
        END IF;
    END LOOP;
END;
$$;
