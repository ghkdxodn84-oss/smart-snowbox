/**
 * 텔레그램 봇 토큰을 숨기기 위한 Cloudflare Worker 프록시
 *
 * 역할: GitHub Pages(정적 사이트)에서 이 Worker로 신고 내용을 보내면,
 *       Worker가 서버(Cloudflare)에만 저장된 비밀 토큰으로 텔레그램에 대신 전송합니다.
 *       프론트엔드 코드에는 봇 토큰이 절대 들어가지 않습니다.
 *
 * ===== 배포 방법 (5분) =====
 * 1. https://dash.cloudflare.com 가입 (무료, 신용카드 불필요)
 * 2. 왼쪽 메뉴 "Workers & Pages" → "Create" → "Create Worker"
 * 3. 이름 예: snowbox-telegram-proxy → 이 파일 내용을 그대로 붙여넣고 "Deploy"
 * 4. Worker 설정 → "Settings" → "Variables" → 아래 2개를 "Secret"으로 추가
 *      BOT_TOKEN   = 텔레그램 봇 토큰
 *      CHAT_ID     = 알림 받을 채팅 ID
 * 5. Worker 설정 → "Settings" → "Triggers"에서 배포된 URL 확인
 *      예: https://snowbox-telegram-proxy.본인아이디.workers.dev
 * 6. 이 URL을 js/config.js 의 notifyEndpoint 에 붙여넣기
 *
 * ===== 허용 도메인 제한 (선택, 권장) =====
 * ALLOWED_ORIGIN 값을 본인의 GitHub Pages 주소로 바꾸면
 * 다른 사이트에서 이 프록시를 도용해 쓰는 것을 막을 수 있습니다.
 */

const ALLOWED_ORIGIN = '*'; // 배포 후 예: 'https://본인아이디.github.io'

export default {
  async fetch(request, env) {
    // CORS preflight 처리
    if (request.method === 'OPTIONS') {
      return new Response(null, { headers: corsHeaders() });
    }

    if (request.method !== 'POST') {
      return json({ ok: false, error: 'POST만 허용됩니다' }, 405);
    }

    let body;
    try {
      body = await request.json();
    } catch {
      return json({ ok: false, error: '잘못된 요청 형식' }, 400);
    }

    const { type, message, lat, lng } = body;

    if (!env.BOT_TOKEN || !env.CHAT_ID) {
      return json({ ok: false, error: '서버에 BOT_TOKEN/CHAT_ID가 설정되지 않았습니다' }, 500);
    }

    try {
      if (type === 'message') {
        if (!message) return json({ ok: false, error: 'message가 필요합니다' }, 400);
        const res = await fetch(`https://api.telegram.org/bot${env.BOT_TOKEN}/sendMessage`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            chat_id: env.CHAT_ID,
            text: message,
            parse_mode: 'HTML',
            disable_web_page_preview: false
          })
        });
        return json({ ok: res.ok }, res.ok ? 200 : 502);
      }

      if (type === 'location') {
        if (lat == null || lng == null) return json({ ok: false, error: 'lat/lng이 필요합니다' }, 400);
        const res = await fetch(`https://api.telegram.org/bot${env.BOT_TOKEN}/sendLocation`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ chat_id: env.CHAT_ID, latitude: lat, longitude: lng })
        });
        return json({ ok: res.ok }, res.ok ? 200 : 502);
      }

      return json({ ok: false, error: '알 수 없는 type' }, 400);
    } catch (e) {
      return json({ ok: false, error: String(e) }, 500);
    }
  }
};

function corsHeaders() {
  return {
    'Access-Control-Allow-Origin': ALLOWED_ORIGIN,
    'Access-Control-Allow-Methods': 'POST, OPTIONS',
    'Access-Control-Allow-Headers': 'Content-Type'
  };
}

function json(data, status = 200) {
  return new Response(JSON.stringify(data), {
    status,
    headers: { 'Content-Type': 'application/json', ...corsHeaders() }
  });
}
