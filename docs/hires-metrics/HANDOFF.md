# Bàn giao cho phiên Claude Code cục bộ (có SSH tới 172.28.30.190)

Dán nguyên văn phần dưới đây làm tin nhắn đầu tiên cho phiên Claude Code chạy
trên máy có quyền SSH vào `172.28.30.190`.

---

Bạn đang tiếp tục một việc từ phiên Claude Code khác (chạy trên cloud sandbox,
không có đường mạng tới host LAN của tôi). Toàn bộ nghiên cứu, code, và test đã
xong và đã push lên GitHub — việc của bạn là **triển khai lên host thật
`172.28.30.190` và tiếp tục kiểm chứng bằng phần cứng thật** mà phiên trước
không chạm tới được.

## Lấy code

Repo này **là** LibreNMS đã cải tiến — không còn là patch rời nằm nhờ trong
repo khác nữa. Clone thẳng nhánh `hires-metrics`, đó chính là thứ deploy:

```bash
git clone -b hires-metrics https://github.com/Backsimon/librenms.git /đường/dẫn/tới/librenms
```

Lịch sử git đọc được luôn: `bb01e356` (upstream librenms/librenms gốc) →
`phase1 base` (chặn gấp dữ liệu) → `Add sub-10s traffic metrics` (kho TSDB +
mốc thời gian). Đọc `docs/hires-metrics/README.md` trước — nó có đủ ngữ cảnh:
vì sao dự án này tồn tại, ba giai đoạn đã làm, và mục **"Giới hạn của những gì
đã kiểm chứng"** ở cuối nói rõ cái gì đã chạy thật, cái gì chưa.

## Bối cảnh cần biết trước khi làm

Mục tiêu gốc: LibreNMS hiện lấy mẫu lưu lượng mỗi 5 phút bằng RRD; cần hạ
xuống dưới 10 giây để thấy biến động lưu lượng, dùng kiểu lưu trữ giống
Zabbix, và **không được để dữ liệu bị đếm gấp đôi** khi hai tiến trình poll
chồng nhau (lỗi có thật, đã truy ra cơ chế và sửa — xem README mục 2).

Người dùng (chủ host) đã quyết định: **giữ LibreNMS nguyên vẹn**, không fork,
không viết app mới — vì khả năng tự nhận diện + discovery thiết bị của nó là
tài sản lớn (đo được: chỉ ~95 dòng PHP + ~1.500 file YAML khai báo, phần còn
lại là ~82.000 dòng module discovery/polling không đáng viết lại). Grafana chỉ
là phụ, không phải yêu cầu bắt buộc.

Đã làm và **đã kiểm chứng bằng SNMP thật + Laravel thật + MySQL/PostgreSQL
thật** trong phiên trước (không phải chỉ đọc code):

1. **`phase1-anti-double-count.patch`** — sửa gấp dữ liệu ngay trên LibreNMS
   gốc, không đụng RRD. Ternary đảo làm hỏng `poll_period`, kẹp chu kỳ về 1s
   gây sai rate 10-300 lần, CAS đơn điệu chống hai poller chồng nhau, gia hạn
   khoá poll.
2. **`phase2-tsdb-store.patch`** — thêm mốc thời gian thật vào mọi backend ghi
   (`WriteInterface`), thêm kho `Tsdb` (PostgreSQL, mô phỏng Zabbix
   history/trends), `lnms tsdb:maintain` (roll-up + housekeeper), view SQL cho
   Grafana, `config/queue.php`.
3. Trong lúc chạy `device:poll` thật qua Laravel + MariaDB + `snmpd` giả lập
   trên chính máy cloud đó, **tìm và sửa 2 lỗi thật**:
   - Laravel tự tiêm nhầm kết nối MySQL vào `Tsdb` (constructor có type-hint
     `?ConnectionInterface` — container auto-wire bất kể default `null`).
   - `metric_ensure_partition()` kẹt vĩnh viễn nếu bảng `DEFAULT` partition đã
     lỡ giữ dữ liệu thuộc cửa sổ sắp tạo — đã sửa tự phục hồi.

96/96 test qua (`docs/hires-metrics/reference/*_test.php`), nhưng **chưa có
gì chạy trên phần cứng thật của người dùng** — máy cloud kia không có mạng
LAN, không có thiết bị SNMP thật, không đo được nhịp poll thật trên hạ tầng
thật. Đó chính xác là việc còn lại của bạn.

