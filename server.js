/**
 * 로컬 데모용 정적 파일 서버 + 공유 데이터 API
 * (같은 Wi-Fi의 폰/PC가 같은 boxes/reports를 보게 하기 위함 — localStorage는 기기별로 분리되서 안됨)
 */
const https = require('https');
const http = require('http');
const fs = require('fs');
const path = require('path');

const ROOT = __dirname;
const DATA_FILE = path.join(__dirname, 'data.json');
// Render 등 호스팅은 PORT 환경변수로 포트를 지정해줌. 로컬 실행 시엔 인자나 8080 사용.
const PORT = process.env.PORT ? parseInt(process.env.PORT, 10) : (process.argv[2] ? parseInt(process.argv[2], 10) : 8080);
// 로컬(PC)에서는 위치정보(Geolocation) API가 HTTPS(또는 localhost)에서만 동작해서 자체 서명 인증서를 씀.
// 호스팅 플랫폼(Render 등)은 TLS를 자기들이 처리해서 우리 앱에는 평문 HTTP로 넘겨주므로, 그럴 땐 그냥 HTTP로 켬.
// (key.pem/cert.pem은 openssl로 미리 생성해둔 로컬 전용 인증서 — 배포용 아님)
const USE_LOCAL_HTTPS = !process.env.PORT;

// 텔레그램 봇 토큰/채팅ID — 환경변수로만 받음 (코드에 하드코딩 금지: 저장소가 공개되면 그대로 유출됨)
const TELEGRAM_BOT_TOKEN = process.env.TELEGRAM_BOT_TOKEN || '';
const TELEGRAM_CHAT_ID = process.env.TELEGRAM_CHAT_ID || '';

// 정적 파일로 절대 내려주면 안 되는 것들 (서버 코드, 인증서 개인키, 데이터 파일 등)
const STATIC_DENY = new Set(['server.js', 'key.pem', 'cert.pem', 'data.json']);

const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.png': 'image/png',
  '.svg': 'image/svg+xml'
};

function loadData() {
  try { return JSON.parse(fs.readFileSync(DATA_FILE, 'utf-8')); }
  catch { return { boxes: [], reports: [], seq: 0 }; }
}
function saveData(data) {
  fs.writeFileSync(DATA_FILE, JSON.stringify(data, null, 2));
}

function sendJson(res, status, body) {
  const buf = Buffer.from(JSON.stringify(body));
  res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Content-Length': buf.length });
  res.end(buf);
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    let chunks = [];
    req.on('data', c => chunks.push(c));
    req.on('end', () => {
      if (!chunks.length) return resolve({});
      try { resolve(JSON.parse(Buffer.concat(chunks).toString('utf-8'))); }
      catch (e) { reject(e); }
    });
    req.on('error', reject);
  });
}

