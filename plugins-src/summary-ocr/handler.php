<?php
/**
 * summary-ocr · 汇总表照片识别
 * 识别计件工资汇总明细表（日期/图号/工序/数量/单价/金额 + 表尾合计），
 * 供「汇总表核对」功能校正后与系统报工记录比对。
 */

if (!isset($GLOBALS['BG_PLUGIN_CTX']) || !is_array($GLOBALS['BG_PLUGIN_CTX'])) {
    http_response_code(403);
    exit;
}

require __DIR__ . '/shared.php';

$ctx = $GLOBALS['BG_PLUGIN_CTX'];
$catalog = is_array($ctx['catalog']) ? $ctx['catalog'] : array();
$cfg = is_array($ctx['config']) ? $ctx['config'] : array();
$warnings = array();

/* ---------- 参数检查 ---------- */

$cred = sumocr_resolve_credentials($cfg);
if ($cred['error'] !== '') {
    throw new RuntimeException($cred['error']);
}
$key = $cred['apiKey'];
$endpoint = $cred['endpoint'];
if (substr(strtolower($endpoint), 0, 8) !== 'https://') {
    throw new RuntimeException('接口地址必须为 https:// 开头');
}
$host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
if (!in_array($host, sumocr_allowed_hosts($cred['source']), true)) {
    throw new RuntimeException('接口地址不在官方域名白名单内：' . sumocr_str($host, 60));
}
$model = $cred['model'];
$maxTokens = sumocr_int($cfg, 'maxTokens', 8192, 256, 131072);
$timeout = sumocr_int($cfg, 'timeout', 45, 10, 180);
$retries = sumocr_int($cfg, 'retries', 1, 0, 2);
$limit = sumocr_int($cfg, 'catalogLimit', 200, 0, 500);
$skipTls = sumocr_bool($cfg, 'skipTls');

$image = isset($ctx['image']) ? (string)$ctx['image'] : '';
if ($image === '') {
    throw new RuntimeException('没有收到图片，请重新拍照或选图');
}
$parts = explode(',', $image, 2);
$meta = count($parts) === 2 ? $parts[0] : '';
$payload = count($parts) === 2 ? $parts[1] : '';
if (stripos($meta, 'data:image/') !== 0 || stripos($meta, ';base64') === false) {
    throw new RuntimeException('图片必须是 base64 dataURL（data:image/...;base64,...）');
}
if ($payload === '') {
    throw new RuntimeException('图片内容为空，请重新拍照或选图');
}
if (strlen($payload) > 14000000) {
    throw new RuntimeException('图片太大，请压缩到 8MB 以内再试');
}

/* ---------- 零件库提示 ---------- */

$catalogLines = array();
foreach ($catalog as $idx => $part) {
    if ($limit <= 0) {
        break;
    }
    if (!is_array($part)) {
        continue;
    }
    $no = sumocr_str(isset($part['no']) ? $part['no'] : '', 40);
    $name = sumocr_str(isset($part['name']) ? $part['name'] : '', 40);
    $procs = array();
    if (isset($part['processes']) && is_array($part['processes'])) {
        foreach ($part['processes'] as $p) {
            $ps = sumocr_str($p, 20);
            if ($ps !== '') {
                $procs[] = $ps;
            }
        }
    }
    $catalogLines[] = ($idx + 1) . '. ' . $no . ' | ' . $name . ' | ' . implode('、', $procs);
    if ($limit > 0 && count($catalogLines) >= $limit) {
        break;
    }
}
$catalogText = $catalogLines ? implode("\n", $catalogLines) : '（零件库为空）';

/* ---------- 组装请求 ---------- */

$prompt = sumocr_cfg($cfg, 'prompt');
if ($prompt === '') {
    $prompt = sumocr_default_prompt();
}
$prompt = str_replace('{TODAY}', (string)(isset($ctx['today']) ? $ctx['today'] : date('Y-m-d')), $prompt);
$prompt = str_replace('{CATALOG}', $catalogText, $prompt);

$body = array(
    'model' => $model,
    'messages' => array(
        array(
            'role' => 'user',
            'content' => array(
                array('type' => 'image_url', 'image_url' => array('url' => $image)),
                array('type' => 'text', 'text' => $prompt),
            ),
        ),
    ),
    'max_tokens' => $maxTokens,
    'temperature' => 0.1,
    'stream' => false,
);
$json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$headers = array(
    'Content-Type: application/json',
    'Authorization: Bearer ' . $key,
    'Expect:',
);

$res = null;
for ($attempt = 0; $attempt <= $retries; $attempt++) {
    $res = sumocr_http_post($endpoint, $json, $headers, $timeout, $skipTls);
    $retryable = ($res['err'] !== '');
    if (!$retryable) {
        $code = (int)$res['code'];
        $retryable = ($code === 429 || $code >= 500);
    }
    if (!$retryable) {
        break;
    }
    if ($attempt < $retries) {
        sleep(1);
    }
}

/* ---------- 响应处理 ---------- */

