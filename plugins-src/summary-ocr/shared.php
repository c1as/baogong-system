<?php
/*
 * 汇总表识别插件 · 公共函数
 * 由 handler.php 与 check.php 引入，本身不是入口文件。
 */

if (!isset($GLOBALS['BG_PLUGIN_CTX']) || !is_array($GLOBALS['BG_PLUGIN_CTX'])) {
    http_response_code(403);
    exit;
}

if (!defined('SUMOCR_DEFAULT_ENDPOINT')) {
    define('SUMOCR_DEFAULT_ENDPOINT', 'https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions');
    define('SUMOCR_DEFAULT_MODEL', 'qwen3.5-ocr');
}

/* 默认识别指令，可在设置页 textarea 里覆盖，支持 {TODAY} / {CATALOG} 占位符 */
function sumocr_default_prompt()
{
    return <<<TXT
你是工厂车间的「计件工资汇总表」识别引擎，请识别图片中的汇总明细表，只输出一个 JSON 对象，不要解释、不要 markdown 代码块。

输出结构：
{"rows":[{"date":"YYYY-MM-DD","partNo":"图号","process":"工序","qty":20,"price":2.4,"amount":170.4}],"total":{"qty":4968,"amount":10803.57},"confidence":0.9}

识别规则：
1. rows：逐行识别明细；表头、合计、小计、签名、页码、空行都不算明细，最多 200 行。
2. date：取该行左侧的报工日期，必须补全为 YYYY-MM-DD；只写月日时按当前年份补全；识别不到留空字符串。
3. partNo：图号原文，优先采用下方「零件库」中完全一致的写法；零件库里没有的照原文填写，不得改写或编造。
4. process：工序名称原文，可保留括号编号，如「铣加工(1)」；识别不到留空。
5. qty / price / amount：纯数字，不要带单位；看不清或无法确认填 null，不要猜。
6. 图片最下方如有「合计 / 汇总」行，把数量和金额填入 total；没有则 total 填 {"qty":null,"amount":null}。
7. 模糊、遮挡、无法辨认的字符用英文问号 ? 代替；宁可留空也不要编造不存在的行。
8. confidence：0~1 之间，表示整张表识别的把握程度。

当前日期：{TODAY}
零件库（图号 | 零件名称 | 工序）：
{CATALOG}
TXT;
}

/* ---------- 配置读取 ---------- */

function sumocr_cfg($cfg, $key, $default = '')
{
    if (!is_array($cfg) || !isset($cfg[$key])) return $default;
    $v = $cfg[$key];
    if (is_array($v) || is_object($v)) return $default;
    $v = trim((string)$v);
    return ($v === '') ? $default : $v;
}

function sumocr_int($cfg, $key, $default, $min, $max)
{
    $raw = sumocr_cfg($cfg, $key, '');
    if ($raw === '' || !is_numeric($raw)) return $default;
    $v = (int)$raw;
    if ($v < $min) $v = $min;
    if ($v > $max) $v = $max;
    return $v;
}

function sumocr_bool($cfg, $key, $default = false)
{
    if (!is_array($cfg) || !array_key_exists($key, $cfg)) return $default;
    $v = trim((string)$cfg[$key]);
    if ($v === '') return false;
    return ($v === '1' || $v === '1.0' || strtolower($v) === 'true' || strtolower($v) === 'on');
}

/* ---------- 凭据解析（本插件独立配置 / 复用已配置的识别引擎） ---------- */

/**
 * 允许复用的识别引擎及其官方域名白名单。
 * 只纳入 OpenAI 兼容协议（apiKey + endpoint + model）的引擎，顺序即自动复用优先级。
 */
function sumocr_reuse_engines()
{
    return array(
        'qwen35-ocr' => array('dashscope.aliyuncs.com', 'dashscope-intl.aliyuncs.com'),
        'mimo-v26-flash' => array('api.xiaomimimo.com', 'token-plan-cn.xiaomimimo.com'),
    );
}

function sumocr_allowed_hosts($source)
{
    if ($source === 'self') {
        return array('dashscope.aliyuncs.com', 'dashscope-intl.aliyuncs.com');
    }
    $map = sumocr_reuse_engines();
    return isset($map[$source]) ? $map[$source] : array();
}

