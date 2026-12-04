<?php
/* 模块: actions/reconcile
   Action: reconcile.workers reconcile.list reconcile.get reconcile.save reconcile.compare reconcile.delete reconcile.ocr
   职责: 汇总表核对批次的创建、重算、查询与删除，照片识别调用
   依赖: lib/reconcile lib/image lib/plugin lib/http
   注意: 批次存 data/reconcile/，比对全部在服务端完成 */

function act_reconcile_workers()
{
    $pdo = bg_pdo();
    bg_json(200, array('items' => bg_rec_workers($pdo)));
    return;
}

function act_reconcile_list()
{
    bg_json(200, array('items' => bg_rec_load_index()));
    return;
}

function act_reconcile_get()
{
    $id = bg_get('id', 60);
    $batch = bg_rec_load($id);
    if (!$batch) {
        bg_fail(404, '核对记录不存在');
    }
    $runs = isset($batch['runs']) && is_array($batch['runs']) ? $batch['runs'] : array();
    $index = isset($_GET['run']) ? (int)$_GET['run'] : -1;
    if ($index < 0 || $index >= count($runs)) {
        $index = count($runs) - 1;
    }
    $meta = array();
    foreach ($runs as $i => $run) {
        $meta[] = array(
            'index' => $i,
            'at' => isset($run['at']) ? $run['at'] : '',
            'counts' => isset($run['counts']) ? $run['counts'] : array(),
            'photoSummary' => isset($run['photoSummary']) ? $run['photoSummary'] : array(),
            'systemSummary' => isset($run['systemSummary']) ? $run['systemSummary'] : array(),
        );
    }
    $view = $batch;
    unset($view['runs']);
    $view['runs'] = $meta;
    bg_json(200, array(
        'batch' => $view,
        'runIndex' => $index,
        'run' => $index >= 0 ? $runs[$index] : null,
    ));
    return;
}

function act_reconcile_save()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $body = bg_body();
    $worker = bg_rec_cut(isset($body['worker']) ? $body['worker'] : '', 40);
    if ($worker === '') {
        bg_fail(400, '请先选择或填写报工人');
    }
    $from = bg_rec_date(isset($body['from']) ? $body['from'] : '');
    $to = bg_rec_date(isset($body['to']) ? $body['to'] : '');
    if ($from !== '' && $to !== '' && $from > $to) {
        bg_fail(400, '开始日期不能晚于结束日期');
    }
    $rows = bg_rec_rows(isset($body['rows']) ? $body['rows'] : array());
    if (!count($rows)) {
        bg_fail(400, '请先录入汇总表明细');
    }
    $title = bg_rec_cut(isset($body['title']) ? $body['title'] : '', 60);
    if ($title === '') {
        $range = ($from !== '' || $to !== '') ? ($from !== '' ? $from : '最早') . ' ~ ' . ($to !== '' ? $to : '至今') : '全部日期';
        $title = $range . ' · ' . $worker;
    }
    $pt = isset($body['photoTotal']) && is_array($body['photoTotal']) ? $body['photoTotal'] : array();
    $photoTotal = array(
        'qty' => isset($pt['qty']) && is_numeric($pt['qty']) ? bg_round((float)$pt['qty']) : null,
        'amount' => isset($pt['amount']) && is_numeric($pt['amount']) ? bg_round((float)$pt['amount']) : null,
    );

    $images = array();
    $saved = array();
    $newImages = isset($body['newImages']) && is_array($body['newImages']) ? array_slice($body['newImages'], 0, 10) : array();
    try {
        foreach ($newImages as $i => $dataUrl) {
            if (!is_string($dataUrl) || !preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl)) {
                continue;
            }
            if (strlen($dataUrl) * 3 / 4 > 8388608) {
                continue;
            }
            $base = 'dui-' . date('Ymd') . '-' . (count($images) + 1);
            $f = bg_image_save('attachments', $base, $dataUrl);
            $saved[] = $f;
            $images[] = array('path' => $f, 'page' => count($images) + 1);
        }
        $pdo = bg_pdo();
        $systemRows = bg_rec_system_rows($pdo, $worker, $from, $to);
        $run = bg_rec_compare($rows, $systemRows, $photoTotal);
        $run['at'] = date('Y-m-d H:i:s');

        $id = bg_rec_new_id();
        $batch = array(
            'id' => $id,
            'title' => $title,
            'worker' => $worker,
            'from' => $from,
            'to' => $to,
            'createdAt' => date('Y-m-d H:i:s'),
            'updatedAt' => date('Y-m-d H:i:s'),
            'images' => $images,
            'rows' => $rows,
            'photoTotal' => $photoTotal,
            'runs' => array($run),
        );
        bg_rec_save($batch);
    } catch (Throwable $e) {
        foreach ($saved as $f) {
            bg_image_remove($f);
        }
        throw $e;
    }
    bg_json(200, array('ok' => true, 'id' => $id));
    return;
}

function act_reconcile_compare()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $id = bg_get('id', 60);
    $batch = bg_rec_load($id);
    if (!$batch) {
        bg_fail(404, '核对记录不存在');
    }
    $pdo = bg_pdo();
    $systemRows = bg_rec_system_rows($pdo, $batch['worker'], isset($batch['from']) ? $batch['from'] : '', isset($batch['to']) ? $batch['to'] : '');
    $run = bg_rec_compare(
        isset($batch['rows']) && is_array($batch['rows']) ? $batch['rows'] : array(),
        $systemRows,
        isset($batch['photoTotal']) && is_array($batch['photoTotal']) ? $batch['photoTotal'] : array()
    );
    $run['at'] = date('Y-m-d H:i:s');
    $batch['runs'][] = $run;
    if (count($batch['runs']) > 20) {
        $batch['runs'] = array_slice($batch['runs'], -20);
    }
    $batch['updatedAt'] = date('Y-m-d H:i:s');
    bg_rec_save($batch);
    bg_json(200, array(
        'ok' => true,
        'runIndex' => count($batch['runs']) - 1,
        'run' => $run,
    ));
    return;
}

function act_reconcile_delete()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $id = bg_get('id', 60);
    if (!bg_rec_remove($id)) {
        bg_fail(404, '核对记录不存在');
    }
    bg_json(200, array('ok' => true));
    return;
}

function act_reconcile_ocr()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $body = bg_body();
    $image = isset($body['image']) && is_string($body['image']) ? $body['image'] : '';
    if ($image === '') {
        bg_fail(400, '请先上传汇总表照片');
    }
    $id = bg_rec_plugin_id();
    if ($id === '') {
        bg_fail(400, '未安装或未启用「汇总表识别」插件，请先到插件市场安装，或直接粘贴明细手工录入');
    }
    bg_json(200, bg_plugin_invoke_summary($id, $image));
    return;
}
