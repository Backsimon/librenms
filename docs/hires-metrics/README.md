# LibreNMS độ phân giải cao — thay kho graph RRD bằng mô hình Zabbix

Mục tiêu đặt ra: hạ nhịp lấy mẫu từ 5 phút xuống dưới 10 giây, dùng kiểu lưu trữ
của Zabbix, và chấm dứt tình trạng dữ liệu bị gấp khi poller chạy.

Toàn bộ nội dung dưới đây dựa trên **code thật đã đọc**, và những chỗ có số liệu
đều là **đo thật** trên máy này, không phải ước lượng. Nguồn đối chiếu:

| Nguồn | Commit | Ngày |
|---|---|---|
| `librenms/librenms` | `bb01e356c1e67cb9ada083052236cac36e29d073` | 2026-08-15 |
| `zabbix/zabbix` | `30d91f551350b8b43c3f309ea1666df6320146c4` | 2026-08-14 |

---

## 1. Kết luận ngắn

**Ba vấn đề khác nhau bị gộp làm một.** Tách ra thì mỗi cái có lời giải riêng, và
thứ tự làm rất quan trọng:

| # | Vấn đề | Nằm ở đâu | Độc lập với nhau? |
|---|---|---|---|
| **A** | Dữ liệu bị gấp | Thứ tự ghi trạng thái "mẫu trước" | Sửa được **ngay**, không cần đụng RRD |
| **B** | Nhịp 5 phút | Kiến trúc poller (spawn tiến trình / khoá Redis) | Phải sửa **trước** khi đổi kho |
| **C** | Kho graph RRD | 1.446 file graph gọi thẳng rrdtool | Nặng nhất, làm **sau cùng** |

Điểm quan trọng nhất, và cũng là điều dễ hiểu sai nhất:

> **A không phải do RRD.** Thay RRD bằng Zabbix-style storage mà không sửa A thì
> vẫn gấp dữ liệu y nguyên — chỉ là gấp vào bảng SQL thay vì vào file .rrd.
> Ngược lại, A sửa được ngay hôm nay trên LibreNMS gốc, không cần đổi kho.

Và một ràng buộc phải biết trước khi bắt đầu:

> **Không thể poll mọi thứ ở nhịp 10s.** Đo thật (mục 6): 200 thiết bị × 48 cổng
> ở nhịp 10s sinh **208 GB/ngày** dữ liệu thô chưa nén. Đây không phải bài toán
> chọn database cho đúng — đây là bài toán **chọn cái gì đáng poll nhanh**.
> Zabbix giải bằng nhịp riêng cho từng item, và thiết kế này làm theo.

---

## 2. "Gấp dữ liệu" — truy tới cơ chế thật

Tôi tìm được **ba** cơ chế khả nghi trong code. Đã kiểm bằng số cả ba; chỉ hai
cái là thật, cái thứ ba là tôi suy đoán sai và đã loại.

### Cơ chế 1 — prev bị kéo lùi khi hai poller chồng nhau ✅ THẬT, đây là cái chính

Khoá poll (`LibreNMS/__init__.py:546`):

```python
return self._redis.set(key, owner, ex=int(expiration), nx=non_existing)
```

đặt với `expiration = poller.frequency` (`LibreNMS/queuemanager.py:529`) và
**không bao giờ được gia hạn trong lúc poll đang chạy**. Vòng poll dài hơn
`frequency` ⇒ khoá tự hết hạn ⇒ vòng dispatch kế tiếp thấy thiết bị "rảnh" và
bắn thêm một tiến trình poll **thứ hai** trên cùng thiết bị đó.

LibreNMS tự biết chuyện này xảy ra — nó có hẳn cảnh báo cho nó
(`app/Jobs/PollDevice.php:105`):

```php
if ($measurement->getDuration() > LibrenmsConfig::get('rrd.step')) {
    Eventlog::log('Polling took longer than ... This will cause gaps in graphs.', ...)
```

Ở nhịp 300s chuyện này hiếm. **Ở nhịp 10s nó là mặc định** với bất kỳ thiết bị
nào nhiều cổng.

Khi đã có hai tiến trình, trạng thái "mẫu trước" bị ghi đè **vô điều kiện**
(`includes/polling/ports.inc.php:948-950`):

```php
$port['update']['poll_time'] = $polled;
$port['update']['poll_prev'] = $port['poll_time'];
```

Tiến trình chậm ghi sau sẽ **kéo `poll_time` lùi về mốc cũ hơn**, và vòng poll kế
tiếp tính delta từ mốc đã lùi đó — đếm lại một khoảng đã báo cáo rồi.

**Đo thật** (`reference/rate_processor_test.php`, kịch bản 13). Cổng chạy đều
1.25e8 B/s, lịch ghi xen kẽ mốc `0 → 10.0 → 6.0(muộn) → 20.0`:

```
cổng truyền thật   : 2.5e+9 byte
bản cũ báo cáo     : 3.0e+9 byte  (1.20x)
bản mới báo cáo    : 2.5e+9 byte  (1.00x), bỏ 1 mẫu muộn
phần dư dự đoán    : 5.0e+8 byte (= cửa sổ [6.0,10.0] bị đếm 2 lần)
```

Phần dư **khớp chính xác** cửa sổ chồng lấn — không phải con số xấp xỉ. Cửa sổ
chồng càng dài thì tỉ lệ càng tiến tới 2.0x; 1.20x ở đây là vì chồng 4s trên 20s.

**Cách sửa:** ghi trạng thái bằng compare-and-set đơn điệu — chỉ ghi đè khi mẫu
mới thực sự mới hơn; mẫu muộn thì bỏ cả giá trị lẫn rate.
Xem `reference/LatestValueStore.php` và bảng `metric_latest`.

Đây chính là thứ Zabbix có sẵn miễn phí: value cache của Zabbix server nằm trong
RAM của **một tiến trình duy nhất** ghi mỗi item, nên cuộc đua này không tồn tại.
LibreNMS không có tiến trình thường trú nên phải dựng lại bảo đảm đó trên DB.

### Cơ chế 2 — `max($polled - $poll_time, 1)` ✅ THẬT

`includes/polling/ports.inc.php:589`:

```php
$polled_period = max($polled - $port['poll_time'], 1);
```

Hai poll rơi vào **cùng một giây** (`poll_time` là số nguyên giây) ⇒ hiệu bằng 0
⇒ bị kẹp lên 1 ⇒ rate bị nhân lên đúng bằng số giây của chu kỳ thật.

**Đo thật** (kịch bản 8): chu kỳ thật 10s, `max(...,1)` cho ra **sai 10 lần**.
Ở nhịp 300s thì sai 300 lần. Đây là nguồn của những đỉnh nhọn vô lý mà không ai
giải thích được.

Chu kỳ không hợp lệ phải **bỏ mẫu**, không được đoán.

### Cơ chế 3 — poll chồng nhau tự nó làm sai phép chia ❌ TÔI SUY ĐOÁN SAI

Ban đầu tôi cho rằng hai poll cách nhau 0.3s sẽ thổi rate lên ~33 lần ở nhịp 10s.
Kiểm bằng số thì **sai**:

```
hai mẫu đọc trung thực tại t=1000.0 và t=1000.3, cổng chạy 1.25e8 B/s
-> rate tính được = 1.25e8 B/s = đúng bằng tốc độ thật
```

Chu kỳ ngắn, tự nó, cho ra rate **đúng** — miễn là mốc thời gian trung thực.
Ghi lại đây để người sau không đi lại đường cụt này. Kịch bản 7 trong test giữ
đúng phép đối chứng đó.

Cái *thật sự* cần sàn chu kỳ tối thiểu là **nhiễu lượng tử hoá**: thiết bị làm
tươi counter nội bộ theo nhịp riêng (thường 1–5s). Lấy mẫu cách 0.3s trên counter
tươi mỗi 1s thì delta hoặc bằng 0, hoặc bằng trọn một giây lưu lượng.
**Đo thật** (kịch bản 7b): rate dao động giữa `0` và `4.17e8 B/s` quanh mức thật
`1.25e8` — tức nhảy từ 0 lên 3.3×. Đó là lý do có `minIntervalSec`, và lý do
`metric_item.interval_ms` có ràng buộc `>= 1000`.

### Bảng đối chiếu ba cách xử lý

| Tình huống | LibreNMS hiện tại | Zabbix | Thiết kế này |
|---|---|---|---|
| Chu kỳ = 0 | kẹp lên 1s ⇒ rate sai n lần | FAIL, bỏ mẫu | bỏ mẫu, lý do `clock_not_monotonic` |
| Counter tụt (wrap/reset) | `$oid_rate = '0'` ⇒ **điểm 0 giả** | FAIL, bỏ mẫu | bỏ mẫu, lý do `counter_backwards` |
| Đồng hồ nhảy lùi | không kiểm | FAIL | bỏ mẫu |
| Mẫu muộn của poller chậm | **ghi đè, kéo prev lùi** | không xảy ra (1 writer) | CAS từ chối |
| Chu kỳ jitter | RRD chuẩn hoá về step | chia thời gian thật (ns) | chia thời gian thật (ns) |

Điểm `$oid_rate = '0'` đáng nói riêng: nó tạo ra một điểm **0 giả** trên đồ thị.
Zabbix để khoảng trống, và khoảng trống là sự thật — "không tính được" khác hẳn
"lưu lượng bằng không".

Ngữ nghĩa Zabbix ở trên lấy từ `src/libs/zbxpreproc/item_preproc.c:182-240`:

