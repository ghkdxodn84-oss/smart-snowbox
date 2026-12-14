<?php
/**
 * 스마트 제설함 - 카페24(PHP) 용 API
 * server.js 의 /api/* 와 같은 동작을 하는 PHP 버전입니다.
 *
 * 호출 방식:  api/index.php?r=/boxes  (프론트의 js/storage.js 가 자동으로 만들어 호출)
 *
 * 저장: api/data/data.json.php  (첫 줄이 "<?php exit; ?>" 라서 주소로 직접 열어도 내용이 보이지 않음)
 * 텔레그램 키: api/secret.php  (배포 때 GitHub Secrets 로 자동 생성, 저장소에는 없음)
 */

// ---- 기본 설정 ----
@ini_set('display_errors', '0');
@ini_set('serialize_precision', '-1');   // 좌표가 17.163999557495117 처럼 길어지지 않게
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const DATA_HEADER = "<?php http_response_code(403); exit; ?>\n";
const MAX_BODY_BYTES = 65536;
const TELEGRAM_MAX_PER_MINUTE = 12;      // 텔레그램 도배 방지

$DATA_DIR  = __DIR__ . '/data';
$DATA_FILE = $DATA_DIR . '/data.json.php';

function out($status, $body) {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function now_iso() {
    $t = microtime(true);
    return gmdate('Y-m-d\TH:i:s', (int)$t) . '.' . sprintf('%03d', (int)(($t - floor($t)) * 1000)) . 'Z';
}

function now_ms() {
    return sprintf('%.0f', floor(microtime(true) * 1000));
}

function read_body($max = MAX_BODY_BYTES) {
    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false || $raw === '') return array();
    if (strlen($raw) > $max) out(413, array('error' => 'request too large'));
    $j = json_decode($raw, true);
    if (!is_array($j)) out(400, array('error' => 'invalid json'));
    return $j;
}

function load_secret() {
    $secret = array();
    $f = __DIR__ . '/secret.php';
    if (is_file($f)) {
        $v = include $f;
        if (is_array($v)) $secret = $v;
    }
    $secret += array(
        'bot_token' => getenv('TELEGRAM_BOT_TOKEN') ?: '',
        'chat_id'   => getenv('TELEGRAM_CHAT_ID') ?: '',
        'admin_key' => getenv('SNOWBOX_ADMIN_KEY') ?: '',
    );
    return $secret;
}

/**
 * 데이터 파일을 잠그고 읽은 뒤 $fn($data) 를 실행.
 * $fn 이 true 를 돌려주면 변경된 $data 를 저장.
 */
