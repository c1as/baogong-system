<?php
/*
 * 汇总表识别插件自检（设置页「API 链接测试」调用，不受启用状态影响）
 * 用一次极小请求同时验证：密钥、出网、接口地址、模型名。
 */

if (!isset($GLOBALS['BG_PLUGIN_CTX']) || !is_array($GLOBALS['BG_PLUGIN_CTX'])) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/shared.php';

$ctx = $GLOBALS['BG_PLUGIN_CTX'];
$cfg = (isset($ctx['config']) && is_array($ctx['config'])) ? $ctx['config'] : array();

$cred = sumocr_resolve_credentials($cfg);
$api_key = $cred['apiKey'];
$endpoint = $cred['endpoint'];
$model = $cred['model'];
$skip_tls = sumocr_bool($cfg, 'skipTls', false);
$timeout = max(10, min(40, sumocr_int($cfg, 'timeout', 30, 5, 120)));

$details = array();
$ok_key = $cred['error'] === '' && $api_key !== '';
$ok_url = (bool)preg_match('#^https://[^[:space:]]+$#i', $endpoint);
$host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
if ($ok_url && !in_array($host, sumocr_allowed_hosts($cred['source']), true)) {
    $ok_url = false;
}

if ($cred['source'] === 'self') {
    $source_detail = $api_key !== '' ? '本插件配置，长度 ' . strlen($api_key) . ' 字符' : '未填写，且没有可复用的识别引擎';
} else {
    $source_detail = '复用 ' . $cred['source'] . ' 的密钥与模型（' . $model . '）';
}
$details[] = array(
    'label' => '凭据来源',
    'ok' => $ok_key,
    'detail' => $source_detail,
);
$ca = sumocr_ca();
$details[] = array(
    'label' => '出网方式',
    'ok' => function_exists('curl_init'),
    'detail' => function_exists('curl_init') ? 'curl，CA：' . ($skip_tls ? '已跳过校验' : ($ca !== '' ? '已加载' : '系统默认')) : 'PHP 未启用 curl 扩展',
);

if (!$ok_key) {
    return array(
        'ok' => false,
        'message' => $cred['error'] !== '' ? $cred['error'] : '请填写本插件 API Key，或先配置可复用的识别引擎',
        'details' => array_slice($details, 0, 10),
    );
}
if (!$ok_url) {
    $details[] = array('label' => '接口地址', 'ok' => false, 'detail' => '不在官方域名白名单：' . sumocr_cut($endpoint, 100));
    return array('ok' => false, 'message' => '接口地址格式不正确', 'details' => array_slice($details, 0, 10));
}
$details[] = array('label' => '接口地址', 'ok' => true, 'detail' => sumocr_cut($endpoint, 120));
$details[] = array('label' => '模型', 'ok' => ($model !== ''), 'detail' => $model !== '' ? $model : '未填写');

$body = array(
    'model' => $model,
    'messages' => array(
        array('role' => 'user', 'content' => array(
            array('type' => 'text', 'text' => '只回复两个字：正常'),
        )),
    ),
    'max_tokens' => 8,
    'stream' => false,
);
$start = microtime(true);
$http = sumocr_http_post(
    $endpoint,
    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    array('Authorization: Bearer ' . $api_key, 'Content-Type: application/json'),
    $timeout,
    $skip_tls
);
$ms = (int)round((microtime(true) - $start) * 1000);

if ($http['err'] !== '') {
    $details[] = array('label' => '接口连通', 'ok' => false, 'detail' => sumocr_cut($http['err'], 140));
    return array(
        'ok' => false,
        'message' => '服务器没能连上识别接口，请检查出网、防火墙或代理（耗时 ' . $ms . 'ms）',
        'details' => array_slice($details, 0, 10),
    );
}
$details[] = array('label' => '接口连通', 'ok' => true, 'detail' => 'HTTP ' . $http['code'] . '，耗时 ' . $ms . 'ms');

$resp = json_decode($http['body'], true);
$api_err = '';
if (is_array($resp)) {
    if (isset($resp['error']['message'])) $api_err = (string)$resp['error']['message'];
    elseif (isset($resp['message'])) $api_err = (string)$resp['message'];
}
$ok_call = true;
$call_detail = '模型可正常应答';
if (is_array($resp) && isset($resp['choices'][0]['message']['content'])) {
    $call_detail = '模型应答：' . sumocr_str($resp['choices'][0]['message']['content'], 40);
} elseif ($http['code'] === 200) {
    $ok_call = false;
    $call_detail = '返回 200，但结构不是 OpenAI 兼容格式，请核对接口地址';
} else {
    $ok_call = false;
    if ($http['code'] === 401 || $http['code'] === 403) {
        $call_detail = '鉴权未通过：' . ($api_err !== '' ? sumocr_cut($api_err, 100) : '请核对 API Key');
    } elseif ($http['code'] === 404) {
        $call_detail = '接口或模型不存在：' . ($api_err !== '' ? sumocr_cut($api_err, 100) : $model);
    } elseif ($http['code'] === 429) {
        $call_detail = '网络与密钥可达，但被限流或额度用尽';
    } else {
        $call_detail = 'HTTP ' . $http['code'] . '：' . ($api_err !== '' ? sumocr_cut($api_err, 100) : '参数被拒绝');
    }
}
$details[] = array('label' => '模型调用', 'ok' => $ok_call, 'detail' => $call_detail);

$all_ok = $ok_key && $ok_url && $ok_call;
return array(
    'ok' => $all_ok,
    'message' => $all_ok ? ('配置可用，' . $model . ' 调用成功，耗时 ' . $ms . 'ms') : ('接口可达但调用未通过：' . sumocr_cut($call_detail, 90)),
    'details' => array_slice($details, 0, 10),
);