```c
if (0 == history_ts->sec || history_value->data.dbl > value->data.dbl)
        return FAIL;
...
case ZBX_PREPROC_DELTA_SPEED:
        if (0 <= zbx_timespec_compare(history_ts, ts))
                return FAIL;
        value->data.dbl = (value->data.dbl - history_value->data.dbl) /
                        ((ts->sec - history_ts->sec) +
                                (double)(ts->ns - history_ts->ns) / 1000000000);
```

---

## 3. Vì sao 5 phút → 10 giây không phải là đổi một dòng config

`rrd.step` là một biến config (`LibreNMS/Data/Store/Rrd.php:82`) và có sẵn lệnh
`lnms maintenance:rrd-step` để chuyển đổi file. Nhìn qua tưởng chỉ cần đổi số.
Không phải. Có **năm** rào cản độc lập.

### Rào cản 1 — mỗi lần poll là một tiến trình OS mới

`LibreNMS/queuemanager.py:544`:

```python
exit_code, output = LibreNMS.call_script("lnms", args, output)
```

Mỗi thiết bị, mỗi vòng, là một lần `fork+exec` kèm **bootstrap Laravel đầy đủ**.
Hạ từ 300s xuống 10s là nhân số lần spawn lên **30 lần**.

**Đã có sẵn lối thoát trong repo**: `app/Jobs/PollDevice.php` là một
`ShouldQueue` job, và `app/Console/Commands/DevicePoll.php:81` đã có nhánh
`--dispatch` đẩy job lên hàng đợi Laravel:

```php
if (\config('queue.default') == 'sync') {
    $this->error('Queue driver is sync, work will run in process.');
}
foreach ($devices as $device_id) {
    PollDevice::dispatch($device_id, $modules);
}
```

Nghĩa là kiến trúc worker thường trú đã được dựng một nửa. Đường đi đúng là
**dùng nhánh này**: dispatcher chỉ đẩy job, còn một pool `queue:work` thường trú
tiêu thụ. Bootstrap Laravel trả một lần cho mỗi worker thay vì mỗi lần poll.
Lưu ý repo hiện **không có `config/queue.php`** — phải thêm và cấu hình Redis.

### Rào cản 2 — khoá poll hết hạn giữa chừng

Đã mô tả ở mục 2, cơ chế 1. Ở nhịp 10s phải:
- gia hạn khoá theo nhịp trong lúc poll đang chạy (lease renewal), **và**
- CAS đơn điệu ở tầng dữ liệu làm lưới an toàn cuối.

Chỉ làm một trong hai là chưa đủ: gia hạn khoá có thể lỡ khi worker bị treo, còn
CAS thì không ngăn được lãng phí công poll trùng.

### Rào cản 3 — RRD ghi bằng `N:`, không dùng mốc đo thật

`LibreNMS/Data/Store/Rrd.php:186`:

```php
$data = 'N:' . implode(':', array_map(fn ($v) => is_numeric($v) ? $v : 'U', $data));
```

`N` = "bây giờ", tức thời điểm **rrdtool xử lý lệnh**, không phải thời điểm đo.
Mốc đo thật đã có sẵn trong biến `$polled` (`ports.inc.php:454`) nhưng bị vứt đi.

Trên thiết bị nhiều cổng, các lệnh update chạy trong vòng lặp sau khi walk xong,
nên cổng cuối có thể được ghi muộn hơn `$polled` nhiều giây. Ở step 300 đó là
nhiễu dưới 2%; **ở step 10 mẫu rơi sai ô hoặc bị rrdtool từ chối vì lùi thời
gian**.

### Rào cản 4 — hình học RRA không còn hợp lệ

`LibreNMS/Data/Store/Rrd.php:83-89`, RRA mặc định `RRA:AVERAGE:0.5:1:2016`:

| step | 2016 mẫu thô tương đương |
|---|---|
| 300s (hiện tại) | **7 ngày** |
| 10s | **5,6 giờ** |

Đổi step mà không thiết kế lại toàn bộ tháp RRA thì mất gần hết lịch sử phân giải
cao. Mà `lnms maintenance:rrd-step` chỉ đổi step + heartbeat, **không** đổi hình
học RRA.

### Rào cản 5 — đường ĐỌC hoàn toàn dính chặt vào RRD

Đây là phần nặng nhất và dễ bị đánh giá thấp nhất. Đếm thật:

```
includes/html/graphs/ : 1822 file .php
trong đó gọi thẳng rrdtool/rrd_filename : 1446 file (79%)
```

Và tầng trừu tượng datastore là **chỉ-ghi**. `LibreNMS/Interfaces/Data/` chỉ có
`WriteInterface`, `Datastore`, `DataStorageInterface` — **không có interface đọc
nào**. InfluxDB/Prometheus/Graphite/Kafka trong `LibreNMS/Data/Store/` đều là
đường xuất dữ liệu một chiều; không cái nào vẽ được graph.

Nghĩa là "dùng kho kiểu Zabbix" đòi hỏi **xây một API đọc chưa từng tồn tại**,
rồi chuyển 1.446 file graph sang dùng nó.

### Quy mô ánh xạ metric

```
RrdDefinition::make()  : 357 chỗ gọi
addDataset()           : 2268 lượt

Phân loại 2268 dataset:
  GAUGE     1293   -> lưu thẳng
  DERIVE     606  ┐
  COUNTER    351  │ 961 dataset (42%) đang dựa vào RRD tự tính rate bên trong.
  DDERIVE      3  │ Bỏ RRD thì 961 chỗ này PHẢI có bộ tính rate thay thế.
  DCOUNTER     1  │
  ABSOLUTE     1  ┘
```

Con số 961 này là lý do `RateProcessor` là phần đầu tiên được viết và test, chứ
không phải phần phụ.

---

## 4. Kiến trúc đích

```
                       ┌───────────────────────────────┐
                       │  Dispatcher (đẩy job, không   │
                       │  spawn tiến trình poll)       │
                       └──────────────┬────────────────┘
                                      │ Redis queue
                    ┌─────────────────┴─────────────────┐
                    │  Pool worker THƯỜNG TRÚ           │
                    │  php artisan queue:work           │
                    │  (bootstrap Laravel 1 lần/worker) │
                    └─────────────────┬─────────────────┘
                                      │ Sample(clock, ns, giá trị THÔ)
                    ┌─────────────────▼─────────────────┐
                    │  CounterIngest                    │
                    │   1. metric_latest.putIfNewer()   │ ◄── chặn gấp dữ liệu
                    │      CAS đơn điệu, nguyên tử      │
                    │   2. RateProcessor.speed()        │ ◄── chia thời gian THẬT
                    │      bỏ mẫu thay vì đoán          │
                    └─────────────────┬─────────────────┘
                                      │ ghi theo lô
        ┌─────────────────────────────▼─────────────────────────────┐
        │  history / history_uint   (thô, phân vùng theo ngày)      │
        └───────────────┬───────────────────────────────────────────┘
                        │ roll-up
        ┌───────────────▼──────────┐   ┌──────────────────────────┐
        │  trend_5m  (~90 ngày)    │──►│  trend_1h  (~2 năm)      │
        └───────────────┬──────────┘   └───────────┬──────────────┘
                        │                          │
        ┌───────────────▼──────────────────────────▼──────────────┐
        │  API ĐỌC — phần chưa tồn tại trong LibreNMS             │
        │  chọn tầng theo độ rộng cửa sổ, trả JSON cho frontend   │
        └─────────────────────────────────────────────────────────┘
```

### Chọn tầng theo cửa sổ

Ở nhịp 10s, hai tầng của Zabbix (thô + 1 giờ) để lại một hố. Đo bằng số điểm:

| Cửa sổ | Mẫu thô 10s | trend_5m | trend_1h | Nên đọc tầng nào |
|---|---:|---:|---:|---|
| 1 giờ | 360 | 12 | 1 | **thô** |
| 6 giờ | 2.160 | 72 | 6 | **thô** |
| 24 giờ | 8.640 | 288 | 24 | **trend_5m** |
| 7 ngày | 60.480 | 2.016 | 168 | **trend_5m** |
| 90 ngày | — | 25.920 | 2.160 | **trend_1h** |
| 1 năm | — | — | 8.760 | **trend_1h** |

Một đồ thị rộng khoảng 1.000 px. Cột nào gần 1.000–2.000 điểm là tầng đúng.
Zabbix chỉ có 2 tầng vì item mặc định nhịp 1 phút; ở nhịp 10s cần tầng 5 phút,
nếu không thì cửa sổ 7 ngày phải nhảy thẳng xuống 168 điểm và mất sạch mọi biến
động dưới một giờ.

---

## 5. Schema

Đầy đủ ở `schema/01_metrics.sql`. **Đã chạy thật trên PostgreSQL 16.13** trong
phiên này — không phải DDL viết ra rồi để đó.

Ánh xạ từ Zabbix (`create/src/schema.tmpl`):

| Zabbix | Ở đây | Khác biệt |
|---|---|---|
| `history` (itemid, clock, ns) | `history` | giống hệt |
| `history_uint` | `history_uint` | giống hệt |
| `trends` (gộp theo giờ) | `trend_1h` | giống, nhưng **thêm** `trend_5m` |
| `items` | `metric_item` | thu gọn còn phần cần cho metric |
| value cache (RAM) | `metric_latest` (đĩa) | bắt buộc — LibreNMS không có tiến trình thường trú |

### Kết quả kiểm chứng trên PostgreSQL 16.13

**CAS `putIfNewer` — 8 ca tuần tự, tất cả đúng:**