function sumocr_credentials_error($msg)
{
    return array(
        'apiKey' => '',
        'endpoint' => '',
        'model' => '',
        'source' => '',
        'pluginName' => '',
        'error' => $msg,
    );
}

/**
 * 解析实际使用的凭据。
 * 本插件填写了 apiKey 时优先用本插件配置（兼容旧用户）；
 * 留空时按优先级复用已启用、已配置的识别引擎的 apiKey / endpoint / model。
 * 返回 array('apiKey','endpoint','model','source','pluginName','error')，source 为 'self' 或引擎 id。
 */
function sumocr_resolve_credentials($cfg)
{
    $selfKey = sumocr_cfg($cfg, 'apiKey', '');
    if ($selfKey !== '') {
        return array(
            'apiKey' => $selfKey,
            'endpoint' => sumocr_cfg($cfg, 'endpoint', SUMOCR_DEFAULT_ENDPOINT),
            'model' => sumocr_cfg($cfg, 'model', SUMOCR_DEFAULT_MODEL),
            'source' => 'self',
            'pluginName' => '',
            'error' => '',
        );
    }
    if (!function_exists('bg_plugin_all') || !function_exists('bg_plugin_config')) {
        return sumocr_credentials_error('未填写 API Key，且当前环境无法读取其它识别插件配置，请在本插件填写 API Key');
    }
    $all = bg_plugin_all();
    foreach (sumocr_reuse_engines() as $id => $hosts) {
        if (!isset($all[$id]) || !is_array($all[$id])) {
            continue;
        }
        $m = $all[$id];
        if (!in_array('report.ocr', isset($m['capabilities']) ? $m['capabilities'] : array(), true)) {
            continue;
        }
        if (function_exists('bg_plugin_is_enabled') && !bg_plugin_is_enabled($id)) {
            continue;
        }
        $c = bg_plugin_config($m);
        $key = sumocr_cfg($c, 'apiKey', '');
        $endpoint = sumocr_cfg($c, 'endpoint', '');
        $model = sumocr_cfg($c, 'model', '');
        if ($key === '' || $model === '' || !preg_match('#^https://[^[:space:]]+$#i', $endpoint)) {
            continue;
        }
        $host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
        if (!in_array($host, $hosts, true)) {
            continue;
        }
        return array(
            'apiKey' => $key,
            'endpoint' => $endpoint,
            'model' => $model,
            'source' => $id,
            'pluginName' => isset($m['name']) ? (string)$m['name'] : $id,
            'error' => '',
        );
    }
    return sumocr_credentials_error('未填写 API Key，也没有可复用的识别引擎：请先启用并配置 qwen35-ocr 或 mimo-v26-flash，或在本插件填写 API Key');
}

/* ---------- 出网 ---------- */

function sumocr_ca()
{
    $candidates = array();
    $root = isset($GLOBALS['BG_ROOT']) && is_string($GLOBALS['BG_ROOT']) ? $GLOBALS['BG_ROOT'] : '';
    if ($root !== '') {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $candidates[] = $root . '/public/lib/cacert.pem';
        $candidates[] = $root . '/lib/cacert.pem';
    }
    $dir = __DIR__;
    for ($i = 0; $i < 4; $i++) {
        $dir = dirname($dir);
        $candidates[] = $dir . '/lib/cacert.pem';
        $candidates[] = $dir . '/public/lib/cacert.pem';
    }
    $candidates[] = '/etc/ssl/certs/ca-certificates.crt';
    $candidates[] = '/etc/pki/tls/certs/ca-bundle.crt';
    $candidates[] = '/etc/ssl/cert.pem';
    foreach ($candidates as $c) {
        $r = @realpath($c);
        if ($r !== false && is_file($r)) return $r;
    }
    return '';
}

/**
 * POST JSON。返回 array('code'=>int,'body'=>string,'err'=>string)
 * err 非空表示传输层失败（DNS / 连接 / 超时），HTTP 4xx 5xx 不算 err。
 */
