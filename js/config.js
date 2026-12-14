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

  // 서버 연결 방식
  //   "php"  : 카페24에 올려서 쓸 때 (api/index.php)
  //   "node" : PC에서 node server.js 로 돌릴 때
  apiMode: "php",

  // 텔레그램 알림
  // ⚠️ 봇 토큰/채팅ID는 여기에 두지 않습니다 (브라우저에 노출되기 때문).
  // 서버(카페24는 api/secret.php, 로컬은 환경변수)가 대신 텔레그램으로 전송합니다.
  telegram: {
    enabled: true
  },

  // 제설 소관 기관 (노선·차량 구분용). key 는 서버와 같아야 하므로 바꾸지 마세요(이름·색만 변경 가능)
  orgs: [
    { key: "gu",  label: "구청",         color: "#2E75B6" },
    { key: "efz", label: "경제청",       color: "#8e44ad" },
    { key: "cbd", label: "종합건설본부", color: "#16a085" },
    { key: "etc", label: "기타",         color: "#7f8c8d" }
  ],

  // QR / 관리번호 설정
  boxIdPrefix: "ICN",
  baseUrl: "",

  appName: "인천시 스마트 제설함",
  version: "0.3.0"
};