```
1. mẫu đầu tiên            -> written=1, prev NULL
2. mẫu mới hơn             -> written=1, prev=(1000,0,100)
3. mẫu MUỘN (clock cũ hơn) -> written=0, KHÔNG ghi
4. trạng thái sau từ chối  -> vẫn (1010,0,200)  ✓ không bị hỏng
5. cùng clock, ns lớn hơn  -> chấp nhận
6. cùng clock, ns nhỏ hơn  -> từ chối
7. mẫu y hệt (replay)      -> từ chối, không ghi đè
```

**CAS dưới tranh chấp THẬT — hai tiến trình psql song song:**

```
A: BEGIN, ghi mẫu clock=2000, giữ transaction mở 2s
B: (0.4s sau) ghi mẫu clock=1995 — mẫu CŨ hơn

Kết quả B: Time: 1593.885 ms   <- bị CHẶN chờ khoá hàng của A, tuần tự hoá thật
           written=0, prev_clock=2000
Trạng thái cuối: (2000, 0, 5000)   <- giá trị 9999 của B không bao giờ lọt vào
```

**Phân vùng và housekeeper:**

```
Nạp 3 ngày nhịp 10s -> 8640 mẫu/partition-ngày   (= 86400/10, đúng)
Gửi lại y hệt lô đó -> tổng không đổi (25921)    <- PK chống ghi trùng
Truy vấn 1 ngày     -> EXPLAIN chỉ chạm ĐÚNG 1 partition (pruning hoạt động)
Roll-up 5 phút      -> 288 khung/ngày, num=30 mỗi khung (= 300/10, đúng)
Housekeeper         -> DROP đúng 1 partition, còn 17281 mẫu
```

**Một cái bẫy bắt được khi chạy thật, phải xử lý trong bộ ghi:**

```
Chèn lô 3 mẫu, trong đó 1 mẫu lệch ra ngoài mọi partition:
  ERROR: no partition of relation "history" found for row
  -> số mẫu vào được: 0        <- HỎNG CẢ LÔ, không phải bỏ 1 mẫu
```

Ở nhịp 10s một mẫu lệch đồng hồ giết cả lô ghi. Bắt buộc phải có **DEFAULT
partition** làm lưới an toàn (đã kiểm: mẫu lệch rơi vào `history_default`, hai
mẫu còn lại vào đúng partition), **và** bộ ghi phải gọi `metric_ensure_partition()`
cho cửa sổ hiện tại + kế tiếp trước mỗi lần flush.

---

## 6. Chi phí lưu trữ — đo thật, và nó quyết định phạm vi dự án

Đo trên PostgreSQL 16.13, dữ liệu thật đã nạp, **không nén**:

| Biến thể | byte/mẫu | Ghi chú |
|---|---:|---|
| PK btree `(item_id, clock, ns)` | **167** | chống ghi trùng, khớp Zabbix |
| Chỉ BRIN trên `clock` | **64** | rẻ hơn 2,6× nhưng **mất** chống ghi trùng |

Payload lý thuyết chỉ 24 byte; phần còn lại là tuple header 24 byte của
PostgreSQL, page overhead và index. Đây là lý do con số thực tế cao hơn nhiều so
với ước lượng "trên giấy".

> Về BRIN: tôi đo được kích thước nhỏ hơn 2,6×, nhưng **không** chứng minh được
> lợi ích quét chỉ mục — ở cỡ dữ liệu test (1 MB) planner chọn Seq Scan nên BRIN
> chưa được dùng tới. Đừng trích con số này như bằng chứng BRIN nhanh hơn.

### Quy mô dữ liệu theo nhịp (167 byte/mẫu, 15 dataset/cổng)

| Quy mô | Nhịp 300s | Nhịp 60s | **Nhịp 10s** |
|---|---:|---:|---:|
| 50 thiết bị × 24 cổng | 0,9 GB/ngày | 4,3 GB/ngày | **26 GB/ngày** |
| 200 thiết bị × 48 cổng | 6,9 GB/ngày | 34,6 GB/ngày | **208 GB/ngày** |
| 1000 thiết bị × 48 cổng | 34,6 GB/ngày | 173 GB/ngày | **1.039 GB/ngày** |

**Đây là con số quyết định toàn bộ phạm vi dự án.**

Poll toàn bộ ở nhịp 10s là không khả thi ở bất kỳ quy mô nào ngoài phòng lab.
Kể cả nén 10× bằng TimescaleDB, 200 thiết bị vẫn là ~21 GB/ngày *chỉ riêng phần
thô*, và chi phí CPU cho 14.400 mẫu/giây không biến mất khi nén.

Lời giải đúng là cái Zabbix đã làm: **nhịp riêng cho từng item**. Trong schema
này là `metric_item.interval_ms`. Cách dùng thực tế:

- **10s** — chỉ những item thật sự cần độ nhạy: uplink, cổng core, sensor nhiệt
  của thiết bị đang nghi ngờ. Vài chục tới vài trăm item, không phải vài chục nghìn.
- **60s** — cổng access, CPU, RAM.
- **300s** — phần còn lại, giữ nguyên như hiện tại.

Chọn 200 item chạy 10s trong tổng số 144.000 series thì phần thô của nhóm nhanh
chỉ tốn ~0,3 GB/ngày. Hoàn toàn nằm trong tầm.

### Phạm vi đã chốt: mục tiêu là BIẾN ĐỘNG LƯU LƯỢNG

Người dùng đã xác nhận mục tiêu là thấy được biến động lưu lượng trong vòng 10
giây, không phải phát hiện mất kết nối. Nghĩa là cần toàn bộ đường ống trong tài
liệu này — nhưng phạm vi thu hẹp đi rất nhiều so với con số 208 GB/ngày ở trên.

Biến động lưu lượng chỉ cần **`INOCTETS` + `OUTOCTETS`**, không cần cả 15 dataset
của cổng. Tính lại với cùng 167 byte/mẫu đo thật:

| Dataset ở nhịp 10s | Tất cả cổng | 4 uplink/thiết bị | 2 uplink/thiết bị |
|---|---:|---:|---:|
| Cả 15 dataset | 207,8 GB/ngày | 17,3 GB/ngày | 8,7 GB/ngày |
| **Chỉ INOCTETS+OUTOCTETS** | **27,7 GB/ngày** | **2,3 GB/ngày** | **1,2 GB/ngày** |
| + discards/errors (6 ds) | 83,1 GB/ngày | 6,9 GB/ngày | 3,5 GB/ngày |

*(200 thiết bị × 48 cổng làm cơ sở)*

Cấu hình khuyến nghị cho mục tiêu này:

- **10s** — `INOCTETS`/`OUTOCTETS` trên uplink và cổng core. 2,3 GB/ngày, không
  cần nén cũng chạy được.
- **60s** — cùng hai dataset đó trên toàn bộ cổng access.
- **300s** — 13 dataset còn lại (errors, discards, multicast…), giữ nguyên như
  hiện tại. Chúng không phải là thứ ta muốn nhìn ở độ phân giải 10 giây.

Đây là lý do `metric_item` tách tới cấp **dataset** chứ không dừng ở cấp cổng:
phải đặt được nhịp khác nhau cho `INOCTETS` và `INMULTICASTPKTS` của cùng một
cổng, nếu không thì 13 dataset không ai cần sẽ kéo theo 87% khối lượng.

### Ghi chú: nếu sau này cần thêm phát hiện mất kết nối nhanh

Không nằm trong phạm vi hiện tại, nhưng đáng biết: nếu về sau cần phát hiện mất
kết nối dưới 10 giây thì **đừng** dùng đường ống này. LibreNMS đã có một đường
nhanh riêng — `ping = PollerConfig(1, 60)` (`LibreNMS/service.py:91`) chạy
`device:ping fast` gộp **một tiến trình fping cho cả nhóm** thay vì một tiến
trình mỗi thiết bị (`LibreNMS/queuemanager.py:401-419`). Hạ riêng đường đó xuống
5–10s rẻ hơn nhiều bậc và không đụng gì tới RRD của cổng.

---

## 7. Lộ trình

Xếp theo tỉ lệ giá trị/rủi ro. Mỗi giai đoạn tự nó có ích, không phải chờ tới
cuối mới thấy kết quả.

### Giai đoạn 1 — Sửa gấp dữ liệu trên LibreNMS gốc ✅ ĐÃ VIẾT XONG

Không cần DB mới, không đổi kho, không đụng 1.446 file graph.

Patch: **`phase1-anti-double-count.patch`** — 150 dòng thêm, 15 dòng bỏ, trên 2
file. **Đã kiểm `git apply` sạch lên đúng commit `bb01e35` gốc**, và cả hai file
qua được `php -l` / `py_compile` sau khi áp.

| # | Sửa gì | Ở đâu |
|---|---|---|
| 1 | Bỏ `max($polled - $poll_time, 1)`; chu kỳ không đáng tin ⇒ `null` | `ports.inc.php:589` |
| 2 | Counter tụt ⇒ `null` (thành `'U'` trong rrd = khoảng trống), thôi ghi `'0'` giả | `ports.inc.php:813` |
| 3 | `null` lan truyền tới datastore, không bị `round(null*8)` biến thành `0` | `ports.inc.php:828,836` |
| 4 | **CAS đơn điệu** khi ghi `poll_time` — chỗ chặn gấp dữ liệu | `ports.inc.php:1000,1053` |
| 5 | Gia hạn khoá poll trong lúc poll chạy | `queuemanager.py:528` |
| 6 | Sửa ternary bị đảo làm hỏng `poll_period` | `ports.inc.php:551` |

Mục 6 là một lỗi **tìm được trong lúc làm, không nằm trong yêu cầu ban đầu**:

