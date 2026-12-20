// CloudFront Function（viewer-request）: フロント用。Terraform が templatefile で値を埋め込む。
// 1. 公開前のベーシック認証（変数 front_basic_auth が空なら何もしない）
//    値は GitHub Secrets → Terraform 変数で渡し、リポジトリには書かない
// 2. メンテナンス中（変数 maintenance_mode が true）は、ページを /maintenance/ へ一時リダイレクトする
//    元のページは ?back= に付ける（メンテ画面の「再読み込みする」で戻る）。画像・CSS・JS など拡張子のあるファイルと、
//    メンテ画面・エラーページ自身はそのまま返す
// 3. ディレクトリ形式の URL を index.html に読み替える
//   /           → /index.html（default_root_object でも処理される）
//   /about/     → /about/index.html
//   /about      → /about/index.html（拡張子がないパス）
var BASIC_AUTH = '${basic_auth}';
var MAINTENANCE = ${maintenance};

function handler(event) {
  var request = event.request;

  if (BASIC_AUTH !== '') {
    var auth = request.headers.authorization;
    if (!auth || auth.value !== 'Basic ' + BASIC_AUTH) {
      return {
        statusCode: 401,
        statusDescription: 'Unauthorized',
        headers: {
          'www-authenticate': { value: 'Basic realm="poifo", charset="UTF-8"' },
          'cache-control': { value: 'no-store' },
        },
      };
    }
  }

  var uri = request.uri;
  if (MAINTENANCE && isPage(uri) && uri.indexOf('/maintenance/') !== 0) {
    var back = uri + queryString(request.querystring);
    return {
      statusCode: 302,
      statusDescription: 'Found',
      headers: {
        location: { value: '/maintenance/?back=' + encodeURIComponent(back) },
        'cache-control': { value: 'no-store' },
      },
    };
  }

  if (uri.endsWith('/')) {
    request.uri = uri + 'index.html';
  } else if (uri.split('/').pop().indexOf('.') === -1) {
    request.uri = uri + '/index.html';
  }
  return request;
}

// ページ（HTML）へのリクエストか。/ で終わる・拡張子がない・.html のもの（エラーページの /404.html・/500.html は除く）
function isPage(uri) {
  if (uri === '/404.html' || uri === '/500.html') {
    return false;
  }
  var last = uri.split('/').pop();
  return last === '' || last.indexOf('.') === -1 || last.endsWith('.html');
}

// event.request.querystring（オブジェクト）を ?a=1&b=2 の形に戻す。なければ ''
function queryString(qs) {
  var parts = [];
  for (var key in qs) {
    var v = qs[key];
    var values = v.multiValue ? v.multiValue : [v];
    for (var i = 0; i < values.length; i++) {
      parts.push(key + (values[i].value === '' ? '' : '=' + values[i].value));
    }
  }
  return parts.length ? '?' + parts.join('&') : '';
}
