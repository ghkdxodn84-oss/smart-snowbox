# 인천시 스마트 제설함 실시간 관리 시스템 (v0.5.0)

대회 출품용 프로토타입 — 카페24 일반 웹호스팅(PHP) + GitHub Actions 자동 배포

- 앱: `https://htwoo6470.mycafe24.com/snowbox/`
- 보고용 페이지: `https://htwoo6470.mycafe24.com/snowbox/report/`

## 구조
- 프론트: `index.html`, `pages/`, `js/`, `css/` (정적)
- 서버 API: `api/index.php` (PHP, JSON 파일 저장 `api/data/`)
- 로컬 개발용 Node 서버: `server.js` (카페24에는 올라가지 않음). 이 경우 `js/config.js`의 `apiMode`를 `"node"`로 바꿔 사용

## 배포 (main 브랜치에 push/merge 하면 자동)
GitHub 저장소 Settings → Secrets and variables → Actions 에 등록:

| Secrets | 설명 |
|---|---|
| `FTP_SERVER` / `FTP_USERNAME` / `FTP_PASSWORD` | 카페24 FTP 정보 (체비지와 동일) |
| `TELEGRAM_BOT_TOKEN` / `TELEGRAM_CHAT_ID` | 텔레그램 알림 (서버에서만 사용, 브라우저에 노출되지 않음) |
| `SNOWBOX_ADMIN_KEY` | 테스트 데이터 넣기/전체 초기화에 필요한 관리자 키 (직접 정한 문자열) |

선택: Variables `FTP_SERVER_DIR` (기본 `./snowbox/`)

## 참고
- `api/data/`에 저장이 안 되면 카페24 FTP에서 해당 폴더 권한을 707로 변경
- V-World 키는 `js/config.js`의 `vworldApiKey` (발급 시 도메인 `htwoo6470.mycafe24.com` 등록)

## 제설차 운행 관리 (v0.6.0)
- `pages/fleet.html` 관제(실시간 위치 / 노선 그리기 / 운행 기록·궤적 / 차량·운전자 등록)
- `pages/driver.html` 운전자 폰용(이름·차량 선택 → 운행 시작 → 10초마다 GPS 전송, 살포 시작/중지, 종료)
- 노선·차량 등록/삭제, 기록 삭제는 관리자 키(`SNOWBOX_ADMIN_KEY`) 필요. 운행 시작/위치 전송은 키 없이 가능
- 현재는 PHP 모드(카페24) 전용 기능입니다

## v0.7.0 — 노선 편집기·통합 상황판
- 노선 = 소관 기관 + 담당 호차 + 여러 구간. 지도에서 점을 찍으면 도로를 따라 자동으로 이어짐(공개 OSRM 서버, 구간별로 끄고 직선 모드 가능). 점 끌어서 이동, 마지막 점 취소, 구간 순서 변경
- 운행 기록 → "이 운행 경로를 노선으로 저장"
- `pages/overview.html` 통합 상황판: 제설함 + 기관별 노선 + 실시간 호차 위치, 레이어·기관 필터
- 차량 등록에 호차(1호차…)·소관 기관 추가