function with_data($write, $fn) {
    global $DATA_DIR, $DATA_FILE;
    if (!is_dir($DATA_DIR)) @mkdir($DATA_DIR, 0707, true);
    $fh = @fopen($DATA_FILE, 'c+');
    if (!$fh) out(500, array('error' => '데이터 파일을 열 수 없습니다 (api/data 폴더 쓰기 권한 확인)'));
    flock($fh, $write ? LOCK_EX : LOCK_SH);

    $raw = stream_get_contents($fh);
    $data = array('boxes' => array(), 'reports' => array(), 'seq' => 0, 'routes' => array(), 'vehicles' => array(), 'trips' => array());
    if ($raw !== false && $raw !== '') {
        if (strpos($raw, DATA_HEADER) === 0) $raw = substr($raw, strlen(DATA_HEADER));
        $j = json_decode($raw, true);
        if (is_array($j)) {
            $data['boxes']   = isset($j['boxes'])   && is_array($j['boxes'])   ? array_values($j['boxes'])   : array();
            $data['reports'] = isset($j['reports']) && is_array($j['reports']) ? array_values($j['reports']) : array();
            $data['seq']     = isset($j['seq']) ? (int)$j['seq'] : 0;
            foreach (array('routes', 'vehicles', 'trips') as $k) {
                if (isset($j[$k]) && is_array($j[$k])) $data[$k] = array_values($j[$k]);
            }
            if (isset($j['tg']) && is_array($j['tg'])) $data['tg'] = $j['tg'];
        }
    }

    $result = $fn($data);

    if ($write && !empty($result['save'])) {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, DATA_HEADER . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

function find_box_index($boxes, $id) {
    foreach ($boxes as $i => $b) {
        if (isset($b['id']) && $b['id'] === $id) return $i;
    }
    return -1;
}

function is_admin($secret) {
    // 호스팅에 따라 사용자 정의 헤더가 안 넘어오는 경우가 있어 여러 경로로 받음
    $key = '';
    foreach (array('HTTP_X_ADMIN_KEY', 'REDIRECT_HTTP_X_ADMIN_KEY') as $k) {
        if (!empty($_SERVER[$k])) { $key = $_SERVER[$k]; break; }
    }
    if ($key === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $n => $v) { if (strtolower($n) === 'x-admin-key') { $key = $v; break; } }
    }
    if ($key === '') {
        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        $j = $raw ? json_decode($raw, true) : null;
        if (is_array($j) && isset($j['adminKey']) && is_string($j['adminKey'])) $key = $j['adminKey'];
    }
    $key = trim((string)$key);
    $want = trim((string)$secret['admin_key']);
    return $want !== '' && $key !== '' && hash_equals($want, $key);
}

function telegram_call($token, $method, $payload) {
    $url = 'https://api.telegram.org/bot' . $token . '/' . $method;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ));
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) return array(502, array('ok' => false, 'error' => $err ?: 'curl failed'));
        $j = json_decode($resp, true);
        return array($code >= 200 && $code < 300 ? 200 : 502, is_array($j) ? $j : array('ok' => false));
    }
    $ctx = stream_context_create(array('http' => array(
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $json,
        'timeout' => 10,
        'ignore_errors' => true,
    )));
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) return array(502, array('ok' => false, 'error' => 'request failed (curl/allow_url_fopen 확인)'));
    $j = json_decode($resp, true);
    return array(is_array($j) && !empty($j['ok']) ? 200 : 502, is_array($j) ? $j : array('ok' => false));
}


// ---- 제설차 운행 관리 ----
function dist_m($lat1, $lng1, $lat2, $lng2) {
    $r = 6371000.0;
    $a1 = deg2rad($lat1); $a2 = deg2rad($lat2);
    $dl = deg2rad($lat2 - $lat1); $dn = deg2rad($lng2 - $lng1);
    $h = sin($dl / 2) * sin($dl / 2) + cos($a1) * cos($a2) * sin($dn / 2) * sin($dn / 2);
    return 2 * $r * asin(min(1, sqrt($h)));
}
function valid_latlng($lat, $lng) {
    return is_numeric($lat) && is_numeric($lng) && $lat >= 33 && $lat <= 39 && $lng >= 124 && $lng <= 132;
}
function clean_str($v, $max) {
    $v = is_string($v) ? trim($v) : '';
    return mb_substr($v, 0, $max, 'UTF-8');
}
function clean_org($v) {
    return (is_string($v) && in_array($v, array('gu', 'efz', 'cbd', 'etc'), true)) ? $v : '';
}
function clean_pts($arr, $max) {
    $out = array();
    if (!is_array($arr)) return $out;
    foreach ($arr as $p) {
        if (is_array($p) && count($p) >= 2 && valid_latlng($p[0], $p[1])) $out[] = array(round((float)$p[0], 6), round((float)$p[1], 6));
        if (count($out) >= $max) break;
    }
    return $out;
}
function find_by_id($arr, $id) {
    foreach ($arr as $i => $x) { if (isset($x['id']) && $x['id'] === $id) return $i; }
    return -1;
}
function require_admin($secret) {
    if (!is_admin($secret)) out(403, array('error' => '관리자 키가 필요합니다'));
}
function trip_summary($t) {
    unset($t['track']);
    return $t;
}

// ---- 라우팅 ----
$route  = isset($_GET['r']) ? (string)$_GET['r'] : '';
$route  = '/' . trim($route, '/');
$method = $_SERVER['REQUEST_METHOD'];
$secret = load_secret();

