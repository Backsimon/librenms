#!/usr/bin/env bash
#
# deploy.sh — Dựng kho metric TSDB cho bản LibreNMS này trên một host thật.
#
# Khác với bản deploy.sh cũ (khi mã nguồn còn nằm rời dưới dạng patch trong
# repo ai-team-orchestrator): hai bản vá (chặn gấp dữ liệu + kho TSDB) giờ đã
# là COMMIT THẬT trong lịch sử git của chính repo này (nhánh hires-metrics,
# trên nền upstream librenms/librenms commit bb01e356). Không còn bước
# `git apply` nào cả — bạn chỉ cần `git clone` đúng nhánh là có sẵn code.
#
# Script này chỉ còn lo phần HẠ TẦNG: dựng DB metric PostgreSQL, cấu hình
# .env, bật tsdb.enable mà giữ nguyên rrd.enable (ghi song song trước).
#
# Chạy TRÊN CHÍNH host đích, từ thư mục gốc của checkout LibreNMS này:
#   bash docs/hires-metrics/deploy.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LNMS_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"

if [[ ! -f "$LNMS_DIR/artisan" ]]; then
    echo "LOI: không tìm thấy artisan ở $LNMS_DIR — chạy script này từ đúng vị trí" >&2
    echo "  docs/hires-metrics/deploy.sh bên trong checkout LibreNMS." >&2
    exit 1
fi
cd "$LNMS_DIR"

echo "=== 1. Xác nhận đang ở nhánh hires-metrics (hoặc dẫn xuất từ nó) ==="
git log --oneline -5
echo ""
echo "Nếu không thấy commit 'Add sub-10s traffic metrics' và 'includes/polling/ports.inc.php:"
echo "Monotonic compare-and-set' ở trên, bạn đang KHÔNG ở đúng nhánh — dừng lại, kiểm tra."
read -rp "Đúng nhánh rồi, tiếp tục? [y/N] " CONFIRM
[[ "$CONFIRM" == "y" || "$CONFIRM" == "Y" ]] || { echo "Dừng theo yêu cầu."; exit 0; }

echo ""
echo "=== 2. composer install (nếu chưa có vendor/) ==="
if [[ ! -f "$LNMS_DIR/vendor/autoload.php" ]]; then
    composer install --no-dev --no-interaction --prefer-dist
else
    echo "  vendor/ đã có, bỏ qua."
fi

echo ""
echo "=== 3. Dựng kho metric PostgreSQL ==="
read -rp "Tên database cho kho metric [librenms_metrics]: " TSDB_DB
TSDB_DB="${TSDB_DB:-librenms_metrics}"
read -rp "PostgreSQL host [127.0.0.1]: " TSDB_HOST
TSDB_HOST="${TSDB_HOST:-127.0.0.1}"
read -rp "PostgreSQL user [librenms]: " TSDB_USER
TSDB_USER="${TSDB_USER:-librenms}"
read -rsp "PostgreSQL password: " TSDB_PASS
echo ""

export PGPASSWORD="$TSDB_PASS"
if ! psql -h "$TSDB_HOST" -U "$TSDB_USER" -lqt 2>/dev/null | cut -d'|' -f1 | grep -qw "$TSDB_DB"; then
    echo "  Database '$TSDB_DB' chưa có, đang tạo..."
    createdb -h "$TSDB_HOST" -U "$TSDB_USER" "$TSDB_DB"
fi
psql -v ON_ERROR_STOP=1 -h "$TSDB_HOST" -U "$TSDB_USER" -d "$TSDB_DB" -f "$SCRIPT_DIR/schema/01_metrics.sql"
psql -v ON_ERROR_STOP=1 -h "$TSDB_HOST" -U "$TSDB_USER" -d "$TSDB_DB" -f "$SCRIPT_DIR/schema/02_grafana_views.sql"
echo "  Schema + view Grafana đã dựng xong."

echo ""
echo "=== 4. Cấu hình .env ==="
ENV_FILE="$LNMS_DIR/.env"
if [[ ! -f "$ENV_FILE" ]]; then
    echo "LOI: không thấy $ENV_FILE — cấu hình DB chính (MySQL/MariaDB) của LibreNMS trước." >&2
    exit 1
fi
if grep -q "^TSDB_HOST=" "$ENV_FILE"; then
    echo "  .env đã có TSDB_HOST, bỏ qua bước ghi (sửa tay nếu cần đổi)."
else
    {
        echo ""
        echo "# --- Kho metric TSDB (thêm bởi deploy.sh, $(date -Iseconds)) ---"
        echo "TSDB_HOST=$TSDB_HOST"
        echo "TSDB_DATABASE=$TSDB_DB"
        echo "TSDB_USERNAME=$TSDB_USER"
        echo "TSDB_PASSWORD=$TSDB_PASS"
    } >> "$ENV_FILE"
    echo "  Đã thêm TSDB_* vào .env."
fi

echo ""
echo "=== 5. Bật tsdb, GIỮ NGUYÊN rrd.enable (ghi song song trước) ==="
php artisan config:set tsdb.enable true
echo "  tsdb.enable = true. rrd.enable KHÔNG bị đổi — đối chiếu vài giờ trước khi"
echo "  cân nhắc 'php artisan config:set rrd.enable false' (xem README mục 7d)."

echo ""
echo "=== 6. Lịch chạy roll-up + housekeeper ==="
CRON_LINE="*/5 * * * * $(whoami) cd $LNMS_DIR && php artisan tsdb:maintain >> storage/logs/tsdb-maintain.log 2>&1"
echo "  Thêm dòng sau vào crontab SAU KHI tự soát đường dẫn/user:"
echo ""
echo "  $CRON_LINE"

echo ""
echo "=== XONG. Việc tiếp theo: ==="
echo "  1. Poll một thiết bị thử:  php artisan device:poll <device_id> -vv"
echo "  2. Đối chiếu:  psql -h $TSDB_HOST -U $TSDB_USER -d $TSDB_DB \\"
echo "       -c \"SELECT * FROM metric_raw ORDER BY time DESC LIMIT 20;\""
echo "  3. Trỏ Grafana vào datasource PostgreSQL: host=$TSDB_HOST db=$TSDB_DB"
echo "  4. Đọc docs/hires-metrics/README.md mục 'Giới hạn của những gì đã kiểm"
echo "     chứng' — patch đã chạy thật trên máy khác, chưa chạy trên host này."
