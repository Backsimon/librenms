<?php

/**
 * Kiểm chứng schema/02_grafana_views.sql trên PostgreSQL thật.
 *
 * Grafana cần đúng ba thứ từ một truy vấn: cột thời gian kiểu timestamptz, một
 * cột giá trị, và một cột nhãn để tách series. Test này xác nhận cả ba, cộng
 * thêm hai điều dễ hỏng âm thầm:
 *   - phần nano giây có sống sót qua to_timestamp() không (nếu không, hai mẫu
 *     trong cùng một giây gộp làm một);
 *   - metric_auto() chọn đúng tầng theo độ rộng cửa sổ.
 *
 * Chạy: php grafana_views_test.php   (sửa DSN bên dưới nếu cần)
 */

declare(strict_types=1);

$dsn  = $argv[1] ?? 'pgsql:host=127.0.0.1;dbname=tsdbtest';
$user = $argv[2] ?? 'lnms';
$pass = $argv[3] ?? 'lnms';
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$p=0;$f=0; function ck($n,$ok,$d=''){global $p,$f;if($ok){$p++;printf("  ok   %s\n",$n);}else{$f++;printf("  FAIL %s%s\n",$n,$d?"  <- $d":'');}}
$item=(int)$pdo->query('SELECT item_id FROM metric_item LIMIT 1')->fetchColumn();
$T0=intdiv(1700000000,3600)*3600;

$pdo->exec('DELETE FROM history; DELETE FROM trend_5m; DELETE FROM trend_1h;');
$rows=[]; for($i=0;$i<360;$i++) $rows[]=[$item,$T0+$i*10,($i%2)*500000000,100.0+($i%60)];
$ph=implode(',',array_fill(0,count($rows),'(?,?,?,?)'));
$pdo->prepare("INSERT INTO history (item_id,clock,ns,value) VALUES $ph ON CONFLICT DO NOTHING")->execute(array_merge(...$rows));
$pdo->prepare('INSERT INTO trend_5m (item_id,clock,num,value_min,value_avg,value_max)
 SELECT item_id,(clock/?)*?,count(*),min(value),avg(value),max(value) FROM history
 WHERE clock>=? AND clock<? GROUP BY 1,2 ON CONFLICT DO NOTHING')->execute([300,300,$T0,$T0+3600]);
$pdo->prepare('INSERT INTO trend_1h (item_id,clock,num,value_min,value_avg,value_max)
 SELECT item_id,(clock/?)*?,sum(num),min(value_min),sum(value_avg*num)/nullif(sum(num),0),max(value_max) FROM trend_5m
 WHERE clock>=? AND clock<? GROUP BY 1,2 ON CONFLICT DO NOTHING')->execute([3600,3600,$T0,$T0+3600]);

echo "A. Cac view tra dung hinh dang Grafana can\n";
$r=$pdo->query('SELECT * FROM metric_raw LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ck('A1. metric_raw co cot time/metric/value', isset($r['time'],$r['metric'],$r['value']), json_encode(array_keys($r?:[])));
ck('A2. metric label doc duoc', str_contains((string)$r['metric'],'ports.'), (string)$r['metric']);
$n=(int)$pdo->query('SELECT count(*) FROM metric_raw')->fetchColumn();
ck('A3. metric_raw tra du 360 mau', $n===360, "n=$n");

echo "\nB. Phan ns co duoc giu trong cot time khong?\n";
$two=$pdo->query('SELECT "time" FROM metric_raw ORDER BY "time" LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
printf("       hai moc dau: %s | %s\n",$two[0],$two[1]);
ck('B1. hai mau lech 0.5s KHONG bi gop lam mot', $two[0]!==$two[1]);

echo "\nC. metric_auto() chon dung tang\n";
$q=$pdo->prepare('SELECT DISTINCT tier FROM metric_auto(?,?,?)');
foreach([['1 gio','1 hour','raw'],['3 gio','3 hours','raw'],['24 gio','24 hours','5m'],['7 ngay','7 days','5m'],['90 ngay','90 days','1h'],['1 nam','365 days','1h']] as [$ten,$iv,$mong]){
  $from=$pdo->query("SELECT to_timestamp($T0) - interval '0'")->fetchColumn();
  $to=$pdo->query("SELECT to_timestamp($T0) + interval '$iv'")->fetchColumn();
  $q->execute([$from,$to,'{'.$item.'}']);
  $t=$q->fetchAll(PDO::FETCH_COLUMN);
  $got=$t?implode(',',$t):'(rong)';
  printf("       cua so %-8s -> tang %s (mong doi %s)\n",$ten,$got,$mong);
  ck("C. cua so $ten chon tang $mong", $t===[$mong] || ($t===[] && $mong!=='raw'), "got=$got");
}

echo "\nD. Tang gop tra ca min/avg/max, khong chi avg\n";
$r=$pdo->query('SELECT value, value_min, value_max, num FROM metric_5m LIMIT 1')->fetch(PDO::FETCH_ASSOC);
printf("       min=%s avg=%s max=%s num=%s\n",$r['value_min'],$r['value'],$r['value_max'],$r['num']);
ck('D1. min < max (dinh khong bi avg che mat)', (float)$r['value_min']<(float)$r['value_max']);
ck('D2. num duoc giu de biet khung co du mau khong', (int)$r['num']===30);
echo "\n"; printf("%d pass, %d fail\n",$p,$f); exit($f?1:0);
