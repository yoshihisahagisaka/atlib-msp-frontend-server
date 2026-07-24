<?php
/**
 * atLIB インフラ運用サポート
 * Zabbix API ブリッジ (CORS プロキシ)
 *
 * フロントエンド (atlib_monthly_report.html) から呼ばれ、
 * ZabbixServer の /api_jsonrpc.php へリクエストをプロキシして返す。
 *
 * 配置先: /var/www/html/api-bridge.php
 */

/* ---- 設定 ---- */
define('ZABBIX_API_URL', 'https://zabbix.atlib.jp/api_jsonrpc.php');
define('GCP_PROJECT_ID', 'msp-zabbix');

/* ---- CORS ヘッダー ---- */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://topology.zabbix.atlib.jp');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error'=>'Method Not Allowed']); exit; }

/* ---- リクエスト取得 ---- */
$body = file_get_contents('php://input');
$req  = json_decode($body, true);
if (!$req) { http_response_code(400); echo json_encode(['error'=>'Invalid JSON']); exit; }

/* ---- 認証トークンを自動補完 ---- */
$authToken = _getAuthToken();
if ($authToken && empty($req['auth']) && $req['method'] !== 'user.login') {
    $req['auth'] = $authToken;
}

/* ---- Zabbix API へ転送 ---- */
$response = _zbxPost(json_encode($req));
echo $response;
exit;

/* ================================================
   ヘルパー関数
   ================================================ */

/**
 * セッションキャッシュから認証トークンを取得（なければ再ログイン）
 */
function _getAuthToken() {
    $cacheFile = sys_get_temp_dir() . '/atlib_zbx_token.cache';
    // キャッシュが6時間以内なら再利用
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 21600) {
        $token = trim(file_get_contents($cacheFile));
        if ($token) return $token;
    }
    // 再ログイン（認証情報はSecret Managerから取得。ソースコード・設定ファイルに平文で保持しない）
    $zabbixUser = _getSecret('zabbix-api-user');
    $zabbixPass = _getSecret('zabbix-api-password');
    if (!$zabbixUser || !$zabbixPass) return null;

    $loginPayload = json_encode([
        'jsonrpc' => '2.0',
        'method'  => 'user.login',
        'params'  => ['username' => $zabbixUser, 'password' => $zabbixPass],
        'id'      => 99
    ]);
    $res = _zbxPost($loginPayload);
    $json = json_decode($res, true);
    if (isset($json['result']) && is_string($json['result'])) {
        file_put_contents($cacheFile, $json['result']);
        chmod($cacheFile, 0600);
        return $json['result'];
    }
    return null;
}

/**
 * GCP Secret Manager からシークレットの最新バージョンを取得
 * VMのサービスアカウント（cloud-platformスコープ）経由でメタデータサーバーから
 * アクセストークンを取得し、Secret Manager APIを呼ぶ。
 */
function _getSecret($secretId) {
    $tokenRes = _httpGet(
        'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token',
        ['Metadata-Flavor: Google']
    );
    $tokenJson = json_decode($tokenRes, true);
    $accessToken = $tokenJson['access_token'] ?? null;
    if (!$accessToken) return null;

    $url = 'https://secretmanager.googleapis.com/v1/projects/' . GCP_PROJECT_ID
         . '/secrets/' . rawurlencode($secretId) . '/versions/latest:access';
    $res = _httpGet($url, ['Authorization: Bearer ' . $accessToken]);
    $json = json_decode($res, true);
    $data = $json['payload']['data'] ?? null;
    if (!$data) return null;

    return base64_decode(strtr($data, '-_', '+/'));
}

/**
 * 汎用 HTTP GET ヘルパー（メタデータサーバー・Secret Manager API用）
 */
function _httpGet($url, $headers) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return $res;
}

/**
 * Zabbix API へ POST を送信して生レスポンスを返す
 */
function _zbxPost($payload) {
    $ch = curl_init(ZABBIX_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_SSL_VERIFYPEER => false,   // 自己署名証明書対応
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT        => 30,
    ]);
    curl_setopt($ch, CURLOPT_RESOLVE, ['zabbix.atlib.jp:443:10.146.0.3']);
    $response = curl_exec($ch);
    $err      = curl_error($ch);
    curl_close($ch);
    if ($err) {
        return json_encode(['error' => ['code' => -32700, 'message' => 'cURL error', 'data' => $err]]);
    }
    return $response;
}