```php
'poll_period' => $max_poll_time_prev ? null : ($polled - $max_poll_time_prev),
```

Điều kiện ngược: **có** poll trước ⇒ ghi `NULL`; **chưa** có ⇒ ghi `$polled - null`
= nguyên epoch (~1,79e9). Hậu quả thật, không phải lý thuyết:
`PortsController.php:170,171,233,234` chia `ifInErrors_delta / poll_period` và
guard trên nó, nên mọi cổng đi qua đường cập nhật hàng loạt đều có
`poll_period = NULL` ⇒ **cột tốc độ lỗi trong bảng ports trống rỗng**.

**Kiểm chứng — `reference/ports_patch_test.php`, 25/25 pass:**

Test trích nguyên văn các biểu thức trước/sau khi vá và chạy trên dữ liệu dựng
sẵn, so hai bên trên cùng đầu vào.

```
B. Sai số do kẹp chu kỳ (chính là các đỉnh nhọn trên đồ thị)
     nhịp  10s -> bản cũ báo 1.25e+9 B/s thay vì 1.25e+8 B/s (sai  10 lần)
     nhịp  60s -> bản cũ báo 7.5e+9  B/s thay vì 1.25e+8 B/s (sai  60 lần)
     nhịp 300s -> bản cũ báo 3.75e+10 B/s thay vì 1.25e+8 B/s (sai 300 lần)

E. poll_period
     bản cũ: poll_period=NULL -> UI hiện '(trống)'
     bản mới: poll_period=60  -> UI hiện '2'

F. CAS trên poll_time
     thật 2.5e+9 B | không CAS 3.0e+9 B (1.20x) | có CAS 2.5e+9 B (1.00x)
```

**Gia hạn khoá — đã chạy thật vòng lặp renewal:**

```
lease = 2.0s, poll chạy 3.2s (dài hơn lease)
số lần gia hạn: 3, tại t = [1.0, 2.0, 3.0]
=> lock được giữ sống qua hạn lease, không có poller thứ hai nào được bắn
```

Renewal chạy ở **nửa lease** để một nhịp lỡ không làm mất khoá, và luồng renewal
là `daemon` — nếu tiến trình chết thì lease vẫn tự hết hạn. Nó **kéo dài** khoá
chứ không ghim vĩnh viễn.

**Cách áp dụng:**

```bash
cd /đường/dẫn/librenms
git apply --check docs/.../phase1-anti-double-count.patch   # thử trước
git apply         docs/.../phase1-anti-double-count.patch
systemctl restart librenms.service                          # nạp lại dispatcher
```

⚠️ Sau khi vá, đồ thị sẽ **xuất hiện khoảng trống** ở những chỗ trước đây là số
0 hoặc đỉnh nhọn. Đó là dấu hiệu patch đang chạy đúng, không phải hỏng thêm —
những chỗ đó vốn dĩ chưa bao giờ có số đo thật.

⚠️ Chưa chạy trong LibreNMS thật: máy này không có MySQL/SNMP/rrdtool. Đã kiểm
được cú pháp, việc áp patch, và logic từng biểu thức; **chưa** kiểm được đường đi
end-to-end. Nên chạy trên một thiết bị trước, đối chiếu đồ thị vài giờ, rồi mới
mở rộng.

### Giai đoạn 2 — Mốc thời gian + kho TSDB ✅ ĐÃ VIẾT XONG

Patch: **`phase2-tsdb-store.patch`** — xếp chồng lên `phase1-anti-double-count.patch`.
17 file, +887/−26. **Đã kiểm cả hai patch áp sạch liên tiếp lên `bb01e35` gốc**,
mọi file qua `php -l` / `py_compile` sau khi áp.

**a) Mốc thời gian trong `WriteInterface` — sửa cả 5 backend cùng lúc**

```php
public function write(..., ?Timestamp $timestamp = null): void;
```

`LibreNMS/Data/Metrics/Timestamp.php` (mới) mang giây + nano. `Datastore::write()`
giải "bây giờ" **một lần** rồi phát cho mọi store — trước đây ghi cùng một mẫu
vào RRD + InfluxDB + Graphite sinh ra **ba mốc thời gian khác nhau**, càng lệch
khi bật càng nhiều store.

| Backend | Trước | Sau |
|---|---|---|
| RRD | `'N:'` | mốc đo thật (`forRrd()`, rrdtool chỉ nhận giây nguyên) |
| InfluxDB v1 | `floor(microtime(true))` ở lúc flush lô | mốc đo của từng điểm |
| InfluxDB v2 | `microtime(true)` (float, precision S) | `->sec` của mốc đo |
| Graphite | `Carbon::now()` | mốc đo |
| OpenTSDB | `Carbon::now()` (ghi đè chính tham số cùng tên) | mốc đo |
| Prometheus | không gửi | **vẫn không** — đã ghi chú rõ lý do trong code |

`includes/polling/ports.inc.php` giờ truyền `Timestamp::fromUnix($polled)` —
biến đã có sẵn từ 2019, chỉ là chưa từng có đường đi tới datastore.

Hàng trăm chỗ gọi `put()` cũ **không phải sửa**: thiếu tham số thì hành vi y hệt
trước. Chỗ nào không với tới tham số có thể truyền qua tag `rrd_timestamp`.

**b) `LibreNMS/Data/Store/Tsdb.php` — kho mới**

Đăng ký vào `$stores` (`DatastoreServiceProvider.php:45`), bật bằng
`tsdb.enable`. Kết nối riêng `tsdb` trong `config/database.php` — tách khỏi DB
LibreNMS có chủ đích: tải ghi metric cao hơn tải ghi inventory nhiều bậc, và
tách ra thì chuyển kho metric sang máy khác (hoặc gắn TimescaleDB) không đụng
schema chính.

Gauge hay counter lấy từ `RrdDefinition` — nơi duy nhất ghi nhận điều đó (đã
thêm `getDatasetTypes()`). Counter đi qua CAS đơn điệu rồi mới tính rate; gauge
ghi thẳng.

**c) `config/queue.php` — file này CHƯA TỪNG TỒN TẠI**

`DevicePoll.php:88` đã đọc `config('queue.default')` và `PollDevice` đã là
`ShouldQueue` — hạ tầng worker được dựng một nửa nhưng không có gì để cấu hình.
Mặc định để `sync` **có chủ đích**: giữ nguyên hành vi hiện tại cho ai áp patch
mà chưa đặt `QUEUE_CONNECTION`, thay vì âm thầm đẩy polling vào một hàng đợi
không có worker nào chạy.

⚠️ `retry_after` phải LỚN HƠN vòng poll chậm nhất. Nếu poll sống lâu hơn nó,
hàng đợi giao lại việc cho worker thứ hai — đúng tình huống hai poller chồng
nhau gây gấp dữ liệu. CAS là lưới an toàn, không phải cách phòng.

**d) `lnms tsdb:maintain` — roll-up + housekeeper**

`history` → `trend_5m` → `trend_1h`. Tầng 1h dựng từ tầng 5m bằng **trung bình
có trọng số theo `num`**. Xoá bằng `DROP PARTITION`, không `DELETE`.

**e) `schema/02_grafana_views.sql` — lớp đọc**

Grafana nói SQL trực tiếp, không cần plugin. Ba view theo ba tầng, cộng
`metric_auto(from, to, items)` tự chọn tầng theo độ rộng cửa sổ (ranh giới 6 giờ
và 30 ngày, suy từ bảng ở mục 4).

Tầng gộp trả **cả `value_min`/`value_avg`/`value_max`**, không chỉ avg: một cổng
chạm trần 1 giây mỗi 5 phút trông hoàn toàn nhàn rỗi nếu chỉ vẽ avg — mà đỉnh
mới là thứ cần tìm khi xem biến động lưu lượng.

**Kiểm chứng — 5 bộ test, 87/87 pass:**

| Test | Kết quả | Chạy trên |
|---|---|---|
| `rate_processor_test.php` | 26/26 | PHP 8.4.19 |
| `ports_patch_test.php` | 25/25 | PHP 8.4.19 |
| `tsdb_sql_test.php` | 14/14 | **PostgreSQL 16.13 thật** |
| `tsdb_rollup_test.php` | 10/10 | **PostgreSQL 16.13 thật** |
| `grafana_views_test.php` | 12/12 | **PostgreSQL 16.13 thật** |

`tsdb_sql_test.php` **trích SQL trực tiếp từ `Tsdb.php`** thay vì chép tay — sửa
code mà quên sửa test thì test hỏng, đúng như mong muốn.

Số đo thật rút ra:

```
ghi lô 500 điểm : 5.6 ms  = 89.047 điểm/giây
```

Đối chiếu: kịch bản 200 thiết bị × 48 cổng ở nhịp 10s cần 14.400 mẫu/giây — tức
đường ghi còn dư ~6 lần.

```
Gấp dữ liệu, chạy qua CAS thật trên PostgreSQL:
  thật 2.5e+9 B | báo cáo 2.5e+9 B (1.00x) | từ chối 1 mẫu muộn

Roll-up hai tầng, 1 giờ nhịp 10s:
  trend_5m  : 12 khung, num=30 mỗi khung
  trend_1h  : num=360, avg=129.500000000  (khớp avg tính thẳng từ mẫu thô)

Vì sao cột `num` bắt buộc (khung 30 mẫu×10 và 3 mẫu×100):
  có trọng số = 18.181818  <- đúng
  KHÔNG trọng số = 55.000000  <- sai gấp 3
```

**Hai lỗi tôi mắc trong lúc làm, ghi lại để không ai lặp:**