// 설정 점검용 (값은 노출하지 않고 설정 여부만 알려줌)
if ($route === '/health' && $method === 'GET') {
    out(200, array(
        'ok' => true,
        'php' => PHP_VERSION,
        'secretFile' => is_file(__DIR__ . '/secret.php'),
        'adminKeySet' => trim((string)$secret['admin_key']) !== '',
        'telegramSet' => trim((string)$secret['bot_token']) !== '' && trim((string)$secret['chat_id']) !== '',
        'dataDirWritable' => is_dir($DATA_DIR) ? is_writable($DATA_DIR) : is_writable(__DIR__),
        'curl' => function_exists('curl_init'),
    ));
}

if ($route === '/boxes' && $method === 'GET') {
    $res = with_data(false, function (&$d) { return array('body' => $d['boxes']); });
    out(200, $res['body']);
}

if ($route === '/boxes' && $method === 'POST') {
    $box = read_body();
    if (!isset($box['id']) || !is_string($box['id']) || $box['id'] === '') out(400, array('error' => 'id required'));
    $res = with_data(true, function (&$d) use ($box) {
        $now = now_iso();
        $idx = find_box_index($d['boxes'], $box['id']);
        if ($idx >= 0) {
            $d['boxes'][$idx] = array_merge($d['boxes'][$idx], $box, array('updatedAt' => $now));
            $saved = $d['boxes'][$idx];
        } else {
            $new = $box;
            $new['status'] = !empty($box['status']) ? $box['status'] : 'unregistered';
            $new['createdAt'] = $now;
            $new['updatedAt'] = $now;
            $d['boxes'][] = $new;
            $saved = $new;
        }
        return array('save' => true, 'body' => $saved);
    });
    out(200, $res['body']);
}

if ($route === '/reports' && $method === 'GET') {
    $res = with_data(false, function (&$d) { return array('body' => $d['reports']); });
    out(200, $res['body']);
}

if ($route === '/reports' && $method === 'POST') {
    $report = read_body();
    $res = with_data(true, function (&$d) use ($report) {
        $new = array_merge(array('id' => 'R' . now_ms()), $report, array('createdAt' => now_iso(), 'resolved' => false));
        array_unshift($d['reports'], $new);
        return array('save' => true, 'body' => $new);
    });
    out(200, $res['body']);
}

if ($route === '/reports/resolve' && $method === 'POST') {
    $b = read_body();
    $boxId = isset($b['boxId']) ? $b['boxId'] : null;
    with_data(true, function (&$d) use ($boxId) {
        $now = now_iso();
        foreach ($d['reports'] as $i => $r) {
            if (isset($r['boxId']) && $r['boxId'] === $boxId && empty($r['resolved'])) {
                $d['reports'][$i]['resolved'] = true;
                $d['reports'][$i]['resolvedAt'] = $now;
            }
        }
        return array('save' => true);
    });
    out(200, array('ok' => true));
}

if ($route === '/seq/next' && $method === 'POST') {
    $res = with_data(true, function (&$d) {
        $d['seq'] = $d['seq'] + 1;
        return array('save' => true, 'body' => array('seq' => $d['seq']));
    });
    out(200, $res['body']);
}

if ($route === '/seq/peek' && $method === 'GET') {
    $res = with_data(false, function (&$d) { return array('body' => array('seq' => $d['seq'] + 1)); });
    out(200, $res['body']);
}

