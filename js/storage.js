/**
 * 데이터 저장 레이어 + 유틸
 */

const STORAGE_KEY_BASEURL = 'snowbox_baseurl';

// 데이터(boxes/reports)는 폰·PC가 같은 걸 봐야 해서 localStorage 대신 서버 API를 씀.
//   CONFIG.apiMode === 'php'  → 카페24: <사이트주소>/api/index.php?r=/boxes
//   CONFIG.apiMode === 'node' → PC에서 server.js 로 돌릴 때: /api/boxes
// 사이트가 /snowbox/ 같은 하위 폴더에 있어도 되도록, 주소는 현재 페이지 위치에서 계산합니다.
function appRoot() {
  let p = window.location.pathname;
  p = p.replace(/\/pages\/[^/]*$/, '').replace(/\/index\.html$/, '').replace(/\/$/, '');
  return window.location.origin + p;
}

function apiUrl(path) {
  if (CONFIG.apiMode === 'node') return path;
  return appRoot() + '/api/index.php?r=' + encodeURIComponent(path.replace(/^\/api/, ''));
}

async function api(path, method, body, extraHeaders) {
  const headers = Object.assign({}, body ? { 'Content-Type': 'application/json' } : {}, extraHeaders || {});
  const res = await fetch(apiUrl(path), {
    method,
    headers,
    body: body ? JSON.stringify(body) : undefined
  });
  if (!res.ok) {
    let detail = '';
    try { detail = (await res.json()).error || ''; } catch (e) { /* 본문이 JSON이 아니면 무시 */ }
    throw new Error(detail ? detail : '서버 오류: ' + res.status);
  }
  return res.json();
}

// 데이터를 통째로 바꾸는 작업(테스트 데이터 넣기·초기화)용 관리자 키
function getAdminKey() {
  let k = sessionStorage.getItem('snowbox_admin_key');
  if (!k) {
    k = window.prompt('관리자 키를 입력하세요');
    if (k) sessionStorage.setItem('snowbox_admin_key', k.trim());
  }
  return k ? k.trim() : '';
}

async function adminPost(path) {
  if (CONFIG.apiMode === 'node') return api(path, 'POST');
  const key = getAdminKey();
  if (!key) throw new Error('관리자 키가 필요합니다');
  try {
    return await api(path, 'POST', { adminKey: key }, { 'X-Admin-Key': key });
  } catch (e) {
    sessionStorage.removeItem('snowbox_admin_key'); // 틀렸으면 다음에 다시 물어봄
    throw e;
  }
}

// 관리자 키가 필요한 쓰기 요청(노선·차량 등록/삭제)
async function adminApi(path, body) {
  const key = getAdminKey();
  if (!key) throw new Error('관리자 키가 필요합니다');
  try {
    return await api(path, 'POST', Object.assign({}, body || {}, { adminKey: key }), { 'X-Admin-Key': key });
  } catch (e) {
    if (/관리자 키/.test(e.message)) sessionStorage.removeItem('snowbox_admin_key');
    throw e;
  }
}

async function generateNextBoxId() {
  const year = new Date().getFullYear();
  const { seq } = await api('/api/seq/next', 'POST');
  const prefix = (CONFIG.boxIdPrefix || 'ICN');
  return `${prefix}-${year}-${String(seq).padStart(4, '0')}`;
}

async function peekNextSeq() {
  const year = new Date().getFullYear();
  const { seq } = await api('/api/seq/peek', 'GET');
  const prefix = (CONFIG.boxIdPrefix || 'ICN');
  return `${prefix}-${year}-${String(seq).padStart(4, '0')}`;
}

async function getAllBoxes() {
  return api('/api/boxes', 'GET');
}

async function getBox(boxId) {
  const boxes = await getAllBoxes();
  return boxes.find(b => b.id === boxId) || null;
}

async function upsertBox(box) {
  return api('/api/boxes', 'POST', box);
}

async function updateBoxStatus(boxId, status) {
  const box = await getBox(boxId);
  if (!box) throw new Error('제설함을 찾을 수 없습니다: ' + boxId);
  return upsertBox({ ...box, status });
}

async function addReport(report) {
  return api('/api/reports', 'POST', report);
}

async function getReportsByBox(boxId) {
  const reports = await api('/api/reports', 'GET');
  return reports.filter(r => r.boxId === boxId);
}