1. `GROUP BY item_id, (clock / ?) * ?` **không chạy**. PostgreSQL so khớp biểu
   thức `GROUP BY` theo cú pháp, mà `$1` khác `$5` dù bind cùng giá trị → lỗi
   *"column clock must appear in the GROUP BY clause"*. Dùng `GROUP BY 1, 2`.
2. Mốc roll-up **phải chia hết** cho độ rộng khung. `1700000000 % 300 = 200`, nên
   bản test đầu của tôi cắt đôi khung ở hai đầu, ra 13 khung không đều thay vì 12
   — và tôi suýt tưởng SQL sai. Trong `TsdbMaintain` thì `$cutoff` luôn căn chỉnh
   bằng `intdiv(time(), $bucket) * $bucket`, nên code không dính; chỉ test dính.

### Giai đoạn 3 — Poller thường trú

1. Thêm `config/queue.php`, driver Redis.
2. Chuyển dispatcher sang dùng nhánh `--dispatch` đã có sẵn.
3. Chạy pool `queue:work`, một hàng đợi riêng cho nhóm item nhanh.
4. Đo thật thời gian một vòng poll trước/sau. **Không suy đoán** — con số này
   quyết định nhịp nhỏ nhất thực sự đạt được.

Ở đây mới biết được nhịp 10s có khả thi trên hạ tầng cụ thể hay không.

### Giai đoạn 3 — Kho metric song song *(ghi hai nơi)*

1. Dựng schema (`schema/01_metrics.sql`).
2. Thêm datastore mới vào mảng `$stores` của `Datastore` — nó vốn đã hỗ trợ
   nhiều store ghi song song, không cần sửa chỗ gọi nào.
3. Ghi **cả** RRD lẫn kho mới một thời gian, đối chiếu hai bên.
4. Chỉ chuyển nhóm item nhanh sang nhịp 10s, phần còn lại giữ nguyên.

Ghi song song là chỗ để chứng minh kho mới đúng trước khi phụ thuộc vào nó.

### Giai đoạn 4 — API đọc và đường graph

Phần nặng nhất. Làm theo lát cắt, không làm một lần:

1. Định nghĩa interface đọc (`ReadInterface`) — thứ đang thiếu hoàn toàn.
2. Endpoint trả JSON, tự chọn tầng theo bảng ở mục 4.
3. Chuyển **một** họ graph trước (`ports` là ứng viên tốt: dùng nhiều nhất, và
   là chỗ vấn đề gấp dữ liệu lộ rõ nhất).
4. Giữ RRD làm đường dự phòng cho các họ graph chưa chuyển.

Đừng đặt mục tiêu chuyển hết 1.446 file. Chuyển những graph thực sự cần độ phân
giải cao, phần còn lại cứ để RRD phục vụ — hai kho sống song song được.

---

## 7b. "Bỏ hẳn RRD được không?"

Được, về mặt kỹ thuật. Nhưng chi phí **không nằm ở chỗ dễ tưởng**, và con số
"1.446 file graph" tôi đưa ra ở mục 3 dễ gây hiểu lầm theo cả hai hướng. Đo lại
cho chính xác.

### Bề mặt thật nhỏ hơn nhiều so với 1.446

```
file trong includes/html/graphs chạm RRD : 1466
  trong đó chỉ ỦY QUYỀN cho template generic_* : 1254  (85,5%)
  tự viết $rrd_options                         :  212  (14,5%)
template generic_* dùng chung                  :   15
```

Phần lớn 1.254 file kia chỉ đặt vài biến rồi `include` một trong 15 template.
Tức bề mặt viết lại là **15 + 212**, không phải 1.466.

### Nhưng vấn đề thật không phải số file — mà là rrdtool ĐANG LÀ BỘ VẼ

Đọc `LibreNMS/Util/Graph.php:95-210`, đường đi của một đồ thị là:

```
Graph::get($vars)
  └─ getRrdOptions()  -> include template, template ĐỔ ĐẦY mảng $rrd_options
  └─ Rrd::graph($rrd_options)  -> trả về BYTES CỦA MỘT TẤM ẢNH
```

Template không nói "lấy dữ liệu nào". Nó sinh ra **ngôn ngữ đồ hoạ của rrdtool**.
Đếm thật trong `includes/html/graphs`:

| Lệnh | Số lần | rrdtool đang làm gì cho ta |
|---|---:|---|
| `GPRINT` | 1077 | tính min/avg/max/last **và định dạng số** vào chú giải |
| `CDEF` | 409 | máy tính RPN trên chuỗi thời gian |
| `DEF` | 308 | đọc + hợp nhất (consolidate) từ file |
| `COMMENT` | 278 | bố cục chú giải |
| `AREA`/`LINE1`/`LINE2`/`STACK` | 321 | vẽ raster |
| `VDEF` | 126 | rút một số vô hướng từ chuỗi |
| `HRULE`/`SHIFT`/`TICK` | 58 | đường ngưỡng, dịch thời gian |

Nên "bỏ RRD" là thay **bốn** thứ cùng lúc, không phải một: kho dữ liệu, bộ hợp
nhất, bộ tính RPN, và bộ vẽ ảnh. Đây là lý do việc này lớn — không phải vì 1.466
file.

Tin tốt: tập RPN thực sự dùng rất hẹp. Trong 412 `CDEF` chỉ thấy 8 toán tử
(`IF` 16, `UN` 10, `UNKN` 5, `COUNT` 4, `EQ` 3, `MAX` 2, `LT` 2, `ADDNAN` 1),
phần còn lại là số học thường. Không cần dựng lại cả ngôn ngữ RPN của rrdtool.

### Phần NGOÀI graph gần như không dính RRD

Đây là tin tốt lớn nhất, và tôi đã kiểm vì nó dễ bị giả định sai:

- **Cảnh báo chạy hoàn toàn trên SQL.** Toàn bộ `LibreNMS/Alert/` chỉ có **một**
  chỗ chạm RRD: `RunAlerts.php:134` đọc `icmp-perf` để lấy lần ping cuối. Alert
  rule đọc các cột `*_rate` trong bảng `ports`, không đọc file .rrd. Nghĩa là
  **bỏ RRD không đụng gì tới cảnh báo** — thay đúng một dòng đó là xong.
- Còn lại là việc vặt: `PortTune`, `DeviceObserver` (đổi tên file khi đổi tên
  thiết bị), `Version`, và mấy lớp validation (`CheckRrdStep`, `CheckRrdVersion`,
  `RrdCheck`) — những thứ này *biến mất* cùng RRD chứ không phải chuyển đổi.

### Hai con đường

**Đường A — viết lại bộ thông dịch ngôn ngữ rrdtool trên kho mới.**
Giữ nguyên 1.254 template. Phải tự viết: bộ tính RPN, bộ hợp nhất, **và bộ vẽ
raster**. `GPRINT` 1.077 lần nghĩa là phải khớp *chính xác* cách rrdtool định
dạng số, nếu không mọi chú giải trông khác đi. Đồ thị vẫn là ảnh tĩnh.

**Đường B — server trả JSON, trình duyệt vẽ.**
1.254 template không được "chuyển đổi" mà được **thay thế** bằng truy vấn + cấu
hình biểu đồ. Khối lượng thật: 15 bộ vẽ generic + ~212 ca đặc biệt.

**Khuyến nghị: Đường B — và đây không chỉ vì rẻ hơn.** Với dữ liệu 10 giây, ảnh
tĩnh do server vẽ là định dạng sai: muốn phóng to một đoạn 2 phút thì phải gọi
server vẽ lại cả tấm ảnh. Đúng thứ bạn cần nhìn ở nhịp 10s — phóng/kéo vào một
đợt biến động — là thứ mà `rrdtool graph` không làm được.

### Nhưng: đừng bỏ RRD để đạt mục tiêu hiện tại

Hai kho **sống song song được vô thời hạn**. `Datastore` (`Datastore.php:76`) vốn
đã nhận một MẢNG store và ghi ra mọi store trong đó — thêm kho mới không cần sửa
một chỗ gọi `put()` nào.

Nên đường đi hợp lý là:

- Nhóm 10s (INOCTETS/OUTOCTETS trên uplink) → kho mới + đồ thị tương tác mới.
- ~1.250 loại đồ thị còn lại → RRD phục vụ tiếp ở nhịp 300s, không ai đụng vào.

Bỏ RRD lúc này đổi được: bớt một phụ thuộc, và bớt dung lượng file .rrd. Đổi lại:
1.254 định nghĩa đồ thị phải làm lại **trước khi thấy lợi ích nào**. Không đáng.

### Một thứ không mang theo được: lịch sử

Điều này phải nói trước. File .rrd đang chứa nhiều năm lịch sử ở nhịp 300s. Kho
mới bắt đầu từ con số không. Muốn giữ thì phải `rrdtool dump` từng file rồi nạp
vào bảng `history`/`trend_1h` — làm được, nhưng là một dự án riêng, và đây chính
là lý do mạnh nhất để RRD ở lại thêm một thời gian dài dù có làm gì đi nữa.

### Danh sách nếu vẫn quyết bỏ hẳn

| Việc | Khối lượng |
|---|---|
| 15 template `generic_*` | bắt buộc |
| 212 file tự viết `$rrd_options` | bắt buộc |
| 1.254 file ủy quyền | phần lớn chỉ sửa cơ học theo template mới |
| `RunAlerts.php:134` (ping cuối) | 1 dòng |
| `PortTune`, `DeviceObserver`, `Version` | việc vặt |
| `CheckRrdStep`, `CheckRrdVersion`, `RrdCheck`, `MaintenanceRrdStep` | xoá đi |
| `Rrd::tune()` trong polling cổng | xoá đi |
| Di trú lịch sử | **dự án riêng** |

