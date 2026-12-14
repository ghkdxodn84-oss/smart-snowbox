/**
 * 지도 공통 도구 (관제·통합 상황판 공용)
 */
const esc = s => String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const fmtKm = m => ((m || 0) / 1000).toFixed(1) + 'km';
const fmtT = iso => iso ? new Date(iso).toLocaleString('ko-KR', { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false }) : '-';
const fmtDur = (a, b) => { const s = Math.max(0, Math.floor((Date.parse(b) - Date.parse(a)) / 1000)); return Math.floor(s / 3600) + '시간 ' + Math.floor(s % 3600 / 60) + '분'; };

function orgInfo(key) {
  return (CONFIG.orgs || []).find(o => o.key === key) || { key: '', label: '미지정', color: '#555' };
}
function orgOptions(selected, withEmpty) {
  return (withEmpty ? '<option value="">소관 선택</option>' : '') +
    CONFIG.orgs.map(o => `<option value="${o.key}"${o.key === selected ? ' selected' : ''}>${esc(o.label)}</option>`).join('');
}

// 지도 + V-World/OSM 배경 (V-World 타일이 계속 실패하면 OSM 으로 자동 전환)
function initBaseMap(elId, center, zoom) {
  const map = L.map(elId).setView(center || [37.4563, 126.7052], zoom || 11);
  const v = L.tileLayer(`https://api.vworld.kr/req/wmts/1.0.0/${CONFIG.vworldApiKey}/Base/{z}/{y}/{x}.png`, { attribution: '&copy; VWorld', maxZoom: 19 });
  const o = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap', maxZoom: 19 });
  let err = 0;
  v.on('tileerror', () => { if (++err > 8 && map.hasLayer(v)) { map.removeLayer(v); o.addTo(map); } });
  v.addTo(map);
  L.control.layers({ 'V-World': v, 'OpenStreetMap': o }).addTo(map);
  return map;
}

// ---- 기하 ----
function distM(a, b) {
  const R = 6371000, rad = Math.PI / 180;
  const dl = (b[0] - a[0]) * rad, dn = (b[1] - a[1]) * rad;
  const h = Math.sin(dl / 2) ** 2 + Math.cos(a[0] * rad) * Math.cos(b[0] * rad) * Math.sin(dn / 2) ** 2;
  return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
}
function lineLengthM(pts) { let t = 0; for (let i = 1; i < pts.length; i++) t += distM(pts[i - 1], pts[i]); return t; }
function bearingDeg(a, b) {
  const rad = Math.PI / 180, y = Math.sin((b[1] - a[1]) * rad) * Math.cos(b[0] * rad);
  const x = Math.cos(a[0] * rad) * Math.sin(b[0] * rad) - Math.sin(a[0] * rad) * Math.cos(b[0] * rad) * Math.cos((b[1] - a[1]) * rad);
  return (Math.atan2(y, x) / rad + 360) % 360;
}
// 점이 너무 많으면 모양을 유지한 채 줄임 (Douglas-Peucker, tolM = 허용 오차 m)
function simplifyPts(pts, tolM) {
  if (pts.length < 3) return pts.slice();
  const lat0 = pts[0][0], kx = 111320 * Math.cos(lat0 * Math.PI / 180), ky = 110540;
  const P = pts.map(p => [p[1] * kx, p[0] * ky]);
  const keep = new Uint8Array(pts.length); keep[0] = keep[pts.length - 1] = 1;
  const stack = [[0, pts.length - 1]];
  while (stack.length) {
    const [a, b] = stack.pop(); let max = 0, idx = -1;
    const dx = P[b][0] - P[a][0], dy = P[b][1] - P[a][1], len2 = dx * dx + dy * dy;
    for (let i = a + 1; i < b; i++) {
      let t = len2 ? ((P[i][0] - P[a][0]) * dx + (P[i][1] - P[a][1]) * dy) / len2 : 0; t = Math.max(0, Math.min(1, t));
      const ex = P[a][0] + t * dx - P[i][0], ey = P[a][1] + t * dy - P[i][1], d = Math.sqrt(ex * ex + ey * ey);
      if (d > max) { max = d; idx = i; }
    }
    if (max > tolM && idx > 0) { keep[idx] = 1; stack.push([a, idx], [idx, b]); }
  }
  return pts.filter((_, i) => keep[i]);
}
const r5 = p => [Math.round(p[0] * 1e5) / 1e5, Math.round(p[1] * 1e5) / 1e5];

// 구간 목록 (예전 형식 노선은 points 하나를 구간 하나로)
function segmentsOf(route) {
  if (route.segments && route.segments.length) return route.segments;
  return [{ name: '전체', points: route.points || [] }];
}
function routeLengthM(route) { return segmentsOf(route).reduce((t, s) => t + lineLengthM(s.points), 0); }

// 진행 방향 화살표 (every m 마다)
function arrowsAlong(pts, everyM, color, layer) {
  let acc = everyM / 2;
  for (let i = 1; i < pts.length; i++) {
    const d = distM(pts[i - 1], pts[i]);
    acc -= d;
    if (acc <= 0) {
      const ic = L.divIcon({ className: '', iconSize: [14, 14], iconAnchor: [7, 7],
        html: `<div style="transform:rotate(${bearingDeg(pts[i - 1], pts[i]).toFixed(0)}deg);color:${color};font-size:13px;line-height:14px;text-align:center;text-shadow:0 0 2px #fff,0 0 2px #fff">▲</div>` });
      L.marker(pts[i], { icon: ic, interactive: false, keyboard: false }).addTo(layer);
      acc = everyM;
    }
  }
}

// 운행 궤적: 주행(파랑)/살포(주황) 구간 분리
function drawTrack(track, layer, w) {
  let seg = [track[0]], sp = track[0][3];
  const flush = () => { if (seg.length > 1) L.polyline(seg.map(p => [p[0], p[1]]), { color: sp ? '#e67e22' : '#1F4E79', weight: sp ? w + 2 : w, opacity: .9 }).addTo(layer); };
  for (let i = 1; i < track.length; i++) {
    const p = track[i];
    if (p[3] !== sp) { seg.push(p); flush(); sp = p[3]; seg = [p]; } else seg.push(p);
  }
  flush();
}

// 도로 따라가기: 두 점 사이를 도로를 따라 잇는 경로 (공개 OSRM 서버). 실패하면 null
async function snapLeg(a, b) {
  const url = `https://router.project-osrm.org/route/v1/driving/${a[1]},${a[0]};${b[1]},${b[0]}?overview=full&geometries=geojson`;
  const ctl = new AbortController(); const to = setTimeout(() => ctl.abort(), 8000);
  try {
    const res = await fetch(url, { signal: ctl.signal });
    if (!res.ok) return null;
    const j = await res.json();
    if (!j.routes || !j.routes[0]) return null;
    return j.routes[0].geometry.coordinates.map(c => [c[1], c[0]]);
  } catch (e) { return null; } finally { clearTimeout(to); }
}