async function getUnresolvedReports() {
  const reports = await api('/api/reports', 'GET');
  return reports.filter(r => !r.resolved);
}

async function resolveReports(boxId) {
  return api('/api/reports/resolve', 'POST', { boxId });
}

async function clearAllData() {
  return adminPost('/api/clear');
}

async function seedDemoData() {
  return adminPost('/api/seed');
}

// ========== 지도 링크 ==========
function googleMapsPinUrl(lat, lng, label) {
  const q = encodeURIComponent(`${lat},${lng}`);
  return `https://www.google.com/maps/search/?api=1&query=${q}`;
}

function kakaoMapPinUrl(lat, lng) {
  return `https://map.kakao.com/link/map/${lat},${lng}`;
}

function naverMapPinUrl(lat, lng, name) {
  const n = encodeURIComponent(name || '제설함');
  return `https://map.naver.com/v5/search/${n}?c=${lng},${lat},15,0,0,0,dh`;
}

/** 여러 지점 경로 (Google Maps Directions) */
function googleMapsRouteUrl(points) {
  // points: [{lat, lng, name?}, ...]  최소 1개
  if (!points || points.length === 0) return null;
  if (points.length === 1) {
    return googleMapsPinUrl(points[0].lat, points[0].lng);
  }
  // /dir/lat,lng/lat,lng/...
  const path = points.map(p => `${p.lat},${p.lng}`).join('/');
  return `https://www.google.com/maps/dir/${path}`;
}

/**
 * 최근접 이웃으로 방문 순서 정렬 (간단한 최적 경로 근사)
 * start: {lat, lng} 없으면 첫 번째 점 기준
 */
function orderByNearestNeighbor(points, start) {
  if (!points || points.length <= 1) return points ? [...points] : [];
  const remaining = points.map(p => ({ ...p }));
  const ordered = [];
  let cur = start ? { lat: start.lat, lng: start.lng } : remaining.shift();
  if (start) {
    // start는 경로에 포함하지 않고 시작점만으로 사용
  } else {
    ordered.push(cur);
  }
  while (remaining.length) {
    let bestIdx = 0;
    let bestDist = Infinity;
    for (let i = 0; i < remaining.length; i++) {
      const d = haversine(cur.lat, cur.lng, remaining[i].lat, remaining[i].lng);
      if (d < bestDist) {
        bestDist = d;
        bestIdx = i;
      }
    }
    cur = remaining.splice(bestIdx, 1)[0];
    ordered.push(cur);
  }
  return ordered;
}

function haversine(lat1, lng1, lat2, lng2) {
  const R = 6371;
  const toRad = (x) => x * Math.PI / 180;
  const dLat = toRad(lat2 - lat1);
  const dLng = toRad(lng2 - lng1);
  const a = Math.sin(dLat / 2) ** 2 +
    Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng / 2) ** 2;
  return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

// ========== 텔레그램 (서버 API 경유) ==========
// 봇 토큰은 프론트엔드에 절대 두지 않습니다. 서버(api/index.php 또는 server.js)가 대신 보냅니다.
async function sendTelegram(message) {
  if (!CONFIG.telegram || !CONFIG.telegram.enabled) return false;
  try {
    await api('/api/telegram', 'POST', { type: 'message', message });
    return true;
  } catch (e) {
    console.error('텔레그램 발송 실패', e);
    return false;
  }
}

/** 텔레그램 위치 핀 전송 (서버 API 경유) */
async function sendTelegramLocation(lat, lng) {
  if (!CONFIG.telegram || !CONFIG.telegram.enabled || lat == null || lng == null) return false;
  try {
    await api('/api/telegram', 'POST', { type: 'location', lat, lng });
    return true;
  } catch (e) {
    console.error('텔레그램 위치 발송 실패', e);
    return false;
  }
}