## 7c. Grafana là frontend — điều này đổi khá nhiều thứ

Yêu cầu bổ sung: Grafana làm giao diện đồ thị, và RRD không hợp với Grafana.
Điều này đúng, và nó **thay đổi khuyến nghị ở mục 7b** theo hướng có lợi.

### Grafana xoá bỏ hạng mục đắt nhất

Toàn bộ lo ngại "1.254 template đồ thị" ở mục 7b là về việc **dựng lại bộ vẽ**.
Nếu Grafana là bộ vẽ thì hạng mục đó **biến mất** — không port template nào cả,
chỉ dựng dashboard. Đường B ở mục 7b (server trả JSON, tự vẽ biểu đồ tương tác)
trở thành thừa: Grafana đã làm đúng việc đó, tốt hơn, và miễn phí.

Tài liệu chính chủ cũng xác nhận đây là hướng được hỗ trợ
(`doc/Extensions/Metric-Storage.md`):

> "LibreNMS cannot draw graphs from these backends. Use a tool such as Grafana
> for those graphs."

### NHƯNG: đường Grafana có sẵn hiện KHÔNG dùng được ở nhịp 10s

LibreNMS đã có sẵn 5 backend xuất dữ liệu, tất cả đều tương thích Grafana. Nhưng
đọc code từng cái thì **cả năm đều đóng dấu thời gian LÚC GHI, độ phân giải giây**:

| Backend | Mốc thời gian lấy từ đâu | File |
|---|---|---|
| RRD | `'N:'` — rrdtool tự lấy "bây giờ" | `Rrd.php:186` |
| InfluxDB v1 | `(int) floor(microtime(true))` | `InfluxDB.php:127` |
| InfluxDB v2 | `microtime(true)`, client đặt `precision => S` | `InfluxDBv2.php:169` |
| Graphite | `Carbon::now()->timestamp` | `Graphite.php:84` |
| Prometheus | **không gửi mốc nào cả** | `Prometheus.php:95` |

Comment nguyên văn trong `InfluxDBv2.php:169` nói lên khá nhiều:

```php
->time(microtime(true)); // Assuming you want to use the current time
```

**Prometheus là ca tệ nhất và không cứu được.** Nó đẩy vào Pushgateway
(`$url/metrics/job/$job/instance/`), và Pushgateway theo thiết kế:

> "the Pushgateway rejects any pushes with timestamps"
> "The Pushgateway is explicitly not an aggregator or distributed counter but
> rather a metrics cache."
> — README chính chủ của `prometheus/pushgateway`

Nghĩa là: mốc thời gian = lúc Prometheus **scrape**, không phải lúc đo; và
Pushgateway chỉ giữ **giá trị đẩy gần nhất** cho mỗi grouping key. Poll 10s mà
Prometheus scrape 60s ⇒ **mất 5 trên 6 mẫu**, im lặng. Đây không phải lỗi cấu
hình, đây là bản chất của Pushgateway. Với mục tiêu 10s, gạch Prometheus khỏi
danh sách.

Thêm một điều Grafana user cần biết: bộ lọc `rrd_def` chỉ nằm **bên trong**
`Rrd::write()` (`Rrd.php:131`). Các backend khác nhận **toàn bộ** `$fields`, kể
cả `ifInBits_rate` đã tính sẵn — tức là hiện tại dashboard Grafana đang tiêu thụ
đúng con số dính lỗi `max(...,1)`. Patch Giai đoạn 1 sửa luôn chỗ đó.

### Gốc rễ: interface ghi không có chỗ cho mốc thời gian

Cả năm backend hỏng giống nhau vì **một** nguyên nhân duy nhất
(`LibreNMS/Interfaces/Data/WriteInterface.php`):

```php
public function write(string $measurement, array $fields, array $tags = [], array $meta = []): void;
```

Không có tham số thời gian. Backend nào cũng buộc phải tự bịa một cái lúc ghi.
Trong khi mốc đo THẬT đã có sẵn trong biến `$polled` ở `ports.inc.php:454` — nó
chỉ đơn giản là không có đường nào để đi tới datastore.

**Đây là thay đổi có đòn bẩy cao nhất trong toàn bộ tài liệu này.** Thêm mốc thời
gian vào `WriteInterface` sửa cùng lúc: RRD, InfluxDB v1, InfluxDB v2, Graphite,
OpenTSDB — *và* mở đường cho kho mới. Nó nhỏ hơn nhiều so với mọi hạng mục khác ở
đây, và không có nó thì không backend nào đạt được nhịp 10s trung thực.

### Kế hoạch sửa lại cho Grafana

| Cũ (mục 7) | Mới, khi có Grafana |
|---|---|
| GĐ 4: dựng API đọc + chuyển 1.446 đồ thị | **Bỏ.** Grafana là bộ vẽ. |
| — | **Mới:** thêm mốc thời gian vào `WriteInterface` |
| — | **Mới:** dựng dashboard Grafana cho nhóm nhanh |

Thứ tự tôi khuyên, và tôi cố ý xếp thiết kế của chính mình xuống sau:

1. **Giai đoạn 1** (đã xong) — sửa gấp dữ liệu. Có lợi ngay cả với Grafana hiện tại.
2. **Thêm mốc thời gian vào `WriteInterface`.** Nhỏ, và là điều kiện cần cho mọi
   thứ phía sau.
3. **Giai đoạn 2** — poller thường trú. Đây là chỗ biết được nhịp 10s có đạt được
   trên hạ tầng thật không. **Đo trước khi xây kho.**
4. **Thử InfluxDB v2 với nhóm 10s.** Exporter đã có, Grafana hỗ trợ sẵn, chỉ tốn
   vài ngày. Nếu nó đủ dùng thì **không cần schema ở mục 5 chút nào**.
5. Chỉ khi Influx bộc lộ giới hạn thật (không đặt được nhịp riêng từng item,
   không có CAS chống gấp, downsampling khó kiểm soát) thì mới dựng kho
   PostgreSQL/Timescale ở mục 5. Nó vẫn là câu trả lời đúng — nhưng hãy để nhu
   cầu chứng minh điều đó, đừng xây trước.

Schema ở mục 5 vẫn dùng được nguyên vẹn với Grafana: PostgreSQL là datasource
hạng nhất của Grafana, `history` join `metric_item` ra thẳng time/value/label,
không cần plugin.

### Câu cần chốt: Grafana là frontend DUY NHẤT?

Đây mới là chỗ quyết định "bỏ hẳn RRD được không".

- **Nếu Grafana là frontend duy nhất** cho đồ thị: bỏ hẳn RRD **là khả thi thật**,
  và chi phí sụp từ "1.254 template" xuống còn "dựng dashboard". Giao diện web
  LibreNMS sẽ không còn đồ thị nào — nhưng nếu không ai xem chúng nữa thì đó
  không phải mất mát.
- **Nếu vẫn cần đồ thị trong UI LibreNMS** (cho người không mở Grafana): RRD phải
  ở lại, vì nó *là* bộ vẽ của UI đó. Khi ấy quay lại phương án hai kho song song
  ở mục 7b.

Và bất kể chọn gì, lịch sử nhiều năm trong file .rrd vẫn không tự đi theo — xem
cuối mục 7b.

## 7d. Chạy LibreNMS không cần RRD — và có nên làm app mới không

Mục tiêu chốt lại: **LibreNMS chạy không cần RRD**, Grafana chỉ là phụ, và sẵn
sàng làm app mới nếu cần. Giá trị thật của LibreNMS là khả năng tự discovery và
nhận dạng thiết bị.

### Tin đầu tiên: việc này ĐÃ LÀM ĐƯỢC, hôm nay, bằng một dòng config

`app/Providers/DatastoreServiceProvider.php:56-60` lọc danh sách store theo
`isEnabled()`:

```php
$stores = array_filter($this->stores, fn ($store) => $store::isEnabled());
```

và `Rrd::isEnabled()` (`Rrd.php:71`) đọc thẳng `rrd.enable`. Đặt
`rrd.enable = false` thì **Rrd bị loại khỏi mảng store hoàn toàn** — không phải
vô hiệu hoá nửa vời, nó không còn được khởi tạo.

Cái vẫn chạy bình thường khi tắt RRD:

- discovery và nhận dạng thiết bị — **toàn bộ**, không đụng gì tới RRD
- polling và mọi module thu thập
- cảnh báo (đã kiểm ở mục 7b: chỉ 1 chỗ chạm RRD, `RunAlerts.php:134`)
- quản lý thiết bị, người dùng, API, syslog, traps

Cái mất: **đồ thị trong giao diện web LibreNMS**. Chỉ vậy. Vì `Graph.php` gọi
thẳng `Rrd::graph()`, không đi qua tầng datastore.

Nếu bạn không xem đồ thị trong UI LibreNMS nữa thì đó không phải mất mát — và
theo mô tả mục tiêu thì đúng là như vậy.

### Tài sản nhận dạng lớn cỡ nào — đo thật

Đây là câu quyết định chuyện làm app mới. Chia làm ba tầng:

**Tầng 1 — bộ máy. Rất nhỏ, chạy hoàn toàn bằng dữ liệu:**

| Thành phần | Dòng |
|---|---:|
| `detectOS()` — quét toàn bộ định nghĩa OS | 48 |
| `checkDiscovery()` — khớp tiêu chí | 47 |
| Bộ máy sensor YAML (`YamlDiscovery` + định nghĩa + traits) | 1.100 |

