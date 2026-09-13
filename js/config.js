/**
 * 스마트 제설함 관리 시스템 - 설정
 */

const CONFIG = {
  // true → Firebase 사용, false → localStorage (데모)
  USE_FIREBASE: false,

  firebaseConfig: {
    apiKey: "YOUR_API_KEY",
    authDomain: "YOUR_PROJECT.firebaseapp.com",
    projectId: "YOUR_PROJECT_ID",
    storageBucket: "YOUR_PROJECT.appspot.com",
    messagingSenderId: "YOUR_SENDER_ID",
    appId: "YOUR_APP_ID"
  },

  // V-World 지도 API 키
  vworldApiKey: "EA5AEA1E-570D-3DD6-8F4B-84F41CEA0C3E",

  // 텔레그램 알림
  // ⚠️ 봇 토큰/채팅ID는 더 이상 여기에 두지 않습니다 (브라우저에 노출되기 때문).
  // Cloudflare Worker 프록시를 통해서만 전송합니다.
  // worker/telegram-proxy.js 를 배포한 뒤, 그 주소를 아래 notifyEndpoint에 넣으세요.
  telegram: {
    enabled: true,
    notifyEndpoint: "/api/telegram" // 로컬 서버(server.js)가 대신 텔레그램으로 전송
  },

  // QR / 관리번호 설정
  boxIdPrefix: "ICN",
  baseUrl: "",

  appName: "인천시 스마트 제설함",
  version: "0.3.0"
};