/** 신고 알림: 텍스트(지도 링크 포함) + 위치 핀 */
async function notifyReport(box, report) {
  const hasLoc = box.lat != null && box.lng != null;
  const gmap = hasLoc ? googleMapsPinUrl(box.lat, box.lng, box.name) : null;
  const kakao = hasLoc ? kakaoMapPinUrl(box.lat, box.lng) : null;

  let msg =
    `🚨 <b>제설제 부족 신고</b>\n` +
    `━━━━━━━━━━━━━━━━\n` +
    `📦 <b>관리번호</b>  <code>${box.id}</code>\n` +
    `🏷 <b>명칭</b>  ${box.name || '-'}\n` +
    `📍 <b>주소</b>  ${box.address || (hasLoc ? '좌표 등록됨' : '위치 미등록')}\n`;

  if (hasLoc) {
    msg +=
      `🗺 <b>좌표</b>  ${box.lat.toFixed(5)}, ${box.lng.toFixed(5)}\n` +
      `\n` +
      `🔗 <a href="${gmap}">Google 지도에서 보기</a>\n` +
      `🔗 <a href="${kakao}">카카오맵에서 보기</a>\n`;
  } else {
    msg += `\n⚠️ 위치가 아직 등록되지 않았습니다.\n`;
  }

  msg +=
    `\n⏰ <b>신고시각</b>  ${formatDate(report.createdAt)}\n` +
    `━━━━━━━━━━━━━━━━\n` +
    `대시보드에서 부족 목록·경로를 확인하세요.`;

  const textOk = await sendTelegram(msg);
  if (hasLoc) {
    await sendTelegramLocation(box.lat, box.lng);
  }
  return textOk;
}

// ========== 유틸 ==========
function getBoxIdFromUrl() {
  const params = new URLSearchParams(window.location.search);
  return params.get('id') || params.get('box') || null;
}

function formatDate(iso) {
  if (!iso) return '-';
  const d = new Date(iso);
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  const h = String(d.getHours()).padStart(2, '0');
  const min = String(d.getMinutes()).padStart(2, '0');
  return `${y}-${m}-${day} ${h}:${min}`;
}

function showToast(msg, duration = 2500) {
  let el = document.querySelector('.toast');
  if (!el) {
    el = document.createElement('div');
    el.className = 'toast';
    document.body.appendChild(el);
  }
  el.textContent = msg;
  el.classList.add('show');
  setTimeout(() => el.classList.remove('show'), duration);
}

function getCurrentPosition() {
  return new Promise((resolve, reject) => {
    if (!navigator.geolocation) {
      reject(new Error('이 브라우저는 위치 서비스를 지원하지 않습니다.'));
      return;
    }
    navigator.geolocation.getCurrentPosition(
      (pos) => resolve({
        lat: pos.coords.latitude,
        lng: pos.coords.longitude,
        accuracy: pos.coords.accuracy
      }),
      (err) => {
        let msg = '위치를 가져올 수 없습니다.';
        if (err.code === 1) msg = '위치 권한이 거부되었습니다. 브라우저 설정에서 허용해 주세요.';
        else if (err.code === 2) msg = '위치 정보를 사용할 수 없습니다.';
        else if (err.code === 3) msg = '위치 요청 시간이 초과되었습니다.';
        reject(new Error(msg));
      },
      { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 }
    );
  });
}

function getBaseUrl() {
  const saved = localStorage.getItem(STORAGE_KEY_BASEURL);
  if (saved && saved.trim()) return saved.trim().replace(/\/$/, '');
  if (CONFIG.baseUrl && CONFIG.baseUrl.trim()) {
    return CONFIG.baseUrl.trim().replace(/\/$/, '');
  }
  if (window.location.protocol === 'http:' || window.location.protocol === 'https:') {
    let path = window.location.pathname;
    path = path.replace(/\/pages\/[^/]*$/, '');
    path = path.replace(/\/index\.html$/, '');
    path = path.replace(/\/$/, '') || '';
    return window.location.origin + path;
  }
  return '';
}

function setBaseUrl(url) {
  localStorage.setItem(STORAGE_KEY_BASEURL, (url || '').trim().replace(/\/$/, ''));
}

function buildBoxUrl(boxId) {
  const base = getBaseUrl();
  if (!base) {
    return `https://EXAMPLE.com/pages/box.html?id=${encodeURIComponent(boxId)}`;
  }
  return `${base}/pages/box.html?id=${encodeURIComponent(boxId)}`;
}

function isValidPublicUrl(url) {
  if (!url) return false;
  try {
    const u = new URL(url);
    return u.protocol === 'http:' || u.protocol === 'https:';
  } catch {
    return false;
  }
}