Nhận dạng thiết bị — thứ bạn đánh giá cao nhất — là **95 dòng PHP**. Nó chỉ hỗ
trợ đúng **6 nguyên thủy khớp**: `sysObjectID`, `sysDescr`, `sysDescr_regex`,
`sysObjectID_regex`, `snmpget`, `snmpwalk` (cộng hậu tố `_except` để phủ định).
Viết lại 95 dòng này bằng bất kỳ ngôn ngữ nào là chuyện của một buổi chiều.

**Tầng 2 — dữ liệu. Thuần tuý, copy là dùng được:**

| Thành phần | Số lượng |
|---|---:|
| YAML nhận dạng OS | 807 file |
| YAML discovery (sensor khai báo) | 695 file, 5,7 MB |
| MIB | 4.830 file, 407 MB |

**80% (642/807) OS chỉ cần YAML thuần, không cần một dòng PHP nào.** Đây mới là
tài sản thật, và nó **không phải code** — nó là nhiều năm đóng góp cộng đồng ở
dạng dữ liệu khai báo, dùng lại được ở bất kỳ đâu.

**Tầng 3 — đuôi dài. Đây là chỗ chi phí nằm:**

| Thành phần | Dòng |
|---|---:|
| 231 lớp `LibreNMS/OS/` (20% OS cần code riêng) | **34.561** |
| 442 module discovery | **28.598** |
| module polling | **19.299** |
| | **~82.000 dòng** |

### Kết luận về chuyện làm app mới

Thứ bạn muốn giữ chia rất rõ: **1.200 dòng bộ máy + 1.500 file YAML + 4.830 MIB**
là portable thật sự. Nhưng **~82.000 dòng đuôi dài** thì không — và đó chính là
phần biến "nhận dạng được thiết bị" thành "thu thập đúng thứ cần thu thập từ
thiết bị đó". Nhận dạng ra `arista_eos` mà không có module đọc sensor của nó thì
chưa giải quyết được gì.

Nên khuyến nghị của tôi: **đừng làm app mới, và cũng đừng fork.** Chạy LibreNMS
ở chế độ không RRD, để nó làm đúng việc nó giỏi:

```
LibreNMS (rrd.enable = false)
  ├─ discovery + nhận dạng     <- giữ nguyên, đây là thứ bạn cần
  ├─ polling toàn bộ module    <- giữ nguyên
  ├─ cảnh báo (chạy trên SQL)  <- giữ nguyên
  └─ Datastore -> [kho mới]    <- thêm 1 phần tử vào $stores
                      │
                      ├─ Grafana (phụ)
                      └─ UI riêng của bạn (nếu cần)
```

Thêm kho mới **không cần sửa một chỗ gọi `put()` nào** — `Datastore` (`Datastore.php:76`)
vốn nhận một mảng store và phát ra tất cả. Thêm class vào `$stores` trong
`DatastoreServiceProvider.php:37-44` là xong.

Cách này giữ được toàn bộ 82.000 dòng đuôi dài **miễn phí**, và vẫn nhận được mọi
thiết bị mới mà cộng đồng thêm vào — thứ mà một app fork sẽ mất ngay từ ngày đầu.

### Nếu vẫn muốn app riêng, hãy để nó là lớp TRÊN, không phải bản thay thế

App mới đọc từ kho metric và từ DB inventory của LibreNMS. LibreNMS trở thành
"động cơ discovery + thu thập" chạy ngầm, không ai mở giao diện của nó. Bạn được
UI của riêng mình mà không phải viết lại 82.000 dòng, và vẫn nâng cấp LibreNMS
theo upstream được.

Việc duy nhất còn phải làm để đạt mục tiêu là:

1. `rrd.enable = false`
2. Viết kho mới, đăng ký vào `$stores` (schema ở mục 5)
3. Thêm mốc thời gian vào `WriteInterface` (mục 7c) — nếu không thì kho mới cũng
   dính đúng lỗi đóng dấu lúc ghi như 5 backend hiện có
4. Dựng UI/Grafana đọc kho mới

Không có bước nào trong đó cần fork hay viết lại LibreNMS.

## 8. Những gì tôi khuyên KHÔNG làm

**Đừng đổi `rrd.step` xuống 10 rồi hy vọng.** Rào cản 4 (hình học RRA) và rào cản
3 (`N:`) làm dữ liệu sai một cách âm thầm — đồ thị vẫn vẽ ra, chỉ là sai. Loại
hỏng này tệ hơn hỏng lộ liễu.

**Đừng thay RRD trước khi sửa gấp dữ liệu.** Đã chứng minh bằng số ở mục 2: lỗi
nằm ở thứ tự ghi trạng thái, không nằm ở kho. Đổi kho mà không sửa thì gấp y
nguyên, và lúc đó sẽ rất khó tin rằng kho mới không phải thủ phạm.

**Đừng dùng PostgreSQL thuần không nén cho nhóm 10s ở quy mô sản xuất.** 208
GB/ngày ở 200 thiết bị là con số đo thật. Hoặc nén (TimescaleDB), hoặc thu hẹp
nhóm item nhanh — thu hẹp là lựa chọn đúng trong hầu hết trường hợp.

**Đừng bù wrap counter theo cảm tính.** `RateProcessor::correctWrap()` mặc định
tắt là có lý do: không phân biệt được tràn một lần với tràn N lần. Ở nhịp 10s,
`ifInOctets` 32-bit trên đường 10G tràn mỗi ~3,4 giây — bắt buộc dùng
`ifHCInOctets` 64-bit, không có cách nào khác.

**Đừng bỏ `num` khỏi bảng trend.** Thiếu nó thì không phân biệt được "khoảng này
thật sự bằng phẳng" với "khoảng này chỉ có 1 mẫu sống sót". Đó đúng là loại thông
tin giả mà cả dự án này đang tìm cách dẹp.

---

## 9. File trong thư mục này

| File | Nội dung | Trạng thái |
|---|---|---|
| `phase1-anti-double-count.patch` | GĐ1: chặn gấp dữ liệu trên LibreNMS gốc | **áp sạch lên `bb01e35`** |
| `phase2-tsdb-store.patch` | GĐ2: mốc thời gian + kho TSDB + `tsdb:maintain` | **áp sạch chồng lên GĐ1** |
| `schema/01_metrics.sql` | Schema + phân vùng + housekeeper | **đã chạy trên PostgreSQL 16.13** |
| `reference/rate_processor_test.php` | Ngữ nghĩa rate kiểu Zabbix | **26/26** |
| `reference/ports_patch_test.php` | Hồi quy 6 sửa đổi của GĐ1 | **25/25** |
| `reference/tsdb_sql_test.php` | SQL của `Tsdb.php` trên PG thật | **14/14** |
| `reference/tsdb_rollup_test.php` | Roll-up + housekeeper trên PG thật | **10/10** |
| `schema/02_grafana_views.sql` | View + `metric_auto()` cho Grafana | **đã chạy trên PG 16.13** |
| `reference/grafana_views_test.php` | View, độ chính xác ns, chọn tầng | **12/12** |
| `reference/partition_selfheal_test.php` | `metric_ensure_partition()` tự phục hồi | **9/9, trên schema sạch** |
| `reference/RateProcessor.php` | Bản tham chiếu độc lập | đã test |
| `reference/LatestValueStore.php` | CAS + `PostgresLatestValueStore` | **đã chạy qua SNMP thật, xem GĐ2b** |

### Chạy lại toàn bộ kiểm chứng

```bash
# 1. Test thuần PHP, khong can gi them
php docs/librenms-hires/reference/rate_processor_test.php   # 26 pass
php docs/librenms-hires/reference/ports_patch_test.php      # 25 pass

# 2. Test can PostgreSQL
createdb librenms_metrics
psql -v ON_ERROR_STOP=1 -d librenms_metrics -f docs/librenms-hires/schema/01_metrics.sql
php docs/librenms-hires/reference/tsdb_sql_test.php    "pgsql:host=127.0.0.1;dbname=librenms_metrics" USER PASS
php docs/librenms-hires/reference/tsdb_rollup_test.php "pgsql:host=127.0.0.1;dbname=librenms_metrics" USER PASS
psql -v ON_ERROR_STOP=1 -d librenms_metrics -f docs/librenms-hires/schema/02_grafana_views.sql
php docs/librenms-hires/reference/grafana_views_test.php "pgsql:host=127.0.0.1;dbname=librenms_metrics" USER PASS
```

### Cài đặt lên LibreNMS thật

```bash
cd /opt/librenms
git apply docs/.../phase1-anti-double-count.patch
git apply docs/.../phase2-tsdb-store.patch

# kho metric
createdb librenms_metrics
psql -v ON_ERROR_STOP=1 -d librenms_metrics -f docs/.../schema/01_metrics.sql
psql -v ON_ERROR_STOP=1 -d librenms_metrics -f docs/.../schema/02_grafana_views.sql

# .env
TSDB_HOST=127.0.0.1
TSDB_DATABASE=librenms_metrics
TSDB_USERNAME=librenms
TSDB_PASSWORD=...

lnms config:set tsdb.enable true
lnms config:set rrd.enable false     # <- chay khong can RRD

# roll-up + housekeeper, cron moi 5 phut
*/5 * * * * librenms /opt/librenms/lnms tsdb:maintain
```

### Giai đoạn 2b — Kiểm chứng bằng SNMP THẬT, không chỉ đọc code ✅

Mọi con số trong tài liệu này tới lúc trước đều dựng từ dữ liệu giả lập hoặc
trích SQL. Phiên làm việc này còn cài được `snmpd` (net-snmp 5.9.4) thật trên
máy và trỏ nó vào `eth0` — một interface mạng THẬT của chính máy, với counter
`ifHCInOctets`/`ifHCOutOctets` tăng theo lưu lượng thật đang chạy qua nó.

