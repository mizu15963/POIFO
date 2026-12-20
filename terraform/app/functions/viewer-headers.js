// CloudFront Function（viewer-request）: API 用と管理画面用の CloudFront で1つずつ作る。Terraform が templatefile で値を埋め込む。
//   x-poifo-viewer-host: その CloudFront の別名（api.<domain> / admin.<domain>）。Terraform が埋め込む固定値。
//     オリジンへの Host はオリジン名（origin.<domain>）になるため、nginx・アプリはこのヘッダーで api と admin を振り分ける。
//     閲覧者が送った Host ヘッダーは使わない（API 用の CloudFront 経由で admin. のルートに入り、管理画面用の WAF の IP 制限を避けられないように）。
//   x-poifo-viewer-ip: 閲覧者の IP アドレス（ポートなし。IPv6 もそのまま）。
//     ポストバックの送信元確認や回数制限に使う。LB を挟んでも変わらない。
// 閲覧者が同名のヘッダーを送ってきても、ここで必ず上書きされる。
//
// 成果通知の受け口（/postback/<秘密の文字列>/<受け口>/...）は、受け口ごとの許可 IP 以外を 404 で返す（API 用だけ）。
//   WAF（定額プラン Free）ではパスごとの IP 制限ができないため、ここで止めてアプリまで届かせない。
//   アプリ側の確認（VerifyPostbackSource）も残すので二重になる。ここで止めた分はアプリの受信ログ・通知には残らない。
//   許可 IP は GitHub Secret → Terraform 変数で渡す（リポジトリには書かない）。受け口が一覧にない・許可 IP が空なら全て 404。
//
// メンテナンス中（変数 maintenance_mode が true、API 用だけ）は、オリジンへ渡さずにここで応答する。
//   成果通知（/postback/）と、メンテ画面が終了予定時刻を読む /v1/maintenance は通す（サーバが動いていれば答える）。
//   会員 API（/v1/ など）は JSON の 503。フロントの src/lib/api.ts が 503 を受けてメンテ画面へ移る。
//     フロントは Cookie 付きで別オリジンから呼ぶので、CORS のヘッダーもここで付ける（付けないとブラウザが 503 を読めない）。
//   LINE ログインなど画面のリクエストは、フロントのメンテ画面へリダイレクトする。
var VIEWER_HOST = '${viewer_host}';
var POSTBACK_SOURCES = ${postback_sources};
var MAINTENANCE = ${maintenance};
var FRONT_ORIGIN = '${front_origin}';

function handler(event) {
  var request = event.request;
  var ip = event.viewer.ip;

  if (POSTBACK_SOURCES !== null) {
    var source = postbackSource(request.uri);
    if (source !== null && !allowed(source, ip)) {
      return { statusCode: 404, statusDescription: 'Not Found', headers: { 'cache-control': { value: 'no-store' } } };
    }
  }

  if (MAINTENANCE && postbackSource(request.uri) === null && !isMaintenanceApi(request.uri)) {
    return maintenanceResponse(request);
  }

  request.headers['x-poifo-viewer-host'] = { value: VIEWER_HOST };
  request.headers['x-poifo-viewer-ip'] = { value: ip };
  return request;
}

// /postback/ 配下なら受け口の名前（3つ目の区切り。なければ ''）、それ以外は null。
// アプリ（Laravel）は URL デコードしたパスで振り分けるので、デコード・小文字化・連続する / をまとめてから見る
function postbackSource(uri) {
  var path = uri;
  try {
    path = decodeURIComponent(uri);
  } catch (e) {
    // 壊れたエンコードはそのまま見る
  }
  path = path.toLowerCase().replace(/\/+/g, '/');
  if (path !== '/postback' && path.indexOf('/postback/') !== 0) {
    return null;
  }
  var parts = path.split('/'); // ['', 'postback', <秘密の文字列>, <受け口>, ...]
  return parts.length > 3 ? parts[3] : '';
}

function isMaintenanceApi(uri) {
  return uri.replace(/\/+/g, '/').replace(/\/$/, '') === '/v1/maintenance';
}