// 아래 두 개는 데이터를 통째로 바꾸므로 관리자 키가 있어야만 실행됩니다.
if ($route === '/seed' && $method === 'POST') {
    if (!is_admin($secret)) out(403, array('error' => '관리자 키가 필요합니다'));
    $samples = array(
        array('id' => 'ICN-2026-0001', 'name' => '연수구 송도 센트럴파크 앞', 'lat' => 37.3925, 'lng' => 126.6392, 'status' => 'ok',    'address' => '인천 연수구 컨벤시아대로'),
        array('id' => 'ICN-2026-0002', 'name' => '남동구 구월동 로터리',     'lat' => 37.4485, 'lng' => 126.7312, 'status' => 'empty', 'address' => '인천 남동구 구월동'),
        array('id' => 'ICN-2026-0003', 'name' => '부평구 부평역 인근',       'lat' => 37.4895, 'lng' => 126.7245, 'status' => 'ok',    'address' => '인천 부평구 부평대로'),
        array('id' => 'ICN-2026-0004', 'name' => '미추홀구 주안역 인근',     'lat' => 37.4649, 'lng' => 126.6805, 'status' => 'empty', 'address' => '인천 미추홀구 주안동'),
        array('id' => 'ICN-2026-0005', 'name' => '계양구 계산역 인근',       'lat' => 37.5432, 'lng' => 126.7280, 'status' => 'empty', 'address' => '인천 계양구 계산동'),
    );
    with_data(true, function (&$d) use ($samples) {
        $now = now_iso();
        $d['boxes'] = array();
        foreach ($samples as $s) {
            $s['createdAt'] = $now;
            $s['updatedAt'] = $now;
            $d['boxes'][] = $s;
        }
        $d['seq'] = 5;
        $d['reports'] = array(array(
            'id' => 'R' . now_ms(),
            'boxId' => 'ICN-2026-0002',
            'createdAt' => gmdate('Y-m-d\TH:i:s', time() - 3600) . '.000Z',
            'resolved' => false,
            'note' => '테스트 신고',
        ));
        return array('save' => true);
    });
    out(200, array('ok' => true));
}

if ($route === '/clear' && $method === 'POST') {
    if (!is_admin($secret)) out(403, array('error' => '관리자 키가 필요합니다'));
    with_data(true, function (&$d) {
        $d['boxes'] = array();
        $d['reports'] = array();
        return array('save' => true);
    });
    out(200, array('ok' => true));
}


// ===== 제설차 노선 / 차량·운전자 / 운행 기록 =====
const MAX_TRACK_POINTS = 6000;

if ($route === '/routes' && $method === 'GET') {
    $res = with_data(false, function (&$d) { return array('body' => $d['routes']); });
    out(200, $res['body']);
}
if ($route === '/routes' && $method === 'POST') {
    require_admin($secret);
    $b = read_body(1048576);
    $name = clean_str(isset($b['name']) ? $b['name'] : '', 60);
    $segsIn = isset($b['segments']) && is_array($b['segments']) ? $b['segments'] : array();
    if (!$segsIn && isset($b['points'])) $segsIn = array(array('name' => '전체', 'points' => $b['points']));
    if (count($segsIn) > 60) out(400, array('error' => '구간은 60개까지 가능합니다'));
    $segs = array(); $total = 0;
    foreach ($segsIn as $si => $s) {
        if (!is_array($s)) continue;
        $raw = isset($s['points']) && is_array($s['points']) ? $s['points'] : array();
        $pts = clean_pts($raw, 4000);
        if (count($pts) < 2) continue;
        $total += count($pts);
        $wps = clean_pts(isset($s['waypoints']) ? $s['waypoints'] : array(), 400);
        $wi = array();
        if (isset($s['wi']) && is_array($s['wi']) && count($pts) === count($raw) && count($wps) === count($s['wi'])) {
            $prev = 0; $okWi = true;
            foreach ($s['wi'] as $x) {
                if (!is_int($x) || $x < $prev || $x >= count($pts)) { $okWi = false; break; }
                $prev = $x; $wi[] = $x;
            }
            if (!$okWi) $wi = array();
        }
        if (!$wi) $wps = array();
        $seg = array('name' => clean_str(isset($s['name']) ? $s['name'] : '', 40), 'snap' => !empty($s['snap']), 'points' => $pts);
        if ($wi) { $seg['waypoints'] = $wps; $seg['wi'] = $wi; }
        $segs[] = $seg;
    }
    if ($total > 20000) out(400, array('error' => '노선 전체 점이 너무 많습니다'));
    if ($name === '' || !$segs) out(400, array('error' => '노선 이름과 2개 이상의 지점이 있는 구간이 필요합니다'));
    $org = clean_org(isset($b['org']) ? $b['org'] : '');
    $vehicleId = clean_str(isset($b['vehicleId']) ? $b['vehicleId'] : '', 40);
    $label = clean_str(isset($b['label']) ? $b['label'] : '', 20);
    $res = with_data(true, function (&$d) use ($b, $name, $segs, $org, $vehicleId, $label) {
        $id = isset($b['id']) && is_string($b['id']) && $b['id'] !== '' ? $b['id'] : 'RT' . now_ms();
        $idx = find_by_id($d['routes'], $id);
        $row = array('id' => $id, 'name' => $name, 'org' => $org, 'vehicleId' => $vehicleId, 'label' => $label, 'segments' => $segs, 'updatedAt' => now_iso());
        if ($idx >= 0) { $row['createdAt'] = isset($d['routes'][$idx]['createdAt']) ? $d['routes'][$idx]['createdAt'] : $row['updatedAt']; $d['routes'][$idx] = $row; }
        else { $row['createdAt'] = $row['updatedAt']; $d['routes'][] = $row; }
        return array('save' => true, 'body' => $row);
    });
    out(200, $res['body']);
}
if ($route === '/routes/delete' && $method === 'POST') {
    require_admin($secret);
    $b = read_body();
    $id = isset($b['id']) ? $b['id'] : '';
    with_data(true, function (&$d) use ($id) {
        $d['routes'] = array_values(array_filter($d['routes'], function ($r) use ($id) { return $r['id'] !== $id; }));
        return array('save' => true);
    });
    out(200, array('ok' => true));
}