function sumocr_http_post($url, $payload, $headers, $timeout = 45, $skip_tls = false)
{
    $out = array('code' => 0, 'body' => '', 'err' => '');
    if (!function_exists('curl_init')) {
        $out['err'] = 'PHP 未启用 curl 扩展，无法调用识别接口';
        return $out;
    }
    $ch = curl_init($url);
    if ($ch === false) {
        $out['err'] = '无法初始化 curl';
        return $out;
    }
    $opts = array(
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => max(3, min(10, (int)$timeout)),
        CURLOPT_TIMEOUT        => max(1, (int)$timeout),
        CURLOPT_SSL_VERIFYPEER => !$skip_tls,
        CURLOPT_SSL_VERIFYHOST => $skip_tls ? 0 : 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING       => '',
    );
    if (defined('CURLOPT_NOSIGNAL')) {
        $opts[CURLOPT_NOSIGNAL] = 1;
    }
    curl_setopt_array($ch, $opts);
    if (!$skip_tls) {
        $ca = sumocr_ca();
        if ($ca !== '') curl_setopt($ch, CURLOPT_CAINFO, $ca);
    }
    $body = curl_exec($ch);
    if ($body === false) {
        $out['err'] = curl_error($ch);
        if ($out['err'] === '') $out['err'] = 'curl 请求失败';
        curl_close($ch);
        return $out;
    }
    $out['code'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $out['body'] = (string)$body;
    return $out;
}

/* ---------- 归一化小工具 ---------- */

function sumocr_field($arr, $keys)
{
    if (!is_array($arr)) return '';
    foreach ($keys as $k) {
        if (array_key_exists($k, $arr) && $arr[$k] !== null && $arr[$k] !== '') return $arr[$k];
    }
    return '';
}

function sumocr_str($v, $max)
{
    if (is_array($v) || is_object($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
    $s = trim(preg_replace('/\s+/u', ' ', (string)$v));
    if (in_array(strtolower($s), array('null', 'none', 'undefined', 'nan'), true)) $s = '';
    if (function_exists('mb_substr')) {
        if (mb_strlen($s, 'UTF-8') > $max) $s = mb_substr($s, 0, $max, 'UTF-8');
    } elseif (preg_match('/^.{0,' . (int)$max . '}/us', $s, $m)) {
        $s = $m[0];
    }
    return $s;
}

function sumocr_cut($s, $max)
{
    $s = (string)$s;
    if (function_exists('mb_substr')) {
        if (mb_strlen($s, 'UTF-8') > $max) return mb_substr($s, 0, $max - 1, 'UTF-8') . '…';
        return $s;
    }
    if (strlen($s) > $max * 3 && preg_match('/^.{0,' . ((int)$max - 1) . '}/us', $s, $m)) {
        return $m[0] . '…';
    }
    return $s;
}

function sumocr_num($v)
{
    if ($v === null || $v === '' || is_bool($v) || is_array($v)) return null;
    if (is_numeric($v)) {
        $n = (float)$v;
    } else {
        $s = str_replace(array(',', '，', ' ', '　', '¥', '￥'), '', (string)$v);
        if (!preg_match('/-?\d+(?:\.\d+)?/', $s, $m)) return null;
        $n = (float)$m[0];
    }
    if (!is_finite($n) || $n < 0 || $n > 1000000) return null;
    return round($n, 2);
}

function sumocr_date($v, $today)
{
    $s = trim((string)$v);
    if ($s === '') return '';
    if (preg_match('/(\d{4})\s*[-\/.年]\s*(\d{1,2})\s*[-\/.月]\s*(\d{1,2})/u', $s, $m)) {
        if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
        }
    }
    if (preg_match('/^(\d{1,2})\s*[-\/.月]\s*(\d{1,2})\s*日?$/u', $s, $m)) {
        $y = (int)substr($today, 0, 4);
        if ($y > 1900 && checkdate((int)$m[1], (int)$m[2], $y)) {
            return sprintf('%04d-%02d-%02d', $y, (int)$m[1], (int)$m[2]);
        }
    }
    return '';
}

function sumocr_extract_json($text)
{
    $t = trim((string)$text);
    if ($t === '') return null;
    if (preg_match('/^```[a-zA-Z0-9_-]*\s*(.*?)\s*```$/s', $t, $m)) $t = trim($m[1]);
    $d = json_decode($t, true);
    if (is_array($d)) return $d;
    $s = strpos($t, '{');
    $e = strrpos($t, '}');
    if ($s !== false && $e !== false && $e > $s) {
        $d = json_decode(substr($t, $s, $e - $s + 1), true);
        if (is_array($d)) return $d;
    }
    return null;
}