async function handleApi(req, res, url) {
  const data = loadData();

  if (url.pathname === '/api/boxes' && req.method === 'GET') {
    return sendJson(res, 200, data.boxes);
  }

  if (url.pathname === '/api/boxes' && req.method === 'POST') {
    const box = await readBody(req);
    const now = new Date().toISOString();
    const idx = data.boxes.findIndex(b => b.id === box.id);
    if (idx >= 0) {
      data.boxes[idx] = { ...data.boxes[idx], ...box, updatedAt: now };
    } else {
      data.boxes.push({ ...box, status: box.status || 'unregistered', createdAt: now, updatedAt: now });
    }
    saveData(data);
    return sendJson(res, 200, data.boxes.find(b => b.id === box.id));
  }

  if (url.pathname === '/api/reports' && req.method === 'GET') {
    return sendJson(res, 200, data.reports);
  }

  if (url.pathname === '/api/reports' && req.method === 'POST') {
    const report = await readBody(req);
    const newReport = { id: 'R' + Date.now(), ...report, createdAt: new Date().toISOString(), resolved: false };
    data.reports.unshift(newReport);
    saveData(data);
    return sendJson(res, 200, newReport);
  }

  if (url.pathname === '/api/reports/resolve' && req.method === 'POST') {
    const { boxId } = await readBody(req);
    const now = new Date().toISOString();
    data.reports.forEach(r => {
      if (r.boxId === boxId && !r.resolved) { r.resolved = true; r.resolvedAt = now; }
    });
    saveData(data);
    return sendJson(res, 200, { ok: true });
  }

  if (url.pathname === '/api/seq/next' && req.method === 'POST') {
    data.seq = (data.seq || 0) + 1;
    saveData(data);
    return sendJson(res, 200, { seq: data.seq });
  }
  if (url.pathname === '/api/seq/peek' && req.method === 'GET') {
    return sendJson(res, 200, { seq: (data.seq || 0) + 1 });
  }

  if (url.pathname === '/api/seed' && req.method === 'POST') {
    const samples = [
      { id: 'ICN-2026-0001', name: '연수구 송도 센트럴파크 앞', lat: 37.3925, lng: 126.6392, status: 'ok', address: '인천 연수구 컨벤시아대로' },
      { id: 'ICN-2026-0002', name: '남동구 구월동 로터리', lat: 37.4485, lng: 126.7312, status: 'empty', address: '인천 남동구 구월동' },
      { id: 'ICN-2026-0003', name: '부평구 부평역 인근', lat: 37.4895, lng: 126.7245, status: 'ok', address: '인천 부평구 부평대로' },
      { id: 'ICN-2026-0004', name: '미추홀구 주안역 인근', lat: 37.4649, lng: 126.6805, status: 'empty', address: '인천 미추홀구 주안동' },
      { id: 'ICN-2026-0005', name: '계양구 계산역 인근', lat: 37.5432, lng: 126.7280, status: 'empty', address: '인천 계양구 계산동' }
    ];
    const now = new Date().toISOString();
    data.boxes = samples.map(b => ({ ...b, createdAt: now, updatedAt: now }));
    data.seq = 5;
    data.reports = [{ id: 'R' + Date.now(), boxId: 'ICN-2026-0002', createdAt: new Date(Date.now() - 3600000).toISOString(), resolved: false, note: '테스트 신고' }];
    saveData(data);
    return sendJson(res, 200, { ok: true });
  }

  if (url.pathname === '/api/clear' && req.method === 'POST') {
    saveData({ boxes: [], reports: [], seq: data.seq });
    return sendJson(res, 200, { ok: true });
  }

  if (url.pathname === '/api/telegram' && req.method === 'POST') {
    if (!TELEGRAM_BOT_TOKEN || !TELEGRAM_CHAT_ID) {
      return sendJson(res, 500, { error: 'TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID 환경변수가 설정되지 않았습니다' });
    }
    const body = await readBody(req);
    try {
      let tgUrl, tgBody;
      if (body.type === 'location' && body.lat != null && body.lng != null) {
        tgUrl = `https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/sendLocation`;
        tgBody = { chat_id: TELEGRAM_CHAT_ID, latitude: body.lat, longitude: body.lng };
      } else {
        tgUrl = `https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/sendMessage`;
        tgBody = { chat_id: TELEGRAM_CHAT_ID, text: body.message || '', parse_mode: 'HTML' };
      }
      const tgRes = await fetch(tgUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(tgBody)
      });
      const tgJson = await tgRes.json();
      return sendJson(res, tgRes.ok ? 200 : 502, tgJson);
    } catch (e) {
      return sendJson(res, 502, { ok: false, error: e.message });
    }
  }

  sendJson(res, 404, { error: 'not found' });
}

function serveStatic(req, res, pathname) {
  let filePath = path.join(ROOT, decodeURIComponent(pathname));
  if (pathname === '/') filePath = path.join(ROOT, 'index.html');
  const rel = path.relative(ROOT, filePath);
  if (rel.startsWith('..') || path.isAbsolute(rel) || STATIC_DENY.has(rel) || rel.split(path.sep)[0].startsWith('.')) {
    res.writeHead(403, { 'Content-Type': 'text/plain' });
    return res.end('Forbidden');
  }
  fs.readFile(filePath, (err, content) => {
    if (err) {
      res.writeHead(404, { 'Content-Type': 'text/plain' });
      return res.end('Not found');
    }
    const ext = path.extname(filePath);
    res.writeHead(200, { 'Content-Type': MIME[ext] || 'application/octet-stream', 'Cache-Control': 'no-store' });
    res.end(content);
  });
}

function handleRequest(req, res) {
  const url = new URL(req.url, `https://${req.headers.host}`);
  if (url.pathname.startsWith('/api/')) {
    handleApi(req, res, url).catch(err => sendJson(res, 500, { error: err.message }));
  } else {
    serveStatic(req, res, url.pathname);
  }
}

const server = USE_LOCAL_HTTPS
  ? https.createServer({
      key: fs.readFileSync(path.join(__dirname, 'key.pem')),
      cert: fs.readFileSync(path.join(__dirname, 'cert.pem'))
    }, handleRequest)
  : http.createServer(handleRequest);

server.listen(PORT, '0.0.0.0', () => {
  const scheme = USE_LOCAL_HTTPS ? 'https' : 'http';
  console.log(`서버 실행 중: ${scheme}://0.0.0.0:${PORT}` + (USE_LOCAL_HTTPS ? ` (자체 서명 인증서 — 브라우저 경고는 '고급 > 계속 진행'으로 통과)` : ''));
});