if ($route === '/vehicles' && $method === 'GET') {
    $res = with_data(false, function (&$d) { return array('body' => $d['vehicles']); });
    out(200, $res['body']);
}
if ($route === '/vehicles' && $method === 'POST') {
    require_admin($secret);
    $b = read_body();
    $driver = clean_str(isset($b['driver']) ? $b['driver'] : '', 30);
    $plate  = clean_str(isset($b['plate']) ? $b['plate'] : '', 30);
    $label  = clean_str(isset($b['label']) ? $b['label'] : '', 20);
    $org    = clean_org(isset($b['org']) ? $b['org'] : '');
    if ($driver === '' || $plate === '') out(400, array('error' => '운전자 이름과 차량번호가 필요합니다'));
    $res = with_data(true, function (&$d) use ($driver, $plate, $label, $org) {
        $row = array('id' => 'V' . now_ms(), 'label' => $label, 'org' => $org, 'driver' => $driver, 'plate' => $plate, 'createdAt' => now_iso());
        $d['vehicles'][] = $row;
        return array('save' => true, 'body' => $row);
    });
    out(200, $res['body']);
}
if ($route === '/vehicles/delete' && $method === 'POST') {
    require_admin($secret);
    $b = read_body();
    $id = isset($b['id']) ? $b['id'] : '';
    with_data(true, function (&$d) use ($id) {
        $d['vehicles'] = array_values(array_filter($d['vehicles'], function ($v) use ($id) { return $v['id'] !== $id; }));
        return array('save' => true);
    });
    out(200, array('ok' => true));
}

