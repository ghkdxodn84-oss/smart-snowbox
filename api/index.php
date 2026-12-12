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

function read_body() {
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
    if ($raw === false || $raw === '') return array();
    if (strlen($raw) > MAX_BODY_BYTES) out(413, array('error' => 'request too large'));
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
    $data = array('boxes' => array(), 'reports' => array(), 'seq' => 0);
    if ($raw !== false && $raw !== '') {
        if (strpos($raw, DATA_HEADER) === 0) $raw = substr($raw, strlen(DATA_HEADER));
        $j = json_decode($raw, true);
        if (is_array($j)) {
            $data['boxes']   = isset($j['boxes'])   && is_array($j['boxes'])   ? array_values($j['boxes'])   : array();
            $data['reports'] = isset($j['reports']) && is_array($j['reports']) ? array_values($j['reports']) : array();
            $data['seq']     = isset($j['seq']) ? (int)$j['seq'] : 0;
            if (isset($j['tg']) && is_array($j['tg'])) $data['tg'] = $j['tg'];
        }
    }

    $result = $fn($data);

    if ($write && !empty($result['save'])) {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, DATA_HEADER . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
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
    $key = isset($_SERVER['HTTP_X_ADMIN_KEY']) ? $_SERVER['HTTP_X_ADMIN_KEY'] : '';
    return $secret['admin_key'] !== '' && $key !== '' && hash_equals($secret['admin_key'], $key);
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

// ---- 라우팅 ----
$route  = isset($_GET['r']) ? (string)$_GET['r'] : '';
$route  = '/' . trim($route, '/');
$method = $_SERVER['REQUEST_METHOD'];
$secret = load_secret();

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