if ($res['err'] !== '') {
    throw new RuntimeException('调用识别接口失败：' . $res['err'] . '。请检查服务器出网与接口地址，或调大超时/重试次数');
}
$code = (int)$res['code'];
if ($code < 200 || $code >= 300) {
    $msg = '';
    $j = json_decode($res['body'], true);
    if (is_array($j) && isset($j['error']['message'])) {
        $msg = (string)$j['error']['message'];
    } elseif (is_array($j) && isset($j['message'])) {
        $msg = (string)$j['message'];
    }
    $map = array(
        400 => '请求格式错误（HTTP 400）：图片格式或参数不符',
        401 => '认证失败（HTTP 401）：API Key 无效',
        403 => '拒绝访问（HTTP 403）：请检查密钥权限',
        404 => '接口或模型不存在（HTTP 404）：请核对接口地址与模型名',
        429 => '请求超限（HTTP 429）：触发限流或额度不足',
    );
    $head = isset($map[$code]) ? $map[$code] : ('HTTP ' . $code . '：请检查接口地址与网络');
    throw new RuntimeException($head . ($msg !== '' ? '。' . sumocr_cut($msg, 160) : ''));
}

$j = json_decode($res['body'], true);
if (!is_array($j)) {
    throw new RuntimeException('识别接口返回不是合法 JSON：' . sumocr_cut((string)$res['body'], 120));
}
$content = '';
if (isset($j['choices'][0]['message'])) {
    $message = $j['choices'][0]['message'];
    if (isset($message['content'])) {
        if (is_string($message['content'])) {
            $content = $message['content'];
        } elseif (is_array($message['content'])) {
            $buf = array();
            foreach ($message['content'] as $part) {
                if (is_string($part)) {
                    $buf[] = $part;
                } elseif (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $buf[] = $part['text'];
                }
            }
            $content = implode('', $buf);
        }
    }
}
$content = trim($content);
if ($content === '') {
    throw new RuntimeException('识别接口没有返回内容，请检查模型名与接口地址');
}
$finish = isset($j['choices'][0]['finish_reason']) ? (string)$j['choices'][0]['finish_reason'] : '';
if ($finish === 'length') {
    $warnings[] = '输出达到最大 Token 上限，明细可能不完整：请调大「最大输出 Token」';
}

/* ---------- 解析与归一化 ---------- */

$data = sumocr_extract_json($content);
$rows = array();
$total = array('qty' => null, 'amount' => null);
$confidence = 0.5;
if (is_array($data)) {
    $src = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : array();
    foreach ($src as $it) {
        if (count($rows) >= 300) {
            break;
        }
        if (!is_array($it)) {
            continue;
        }
        $partNo = sumocr_str(sumocr_field($it, array('partNo', 'part_no', 'no')), 60);
        $process = sumocr_str(sumocr_field($it, array('process', 'proc')), 40);
        $qty = sumocr_num(sumocr_field($it, array('qty', 'quantity')));
        $price = sumocr_num(sumocr_field($it, array('price')));
        $amount = sumocr_num(sumocr_field($it, array('amount', 'money')));
        if ($partNo === '' && ($qty === null || $qty <= 0)) {
            continue;
        }
        $rows[] = array(
            'date' => sumocr_date(sumocr_field($it, array('date', 'day')), (string)$ctx['today']),
            'partNo' => $partNo,
            'process' => $process,
            'qty' => $qty === null ? 0 : $qty,
            'price' => $price,
            'amount' => $amount,
        );
    }
    if (isset($data['total']) && is_array($data['total'])) {
        $total['qty'] = sumocr_num(sumocr_field($data['total'], array('qty', 'quantity')));
        $total['amount'] = sumocr_num(sumocr_field($data['total'], array('amount', 'money')));
    }
    if (isset($data['confidence']) && is_numeric($data['confidence'])) {
        $confidence = (float)$data['confidence'];
    }
    if (!$rows) {
        $warnings[] = '未识别到明细行，请检查图片清晰度或改用手工录入';
    }
} else {
    $warnings[] = '模型未返回可解析的 JSON，已保留原文供人工核对';
}

/* ---------- 原文摘要 ---------- */

$rawLines = array();
foreach ($rows as $r) {
    $line = ($r['date'] !== '' ? $r['date'] . ' ' : '') . $r['partNo'];
    if ($r['process'] !== '') $line .= ' ' . $r['process'];
    if ((float)$r['qty'] > 0) $line .= ' ' . $r['qty'];
    if ($r['price'] !== null) $line .= ' × ' . $r['price'];
    if ($r['amount'] !== null) $line .= ' = ' . $r['amount'];
    $rawLines[] = $line;
}
if ($total['qty'] !== null || $total['amount'] !== null) {
    $rawLines[] = '合计：' . ($total['qty'] === null ? '—' : $total['qty']) . ' / ' . ($total['amount'] === null ? '—' : $total['amount']);
}
$raw = $rawLines ? implode("\n", $rawLines) : sumocr_cut($content, 4000);

$uniq = array();
foreach ($warnings as $w) {
    $w = sumocr_str($w, 80);
    if ($w === '' || in_array($w, $uniq, true)) {
        continue;
    }
    $uniq[] = $w;
    if (count($uniq) >= 5) {
        break;
    }
}

$engineLabel = '汇总表识别 ' . $model;
if ($cred['source'] !== 'self') {
    $engineLabel .= '（复用 ' . $cred['source'] . '）';
}

return array(
    'engine' => sumocr_str($engineLabel, 40),
    'confidence' => max(0, min(1, $confidence)),
    'rows' => $rows,
    'total' => $total,
    'warnings' => $uniq,
    'raw' => sumocr_cut($raw, 4000),
);