// 운행 시작 (운전자 폰)
if ($route === '/trips/start' && $method === 'POST') {
    $b = read_body();
    $vid = isset($b['vehicleId']) ? $b['vehicleId'] : '';
    $res = with_data(true, function (&$d) use ($b, $vid) {
        $vi = find_by_id($d['vehicles'], $vid);
        if ($vi < 0) return array('err' => array(400, '등록된 차량이 아닙니다'));
        $v = $d['vehicles'][$vi];
        // 같은 차량의 진행 중 운행이 남아 있으면 이어서 쓰도록 그대로 돌려줌
        foreach ($d['trips'] as $t) {
            if ($t['status'] === 'active' && $t['vehicleId'] === $vid) return array('body' => $t);
        }
        $routeName = '';
        $rid = isset($b['routeId']) && is_string($b['routeId']) ? $b['routeId'] : '';
        if ($rid !== '') {
            $ri = find_by_id($d['routes'], $rid);
            if ($ri >= 0) $routeName = $d['routes'][$ri]['name']; else $rid = '';
        }
        $now = now_iso();
        $t = array(
            'id' => 'T' . now_ms(), 'status' => 'active',
            'vehicleId' => $vid, 'driver' => $v['driver'], 'plate' => $v['plate'],
            'label' => isset($v['label']) ? $v['label'] : '', 'org' => isset($v['org']) ? $v['org'] : '',
            'routeId' => $rid, 'routeName' => $routeName,
            'memo' => clean_str(isset($b['memo']) ? $b['memo'] : '', 200),
            'startedAt' => $now, 'endedAt' => null, 'updatedAt' => $now,
            'distanceM' => 0, 'spreadM' => 0, 'spreading' => false,
            'last' => null, 'track' => array(),
        );
        array_unshift($d['trips'], $t);
        return array('save' => true, 'body' => $t);
    });
    if (isset($res['err'])) out($res['err'][0], array('error' => $res['err'][1]));
    out(200, $res['body']);
}

// 위치 전송 (운전자 폰, 약 10초마다)
if ($route === '/trips/ping' && $method === 'POST') {
    $b = read_body();
    if (!isset($b['lat'], $b['lng']) || !valid_latlng($b['lat'], $b['lng'])) out(400, array('error' => '위치값이 올바르지 않습니다'));
    $lat = (float)$b['lat']; $lng = (float)$b['lng'];
    $acc = isset($b['acc']) && is_numeric($b['acc']) ? (float)$b['acc'] : 0;
    $spread = !empty($b['spreading']);
    $id = isset($b['id']) ? $b['id'] : '';
    $res = with_data(true, function (&$d) use ($id, $lat, $lng, $acc, $spread) {
        $i = find_by_id($d['trips'], $id);
        if ($i < 0) return array('err' => array(404, '운행 기록이 없습니다'));
        $t = $d['trips'][$i];
        if ($t['status'] !== 'active') return array('err' => array(409, '이미 종료된 운행입니다'));
        $ts = (int)(microtime(true) * 1000);
        $addTrack = true;
        if ($t['last']) {
            $m = dist_m($t['last']['lat'], $t['last']['lng'], $lat, $lng);
            $dt = max(1, ($ts - $t['last']['t']) / 1000);
            if ($acc > 100 || $m / $dt > 45) {       // 정확도 나쁨 / 비현실적 점프(약 160km/h↑)는 궤적에서 제외
                $addTrack = false;
            } elseif ($m >= 3) {
                $t['distanceM'] += $m;
                if ($t['spreading']) $t['spreadM'] += $m;
            } else {
                $addTrack = false;                    // 정차 중 흔들림
            }
        }
        $t['spreading'] = $spread;
        $t['last'] = array('lat' => $lat, 'lng' => $lng, 't' => $ts, 'acc' => $acc);
        if ($addTrack && count($t['track']) < MAX_TRACK_POINTS) {
            $t['track'][] = array(round($lat, 6), round($lng, 6), $ts, $spread ? 1 : 0);
        }
        $t['distanceM'] = round($t['distanceM']);
        $t['spreadM'] = round($t['spreadM']);
        $t['updatedAt'] = now_iso();
        $d['trips'][$i] = $t;
        return array('save' => true, 'body' => trip_summary($t));
    });
    if (isset($res['err'])) out($res['err'][0], array('error' => $res['err'][1]));
    out(200, $res['body']);
}

