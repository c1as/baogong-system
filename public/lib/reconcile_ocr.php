<?php
/* 模块: lib/reconcile_ocr
   职责: 汇总表识别插件的选择、调用与结果归一化
   依赖: lib/plugin lib/reconcile
   注意: 仅由 reconcile.ocr 接口使用，不改普通报工识别协议 */

function bg_rec_plugin_id()
{
    if (function_exists('bg_pm_all_plugins')) {
        $all = bg_pm_all_plugins();
    } else {
        $all = bg_plugin_all();
    }
    foreach ($all as $p) {
        if (in_array('report.summary.ocr', $p['capabilities'], true) && bg_plugin_is_enabled($p['id'])) {
            return $p['id'];
        }
    }
    return '';
}

function bg_rec_catalog()
{
    $db = bg_db_load();
    $catalog = array();
    foreach ($db['parts'] as $p) {
        if (count($catalog) >= 400) {
            break;
        }
        $names = array();
        foreach (bg_part_processes($p) as $x) {
            $names[] = isset($x['name']) ? (string)$x['name'] : '';
        }
        $catalog[] = array(
            'no' => isset($p['no']) ? (string)$p['no'] : '',
            'name' => isset($p['name']) ? (string)$p['name'] : '',
            'processes' => $names,
        );
    }
    return $catalog;
}

function bg_rec_normalize_summary($out)
{
    if (!is_array($out)) {
        bg_fail(502, '汇总表识别插件返回的数据格式不正确');
    }
    $src = array();
    if (isset($out['rows']) && is_array($out['rows'])) {
        $src = $out['rows'];
    } elseif (isset($out['fields']['items']) && is_array($out['fields']['items'])) {
        $src = $out['fields']['items'];
    }
    $rows = array();
    foreach ($src as $r) {
        if (count($rows) >= 500) {
            break;
        }
        $row = bg_rec_row($r, 1);
        if ($row !== null) {
            $rows[] = $row;
        }
    }
    $total = array('qty' => null, 'amount' => null);
    if (isset($out['total']) && is_array($out['total'])) {
        if (isset($out['total']['qty']) && is_numeric($out['total']['qty'])) {
            $total['qty'] = bg_round((float)$out['total']['qty']);
        }
        if (isset($out['total']['amount']) && is_numeric($out['total']['amount'])) {
            $total['amount'] = bg_round((float)$out['total']['amount']);
        }
    }
    $warnings = array();
    if (isset($out['warnings']) && is_array($out['warnings'])) {
        foreach ($out['warnings'] as $w) {
            if (is_string($w) && trim($w) !== '' && count($warnings) < 5) {
                $warnings[] = bg_rec_cut($w, 80);
            }
        }
    }
    $confidence = isset($out['confidence']) && is_numeric($out['confidence']) ? (float)$out['confidence'] : 0;
    return array(
        'engine' => bg_rec_cut(isset($out['engine']) ? $out['engine'] : '', 40),
        'confidence' => max(0, min(1, round($confidence, 3))),
        'rows' => $rows,
        'total' => $total,
        'warnings' => $warnings,
        'raw' => bg_rec_cut(isset($out['raw']) ? $out['raw'] : '', 4000),
    );
}

function bg_plugin_invoke_summary($id, $dataUrl)
{
    global $BG_PLUGIN_CTX;
    $m = bg_plugin_one($id);
    if (!bg_plugin_is_enabled($id)) {
        bg_fail(400, '该识别插件已停用，请先在设置页启用');
    }
    if (!is_string($dataUrl) || !preg_match('#^data:image/(jpeg|png|webp);base64,(.+)$#s', $dataUrl, $mt)) {
        bg_fail(400, '请上传 JPG / PNG / WebP 格式的汇总表照片');
    }
    if (strlen($mt[2]) * 3 / 4 > 8388608) {
        bg_fail(400, '图片太大，请压缩后再识别');
    }
    $BG_PLUGIN_CTX = array(
        'id' => $m['id'],
        'image' => $dataUrl,
        'catalog' => bg_rec_catalog(),
        'config' => bg_plugin_config($m),
        'locale' => 'zh-CN',
        'today' => date('Y-m-d'),
        'mode' => 'summary',
    );
    $out = null;
    try {
        $ret = include $m['dir'] . '/' . $m['entry'];
        if (is_array($ret)) {
            $out = $ret;
        } elseif (function_exists('bg_plugin_run')) {
            $out = bg_plugin_run($BG_PLUGIN_CTX);
        }
    } catch (Throwable $e) {
        @error_log('[baogong] 汇总表识别插件 ' . $m['id'] . ' 执行失败：' . $e->getMessage());
        bg_fail(502, '识别失败：' . $e->getMessage());
    }
    if (!is_array($out)) {
        bg_fail(502, '识别插件没有返回结果');
    }
    $res = bg_rec_normalize_summary($out);
    $res['plugin'] = array('id' => $m['id'], 'name' => $m['name'], 'version' => $m['version']);
    return $res;
}
