// CloudFront Function（viewer-request）: フロント用。Terraform が templatefile で値を埋め込む。
// 1. 公開前のベーシック認証（変数 front_basic_auth が空なら何もしない）
//    値は GitHub Secrets → Terraform 変数で渡し、リポジトリには書かない
// 2. ディレクトリ形式の URL を index.html に読み替える
//   /           → /index.html（default_root_object でも処理される）
//   /about/     → /about/index.html
//   /about      → /about/index.html（拡張子がないパス）
var BASIC_AUTH = '${basic_auth}';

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
  if (uri.endsWith('/')) {
    request.uri = uri + 'index.html';
  } else if (uri.split('/').pop().indexOf('.') === -1) {
    request.uri = uri + '/index.html';
  }
  return request;
}