if ($route === '/trips/end' && $method === 'POST') {
    $b = read_body();
    $id = isset($b['id']) ? $b['id'] : '';
    $res = with_data(true, function (&$d) use ($id, $b) {
        $i = find_by_id($d['trips'], $id);
        if ($i < 0) return array('err' => array(404, '운행 기록이 없습니다'));
        $t = $d['trips'][$i];
        if ($t['status'] === 'active') {
            $t['status'] = 'done';
            $t['endedAt'] = now_iso();
            $t['updatedAt'] = $t['endedAt'];
            $t['spreading'] = false;
            if (isset($b['memo'])) $t['memo'] = clean_str($b['memo'], 200);
            $d['trips'][$i] = $t;
        }
        return array('save' => true, 'body' => trip_summary($t));
    });
    if (isset($res['err'])) out($res['err'][0], array('error' => $res['err'][1]));
    out(200, $res['body']);
}

// 실시간: 진행 중 운행(궤적 포함)
if ($route === '/trips/active' && $method === 'GET') {
    $res = with_data(false, function (&$d) {
        return array('body' => array_values(array_filter($d['trips'], function ($t) { return $t['status'] === 'active'; })));
    });
    out(200, $res['body']);
}
// 기록: 목록(궤적 제외, 최근 200건)
if ($route === '/trips' && $method === 'GET') {
    $res = with_data(false, function (&$d) {
        return array('body' => array_map('trip_summary', array_slice($d['trips'], 0, 200)));
    });
    out(200, $res['body']);
}
// 기록: 상세(궤적 포함)
if ($route === '/trips/detail' && $method === 'POST') {
    $b = read_body();
    $id = isset($b['id']) ? $b['id'] : '';
    $res = with_data(false, function (&$d) use ($id) {
        $i = find_by_id($d['trips'], $id);
        return array('body' => $i >= 0 ? $d['trips'][$i] : null);
    });
    if (!$res['body']) out(404, array('error' => '운행 기록이 없습니다'));
    out(200, $res['body']);
}
if ($route === '/trips/delete' && $method === 'POST') {
    require_admin($secret);
    $b = read_body();
    $id = isset($b['id']) ? $b['id'] : '';
    with_data(true, function (&$d) use ($id) {
        $d['trips'] = array_values(array_filter($d['trips'], function ($t) use ($id) { return $t['id'] !== $id; }));
        return array('save' => true);
    });
    out(200, array('ok' => true));
}

if ($route === '/telegram' && $method === 'POST') {
    if ($secret['bot_token'] === '' || $secret['chat_id'] === '') {
        out(500, array('error' => '텔레그램 키(api/secret.php)가 설정되지 않았습니다'));
    }
    $body = read_body();

    // 1분에 TELEGRAM_MAX_PER_MINUTE 건까지만 (장난 신고·반복 호출로 알림이 도배되는 것 방지)
    $limited = with_data(true, function (&$d) {
        $cut = time() - 60;
        $tg = isset($d['tg']) ? array_values(array_filter($d['tg'], function ($t) use ($cut) { return $t > $cut; })) : array();
        if (count($tg) >= TELEGRAM_MAX_PER_MINUTE) return array('limited' => true);
        $tg[] = time();
        $d['tg'] = $tg;
        return array('save' => true, 'limited' => false);
    });
    if (!empty($limited['limited'])) out(429, array('ok' => false, 'error' => '잠시 후 다시 시도해 주세요'));

    if (isset($body['type']) && $body['type'] === 'location' && isset($body['lat']) && isset($body['lng'])
        && is_numeric($body['lat']) && is_numeric($body['lng'])) {
        $r = telegram_call($secret['bot_token'], 'sendLocation', array(
            'chat_id' => $secret['chat_id'], 'latitude' => (float)$body['lat'], 'longitude' => (float)$body['lng']));
    } else {
        $msg = isset($body['message']) ? (string)$body['message'] : '';
        if (function_exists('mb_substr')) $msg = mb_substr($msg, 0, 1500);
        $r = telegram_call($secret['bot_token'], 'sendMessage', array(
            'chat_id' => $secret['chat_id'], 'text' => $msg, 'parse_mode' => 'HTML'));
    }
    out($r[0], $r[1]);
}

out(404, array('error' => 'not found'));
