# 인천시 스마트 제설함 실시간 관리 시스템 (v0.3.0)

대회 출품용 프로토타입 — GitHub Pages(프론트) + Cloudflare Workers(텔레그램 토큰 보호용 프록시)

## 이번 버전에서 바뀐 점

1. **시민 신고 화면 개편** (`pages/box.html`)
   - 진입 즉시 큰 신고 버튼만 강조, 확인 팝업 없이 원터치 신고
   - 신고 후 "신고해주셔서 감사합니다! 최대한 빨리 채워드릴게요" 감사 메시지
   - 10분 내 재신고 시 중복 알림 방지 (버튼 대신 "이미 접수됨" 안내)
   - 위치등록/보충완료 같은 관리자 기능은 "관리자·작업자이신가요?" 클릭 시에만 펼쳐짐
2. **텔레그램 봇 토큰 노출 문제 해결**
   - 기존: `js/config.js`에 봇 토큰이 그대로 있어 브라우저에서 누구나 확인 가능했음
   - 변경: 토큰은 Cloudflare Worker(서버) 환경변수에만 저장. 프론트는 Worker 주소만 알고 있고, Worker가 대신 텔레그램에 전송.

## 배포 순서

### 1) GitHub Pages (프론트엔드)
1. 이 폴더 전체를 새 GitHub 저장소에 push
2. 저장소 Settings → Pages → Branch를 `main` / `(root)`로 설정 → Save
3. 몇 분 후 `https://본인아이디.github.io/저장소이름/` 로 접속 가능

### 2) Cloudflare Workers (텔레그램 프록시, 무료)
`worker-telegram-proxy.js` 파일 상단 주석에 5단계로 정리해뒀어요. 요약:
1. https://dash.cloudflare.com 무료 가입
2. Workers & Pages → Create Worker → 이름 예: `snowbox-telegram-proxy`
3. `worker-telegram-proxy.js` 내용을 그대로 붙여넣고 Deploy
4. Settings → Variables에 **Secret**으로 추가
   - `BOT_TOKEN` = 텔레그램 봇 토큰
   - `CHAT_ID` = 알림 받을 채팅 ID
5. 배포된 주소(예: `https://snowbox-telegram-proxy.본인아이디.workers.dev`)를
   `js/config.js`의 `telegram.notifyEndpoint`에 붙여넣고 다시 GitHub에 push

> 참고: `ALLOWED_ORIGIN`을 본인 GitHub Pages 주소로 바꿔두면, 다른 사이트에서
> 이 프록시를 도용해 텔레그램을 스팸하는 것도 막을 수 있습니다 (선택사항).

### 3) QR 생성
`pages/qr-print.html`에서 배포된 GitHub Pages 주소를 "사이트 주소"에 입력하고 QR을 생성/인쇄하면 됩니다. (기존과 동일)

## 폴더 구조

```
(저장소 루트)/
├── index.html
├── README.md
├── worker-telegram-proxy.js   # Cloudflare Worker에 붙여넣을 코드
├── css/style.css
├── js/config.js               # 봇 토큰 없음, Worker 주소만 있음
├── js/storage.js
└── pages/
    ├── box.html                # 시민 QR 스캔 → 신고 (이번에 전면 개편)
    ├── dashboard.html
    ├── qr-print.html
    └── register.html
```

## 정리된 파일
기존 `pages/report.html`, `pages/refill.html`은 `box.html` 안에 같은 기능이
이미 들어있는 중복 파일이라 이번 배포본에서는 제외했습니다. (필요하면 언제든 복원 가능)

## 다음 개선 후보
- 관리자 기능에 최소한의 PIN 잠금 추가 (지금은 UI만 숨겨진 상태, 진짜 인증은 아님)
- 신고 시 사진 첨부 기능
- 대시보드에 "제설재 부족 지속 시간" 표시 (몇 시간째 방치됐는지)