## Việc cần làm trên `172.28.30.190`

### 1. Nếu host đã có LibreNMS cũ (upstream, chưa cải tiến)

Đây là quyết định cần hỏi người dùng trước, không tự ý chọn: **thay checkout
hiện có bằng repo này** (an toàn hơn, vì lịch sử git đã đúng từ `bb01e35`), hay
**giữ checkout cũ và merge nhánh `hires-metrics` vào** (giữ được lịch sử/cấu
hình cũ nếu host đã tuỳ biến nhiều). Nếu host đang ở bản LibreNMS mới hơn
`bb01e356` nhiều, merge có thể conflict — đọc kỹ từng đoạn trước khi ép, mỗi
đoạn vá đều có comment giải thích "tại sao", không chỉ "cái gì".

```bash
ssh <user>@172.28.30.190
cd /đường/dẫn/tới/librenms   # tìm bằng: find / -maxdepth 4 -name artisan 2>/dev/null
git log -1 --format='%H %ci'
git remote add hires https://github.com/Backsimon/librenms.git   # neu chon merge
```

### 2. Backup trước khi đụng vào bất cứ thứ gì

Đây là host thật của người dùng — theo đúng nguyên tắc thận trọng, **luôn hỏi
xác nhận trước khi**: ghi đè file cấu hình, đổi `rrd.enable`, chạy migration,
hoặc bất kỳ thao tác khó đảo ngược nào. `git status` trước khi táy máy.

```bash
mysqldump librenms > ~/librenms-backup-$(date +%s).sql   # hoặc pg_dump nếu dùng Postgres
cp .env ~/.env.backup
```

### 3. Chạy `deploy.sh`

```bash
cd /đường/dẫn/tới/librenms   # checkout của repo Backsimon/librenms, nhánh hires-metrics
bash docs/hires-metrics/deploy.sh
```

Script chỉ còn lo phần hạ tầng (patch đã nằm sẵn trong git history, không cần
`git apply` nữa): `composer install` nếu thiếu `vendor/`, dựng DB
`librenms_metrics` + hai file schema PostgreSQL, thêm `TSDB_*` vào `.env`, bật
`tsdb.enable` **nhưng KHÔNG đụng `rrd.enable`** (ghi song song trước — đúng
khuyến nghị "đừng thay RRD trước khi sửa gấp dữ liệu" trong README mục 8).

### 4. Việc thật sự người dùng cần từ bạn: đo hạ tầng thật

Đây là phần mà phiên trước **không thể làm được** vì thiếu phần cứng:

- **Đo thời gian một vòng poll thật** trên thiết bị mạng thật của host này
  (không phải `snmpd` giả lập). README mục "Rào cản 1" ước tính bootstrap
  Laravel ~0,2-0,4s/lần gọi `lnms` — đo lại con số thật ở đây.
- **Bật `queue:work` thật** (`config/queue.php` đã có, mặc định `sync`) và so
  sánh: spawn tiến trình mỗi lần poll (hiện tại) vs worker thường trú.
- **Poll một thiết bị thật ở nhịp ngắn** (10-30s thử nghiệm, không phải toàn
  bộ hệ thống — xem README mục "Phạm vi đã chốt", chỉ `INOCTETS`/`OUTOCTETS`
  trên uplink), quan sát `metric_latest`/`history` có tăng đúng, không gấp đôi.
- **Đối chiếu đồ thị RRD cũ và dữ liệu `history` mới** trên cùng khoảng thời
  gian, cùng thiết bị — hai bên phải khớp nhau (sau khi trừ đi những chỗ RRD
  từng bịa số 0/rate sai mà patch 1 đã sửa).

### 5. Báo lại

Nếu gặp lỗi/hành vi bất ngờ, đọc kỹ code liên quan trước khi sửa (mỗi file đã
sửa đều có comment giải thích "tại sao", không chỉ "cái gì") — đây là quy ước
xuyên suốt toàn bộ việc đã làm, để giữ được. Nếu tìm ra lỗi thật, sửa theo đúng
tinh thần đã có: viết test tái tạo được lỗi trên schema/dữ liệu sạch, không chỉ
sửa rồi bỏ qua.

---

*(Hết phần dán cho phiên cục bộ)*