`reference/live_snmp_poll_test.php` chạy đúng chuỗi sản xuất:

```
snmpget thật (net-snmp)
  → RateProcessor::speed()               (đã viết ở GĐ ban đầu)
  → CounterIngest + PostgresLatestValueStore  (bản PDO — TRƯỚC ĐÓ CHƯA TỪNG CHẠY,
                                                chỉ mới kiểm câu SQL của nó qua psql)
  → bảng history trên PostgreSQL 16.13 thật
```

Kết quả một phiên thật, 8 vòng poll cách nhau 2,5s:

```
vong ifHCInOctets   ifHCOutOctets  rate_in B/s  rate_out B/s
1    4093187        10901648       (mau dau)    (mau dau)
2    4098434        10933435       2082.4       12615.2
3    4102493        10977350       1612.5       17445.5
4    4102493        10977350       0.0          0.0        <- counter dung yen dung luc
5    4104888        10979686       951.6        928.2
...
5 pass, 0 fail
```

Vòng 4 counter đứng yên tuyệt đối (không có gói tin nào đi qua giữa hai lần
poll) — và hệ thống trả về **rate = 0.0 thật**, không phải "0 giả" mà
`RateProcessor` từ chối ghi cho ca counter tụt. Đây là ranh giới quan trọng:
delta = 0 là một quan sát hợp lệ (không có traffic), delta < 0 mới là ca bị từ
chối (wrap/reset) — và bài test SNMP thật này là lần đầu tiên ranh giới đó được
thấy phân biệt trên dữ liệu KHÔNG dựng sẵn.

Đã kiểm 5/5:
- mẫu đầu không tính rate (chưa có mẫu trước)
- từ vòng 2 trở đi đều có rate thật
- counter thật từ snmpd tăng đơn điệu suốt phiên
- số hàng ghi vào `history` khớp chính xác số vòng có rate (7 vòng từ 8 lần poll)
- đọc lại từ DB (không phải biến PHP còn trong RAM) — mọi rate đều ≥ 0

**Đây là lần đầu `PostgresLatestValueStore` (bản PDO) thực sự chạy**, không chỉ
kiểm SQL của nó qua psql như các lần trước. Giới hạn còn lại: đây vẫn là counter
của chính hệ điều hành chạy phiên này qua vòng loopback/eth0, không phải một
switch/router thật ngoài mạng — nhưng bộ khung SNMP, encoding, và semantics
Counter64 đều là net-snmp thật, không mô phỏng.

### Giai đoạn 2c — Chạy `device:poll` THẬT qua Laravel, MySQL, và SNMP thật ✅

Đây là mức kiểm chứng sâu nhất có thể trong phiên làm việc này, và nó bắt được
**hai lỗi thật** mà không cách kiểm nào ở trên (SQL trích trực tiếp, script PHP
gọi thẳng lớp) có thể thấy — vì cả hai chỉ lộ ra khi mã chạy **qua đúng container
DI của Laravel**, trong một tiến trình `device:poll` thật.

Đã dựng đủ một bản LibreNMS sống: `composer install` thật (166 bảng MySQL sau
397 migration), MariaDB thật, `device:add` + `device:discover` thật nhắm vào
`snmpd` thật đang phơi `eth0`. Nhận dạng đúng `os: linux`, đúng 4 cổng
(`lo`, `ifb0`, `ifb1`, `eth0`), qua 107 lượt SNMP thật trong 6,6 giây.

**Lỗi #1 — Laravel tự tiêm nhầm kết nối, dù tham số có default `null`.**

`Tsdb` ban đầu viết:

```php
public function __construct(
    private readonly ?ConnectionInterface $db = null,   // <- tưởng là "tuỳ chọn"
    ...
```

Chạy `device:poll` thật báo lỗi cú pháp SQL kiểu MySQL (`ON CONFLICT` không hợp
lệ) ngay trên PostgreSQL — nghĩa là bằng cách nào đó truy vấn PostgreSQL của
tôi bị gửi tới kết nối MySQL. Container của Laravel **tự động resolve bất kỳ
tham số constructor nào có type-hint là class/interface mà nó resolve được**,
bất kể có default hay không — `ConnectionInterface` resolve được (ra kết nối
mặc định = MySQL của chính LibreNMS), nên `null` không bao giờ có cơ hội dùng
tới. `$this->db ?? $conn` luôn ăn nhánh sai.

Đây đúng là loại lỗi mà "test SQL trích từ file" (`tsdb_sql_test.php`) — vốn
chưa từng đi qua container — **không thể bắt được**, dù nó đã pass 14/14. Chỉ
lộ ra khi có Laravel thật resolve `Tsdb` qua `app(Tsdb::class)`.

Sửa: bỏ hẳn type-hint khỏi tầm với của DI. `useConnection()` (clone-based) thay
cho tham số constructor:

```php
private ?ConnectionInterface $testConnection = null;   // KHONG typed trong constructor
public function useConnection(ConnectionInterface $db): static { ... }  // chi dung cho test
private function connection(): ConnectionInterface {
    return $this->testConnection ?? DB::connection(LibrenmsConfig::get('tsdb.connection', 'tsdb'));
}
```

**Lỗi #2 — DEFAULT partition, một khi đã giữ dữ liệu, chặn vĩnh viễn việc tạo
partition đúng cho đúng cửa sổ đó.**

Sau khi sửa lỗi #1, poll chạy tiếp và gặp:

```
ERROR: updated partition constraint for default partition "history_default"
       would be violated by some row
```

Nguyên nhân: một script kiểm chứng KHÁC trong cùng phiên (`live_snmp_poll_test.php`)
đã ghi thẳng vào `history` cho "hôm nay" mà quên gọi `metric_ensure_partition()`
trước — đúng lỗi mà lưới an toàn DEFAULT được thiết kế để hứng (mục 5 đã ghi:
"1 mẫu lệch làm hỏng cả lô"). Lưới hoạt động đúng — 14 hàng rơi vào
`history_default`. Nhưng đó lại tạo ra hậu quả **không tự phục hồi**: khi
`Tsdb::flush()` sau đó gọi `metric_ensure_partition()` cho đúng cửa sổ đó,
PostgreSQL từ chối tạo partition vì DEFAULT đang giữ hàng thuộc khoảng đó — và
sẽ từ chối **mãi mãi** cho tới khi có người dọn tay.

Sửa tận gốc trong `metric_ensure_partition()`: khi phát hiện DEFAULT có hàng
lệch thuộc cửa sổ sắp tạo, tự động dời chúng ra bằng một câu lệnh nguyên tử
(`CREATE TABLE ... LIKE` → `DELETE ... RETURNING *` làm nguồn cho `INSERT` →
`ATTACH PARTITION`), rồi mới tạo/gắn partition. Đã kiểm **trên đúng trạng thái
kẹt thật** (không xoá dữ liệu giả lập trước):

```
NOTICE: metric_ensure_partition(history): 14 hàng lệch nằm trong history_default
        thuộc cửa sổ [1787875200,1787961600), đang dời ra partition riêng
 metric_ensure_partition
-------------------------
 history_p1787875200
```

14/14 hàng dời đúng, không mất giá trị, gọi lại lần hai idempotent (test hồi quy:
`reference/partition_selfheal_test.php`, 9/9 pass — tái tạo đúng kịch bản này
trên schema sạch, không chỉ xác nhận trên bản đã vá tay).

**Sau hai lần sửa, poll thật chạy sạch hoàn toàn:**

```
[0;32mTSDB[0m [72/0.25s]: Write[72/0.25s]     <- 0 write failed, 0 flush failed
```

231 hàng ghi trong một lô batch, trải khắp nhiều measurement thật
(`availability`, `hr_processes`, `hr_users`, `icmp-perf` với đủ
min/max/avg/rcv/xmt từ `fping` thật, `ipSystemStats`). Poll lần hai (cách lần
đầu 27 giây) cho ra **rate thật** trên `eth0`:

```
instance  | dataset   |   clock    |      value
port-id4  | INOCTETS  | 1787881088 | 2172.5333333333   <- gauge tam thoi (lan dau)
port-id4  | OUTOCTETS | 1787881088 | 21433.721212121
port-id4  | INOCTETS  | 1787881115 | 2321.1111111111   <- RATE THAT, qua CAS
port-id4  | OUTOCTETS | 1787881115 | 28785.407407407
```

Đây là lần đầu tiên toàn bộ tuyên bố của tài liệu này — CAS chống gấp dữ liệu,
`RateProcessor`, mốc thời gian xuyên suốt, ghi song song MySQL (inventory) +
PostgreSQL (metric) — được chứng minh cùng lúc, qua đúng container sản xuất,
với dữ liệu SNMP thật.

**Việc dựng môi trường kiểm chứng cũng gặp và cần vượt qua** (ghi lại vì đều là
rào cản thật, không phải giả định):

- `snmpd` mặc định của hệ thống có `master agentx` + `agentaddress [::1]` xung
  đột — phải chạy với `-C` để bỏ qua config mặc định.
- `artisan` từ chối chạy bằng root (`RunningAsIncorrectUserException`) — đúng
  hàng rào an toàn thật của LibreNMS, không phải lỗi môi trường; phải tạo user
  thường.
- `fping` không có sẵn — thiếu nó, discovery báo nhầm "Device was down" dù SNMP
  đã trả lời được; cài vào thì phản ánh đúng thiết bị đang sống.

### Còn lại gì