function maintenanceResponse(request) {
  var origin = request.headers.origin ? request.headers.origin.value : '';
  var headers = { 'cache-control': { value: 'no-store' } };
  if (origin === FRONT_ORIGIN) {
    headers['access-control-allow-origin'] = { value: FRONT_ORIGIN };
    headers['access-control-allow-credentials'] = { value: 'true' };
    headers.vary = { value: 'Origin' };
  }

  // CORS のプリフライト（POST など）。通さないとブラウザが本体のリクエストを送らず、503 を受け取れない
  if (request.method === 'OPTIONS' && origin === FRONT_ORIGIN) {
    var asked = request.headers['access-control-request-headers'];
    headers['access-control-allow-methods'] = { value: 'GET, POST, PUT, PATCH, DELETE' };
    if (asked) {
      headers['access-control-allow-headers'] = { value: asked.value };
    }
    headers['access-control-max-age'] = { value: '60' };
    return { statusCode: 204, statusDescription: 'No Content', headers: headers };
  }

  var accept = request.headers.accept ? request.headers.accept.value : '';
  var isApi = request.uri.indexOf('/v1/') === 0 || request.uri.indexOf('/sanctum/') === 0;
  if (!isApi && request.method === 'GET' && accept.indexOf('text/html') !== -1) {
    headers.location = { value: FRONT_ORIGIN + '/maintenance/' };
    return { statusCode: 302, statusDescription: 'Found', headers: headers };
  }

  headers['content-type'] = { value: 'application/json' };
  headers['retry-after'] = { value: '600' };
  return {
    statusCode: 503,
    statusDescription: 'Service Unavailable',
    headers: headers,
    body: { encoding: 'text', data: '{"message":"Service Unavailable","maintenance":true}' },
  };
}

function allowed(source, ip) {
  if (!Object.prototype.hasOwnProperty.call(POSTBACK_SOURCES, source)) {
    return false;
  }
  var cidrs = POSTBACK_SOURCES[source];
  if (!Array.isArray(cidrs)) {
    return false;
  }
  for (var i = 0; i < cidrs.length; i++) {
    if (inCidr(ip, cidrs[i])) {
      return true;
    }
  }
  return false;
}

function inCidr(ip, cidr) {
  var slash = cidr.indexOf('/');
  var base = slash === -1 ? cidr : cidr.substring(0, slash);
  var a = toBits(ip);
  var b = toBits(base);
  if (a === null || b === null || a.length !== b.length) {
    return false;
  }
  var bits = slash === -1 ? a.length : parseInt(cidr.substring(slash + 1), 10);
  if (isNaN(bits) || bits < 0 || bits > a.length) {
    return false;
  }
  return a.substring(0, bits) === b.substring(0, bits);
}

// IP アドレスを 0/1 の文字列にする（IPv4 は32文字、IPv6 は128文字）。読めなければ null
function toBits(ip) {
  var out = '';
  var i;
  if (ip.indexOf(':') === -1) {
    var octets = ip.split('.');
    if (octets.length !== 4) {
      return null;
    }
    for (i = 0; i < 4; i++) {
      var n = /^\d{1,3}$/.test(octets[i]) ? parseInt(octets[i], 10) : -1;
      if (n < 0 || n > 255) {
        return null;
      }
      out += pad(n.toString(2), 8);
    }
    return out;
  }
  var halves = ip.toLowerCase().split('::');
  if (halves.length > 2) {
    return null;
  }
  var head = halves[0] === '' ? [] : halves[0].split(':');
  var tail = halves.length === 2 && halves[1] !== '' ? halves[1].split(':') : [];
  var missing = 8 - head.length - tail.length;
  if ((halves.length === 1 && missing !== 0) || (halves.length === 2 && missing < 1)) {
    return null;
  }
  var groups = head;
  for (i = 0; halves.length === 2 && i < missing; i++) {
    groups = groups.concat(['0']);
  }
  groups = groups.concat(tail);
  for (i = 0; i < 8; i++) {
    if (!/^[0-9a-f]{1,4}$/.test(groups[i])) {
      return null;
    }
    out += pad(parseInt(groups[i], 16).toString(2), 16);
  }
  return out;
}

function pad(s, len) {
  while (s.length < len) {
    s = '0' + s;
  }
  return s;
}
