<?php
/* 模块: lib/reconcile
   职责: 汇总表核对批次的存取、系统报工明细查询、按日期/图号/工序/单价合并比对
   依赖: lib/http lib/match lib/plugin
   注意: 批次以 data/reconcile/ 下的 JSON 存储，不改数据库 schema */

/* ================================================================ 存储 */

function bg_rec_dir()
{
    global $DATA_DIR;
    $dir = $DATA_DIR . '/reconcile';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $batches = $dir . '/batches';
    if (!is_dir($batches)) {
        @mkdir($batches, 0775, true);
    }
    return $dir;
}

function bg_rec_index_file()
{
    return bg_rec_dir() . '/index.json';
}

function bg_rec_batch_file($id)
{
    if (!is_string($id) || !preg_match('/^r[0-9A-Za-z\-]{6,48}$/', $id)) {
        return '';
    }
    return bg_rec_dir() . '/batches/' . $id . '.json';
}

function bg_rec_cut($v, $max)
{
    $s = is_string($v) ? trim($v) : '';
    if ($s === '') {
        return '';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    return substr($s, 0, $max);
}

function bg_rec_write_json($file, $data)
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false || @file_put_contents($file, $json, LOCK_EX) === false) {
        bg_fail(500, '核对数据保存失败，请检查 data 目录的写权限');
    }
}

function bg_rec_load_index()
{
    $file = bg_rec_index_file();
    if (!is_file($file)) {
        return array();
    }
    $raw = @file_get_contents($file);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
        return array();
    }
    return $data['items'];
}

function bg_rec_save_index($items)
{
    $items = array_slice(array_values($items), 0, 100);
    bg_rec_write_json(bg_rec_index_file(), array('items' => $items));
}

function bg_rec_load($id)
{
    $file = bg_rec_batch_file($id);
    if ($file === '' || !is_file($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data) || !isset($data['id'])) {
        return null;
    }
    if (!isset($data['runs']) || !is_array($data['runs'])) {
        $data['runs'] = array();
    }
    return $data;
}

function bg_rec_save($batch)
{
    bg_rec_write_json(bg_rec_batch_file($batch['id']), $batch);
    $items = bg_rec_load_index();
    $entry = bg_rec_entry($batch);
    $out = array();
    $replaced = false;
    foreach ($items as $it) {
        if (isset($it['id']) && $it['id'] === $batch['id']) {
            $out[] = $entry;
            $replaced = true;
        } else {
            $out[] = $it;
        }
    }
    if (!$replaced) {
        array_unshift($out, $entry);
    }
    usort($out, function ($a, $b) {
        return strcmp(isset($b['updatedAt']) ? $b['updatedAt'] : '', isset($a['updatedAt']) ? $a['updatedAt'] : '');
    });
    bg_rec_save_index($out);
    return $entry;
}

function bg_rec_entry($batch)
{
    $run = isset($batch['runs']) && count($batch['runs']) ? $batch['runs'][count($batch['runs']) - 1] : null;
    $counts = $run && isset($run['counts']) ? $run['counts'] : array();
    $photo = $run && isset($run['photoSummary']) ? $run['photoSummary'] : array();
    $system = $run && isset($run['systemSummary']) ? $run['systemSummary'] : array();
    return array(
        'id' => $batch['id'],
        'title' => isset($batch['title']) ? $batch['title'] : '',
        'worker' => isset($batch['worker']) ? $batch['worker'] : '',
        'from' => isset($batch['from']) ? $batch['from'] : '',
        'to' => isset($batch['to']) ? $batch['to'] : '',
        'createdAt' => isset($batch['createdAt']) ? $batch['createdAt'] : '',
        'updatedAt' => isset($batch['updatedAt']) ? $batch['updatedAt'] : '',
        'pageCount' => isset($batch['images']) && is_array($batch['images']) ? count($batch['images']) : 0,
        'rowCount' => isset($batch['rows']) && is_array($batch['rows']) ? count($batch['rows']) : 0,
        'runCount' => isset($batch['runs']) && is_array($batch['runs']) ? count($batch['runs']) : 0,
        'summary' => array(
            'ok' => isset($counts['ok']) ? (int)$counts['ok'] : 0,
            'diff' => isset($counts['diff']) ? (int)$counts['diff'] : 0,
            'photoOnly' => isset($counts['photoOnly']) ? (int)$counts['photoOnly'] : 0,
            'systemOnly' => isset($counts['systemOnly']) ? (int)$counts['systemOnly'] : 0,
            'photoQty' => isset($photo['qty']) ? (float)$photo['qty'] : 0,
            'photoAmount' => isset($photo['amount']) ? (float)$photo['amount'] : 0,
            'systemQty' => isset($system['qty']) ? (float)$system['qty'] : 0,
            'systemAmount' => isset($system['amount']) ? (float)$system['amount'] : 0,
            'amountDiff' => round((isset($photo['amount']) ? (float)$photo['amount'] : 0) - (isset($system['amount']) ? (float)$system['amount'] : 0), 2),
        ),
    );
}

function bg_rec_remove($id)
{
    $batch = bg_rec_load($id);
    if (!$batch) {
        return false;
    }
    if (isset($batch['images']) && is_array($batch['images'])) {
        foreach ($batch['images'] as $img) {
            $path = isset($img['path']) ? $img['path'] : '';
            if ($path !== '') {
                bg_image_remove($path);
            }
        }
    }
    $file = bg_rec_batch_file($id);
    if ($file !== '' && is_file($file)) {
        @unlink($file);
    }
    $items = bg_rec_load_index();
    $out = array();
    foreach ($items as $it) {
        if (!isset($it['id']) || $it['id'] !== $id) {
            $out[] = $it;
        }
    }
    bg_rec_save_index($out);
    return true;
}

function bg_rec_new_id()
{
    return 'r' . date('Ymd-His') . '-' . substr(md5(uniqid('', true)), 0, 4);
}

/* ================================================================ 明细归一化 */

function bg_rec_date($v)
{
    $s = trim((string)$v);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        $p = explode('-', $s);
        if (checkdate((int)$p[1], (int)$p[2], (int)$p[0])) {
            return $s;
        }
    }
    return '';
}

function bg_rec_price($v)
{
    if ($v === null || $v === '' || is_bool($v) || is_array($v) || !is_numeric($v)) {
        return null;
    }
    $n = (float)$v;
    if (!is_finite($n) || $n < 0 || $n > 1000000) {
        return null;
    }
    return bg_round($n);
}

function bg_rec_row($r, $fallbackPage)
{
    if (!is_array($r)) {
        return null;
    }
    $qty = isset($r['qty']) && is_numeric($r['qty']) ? (float)$r['qty'] : 0;
    if ($qty < 0 || $qty > 1000000) {
        $qty = 0;
    }
    $price = bg_rec_price(isset($r['price']) ? $r['price'] : null);
    $amount = isset($r['amount']) && is_numeric($r['amount']) ? bg_round((float)$r['amount']) : null;
    if ($amount === null && $price !== null) {
        $amount = bg_round($qty * $price);
    }
    $page = isset($r['page']) ? (int)$r['page'] : (int)$fallbackPage;
    if ($page < 1 || $page > 50) {
        $page = max(1, (int)$fallbackPage);
    }
    return array(
        'date' => bg_rec_date(isset($r['date']) ? $r['date'] : ''),
        'partNo' => bg_rec_cut(isset($r['partNo']) ? $r['partNo'] : '', 60),
        'process' => bg_rec_cut(isset($r['process']) ? $r['process'] : '', 40),
        'qty' => bg_round($qty),
        'price' => $price,
        'amount' => $amount,
        'page' => $page,
    );
}

function bg_rec_rows($src, $limit = 500)
{
    $out = array();
    if (!is_array($src)) {
        return $out;
    }
    foreach ($src as $r) {
        if (count($out) >= $limit) {
            break;
        }
        $row = bg_rec_row($r, 1);
        if ($row !== null) {
            $out[] = $row;
        }
    }
    return $out;
}

/* ================================================================ 系统明细 */

function bg_rec_workers($pdo)
{
    $out = array();
    $stmt = $pdo->query(
        "SELECT worker, COUNT(*) AS c FROM reports WHERE worker <> '' GROUP BY worker ORDER BY c DESC, worker LIMIT 200"
    );
    foreach ($stmt as $row) {
        $out[] = array('worker' => $row['worker'], 'count' => (int)$row['c']);
    }
    return $out;
}

function bg_rec_system_rows($pdo, $worker, $from, $to)
{
    $params = array(':w' => $worker);
    $where = array('r.worker = :w');
    if ($from !== '') {
        $params[':f'] = $from;
        $where[] = 'r.date >= :f';
    }
    if ($to !== '') {
        $params[':t'] = $to;
        $where[] = 'r.date <= :t';
    }
    $stmt = $pdo->prepare(
        'SELECT r.id AS report_id, r.no AS report_no, r.date, ri.part_no, ri.process, ri.qty, ri.price, ri.amount'
        . ' FROM reports r JOIN report_items ri ON ri.report_id = r.id'
        . ' WHERE ' . implode(' AND ', $where)
        . ' ORDER BY r.date, r.no, ri.sort, ri.id'
    );
    $stmt->execute($params);
    $out = array();
    foreach ($stmt as $row) {
        $out[] = array(
            'date' => (string)$row['date'],
            'partNo' => (string)$row['part_no'],
            'process' => (string)$row['process'],
            'qty' => (float)$row['qty'],
            'price' => $row['price'] === null ? null : bg_round((float)$row['price']),
            'amount' => bg_round((float)$row['amount']),
            'reportId' => (string)$row['report_id'],
            'reportNo' => (string)$row['report_no'],
        );
    }
    return $out;
}

/* ================================================================ 比对 */

function bg_rec_norm_proc($v)
{
    $s = str_replace(array('（', '）', '：'), array('(', ')', ''), (string)$v);
    $s = preg_replace('/\s+/u', '', $s);
    $s = preg_replace('/\(\d+\)$/', '', $s);
    return strtoupper($s);
}

function bg_rec_price_key($price)
{
    return $price === null ? '' : number_format((float)$price, 2, '.', '');
}

function bg_rec_group_rows($rows)
{
    $groups = array();
    foreach ($rows as $r) {
        if ($r['date'] === '' || $r['partNo'] === '' || $r['qty'] <= 0) {
            continue;
        }
        $part = bg_norm_key($r['partNo']);
        $proc = bg_rec_norm_proc($r['process']);
        $price = bg_rec_price_key($r['price']);
        $key = $r['date'] . '|' . $part . '|' . $proc . '|' . $price;
        if (!isset($groups[$key])) {
            $groups[$key] = array(
                'date' => $r['date'],
                'part' => $part,
                'proc' => $proc,
                'priceKey' => $price,
                'partNo' => $r['partNo'],
                'process' => (string)$r['process'],
                'price' => $r['price'],
                'qty' => 0,
                'amount' => 0,
                'rows' => array(),
            );
        }
        $groups[$key]['qty'] += $r['qty'];
        $groups[$key]['amount'] += $r['amount'] === null ? 0 : $r['amount'];
        if ($groups[$key]['process'] === '' && (string)$r['process'] !== '') {
            $groups[$key]['process'] = (string)$r['process'];
        }
        $groups[$key]['rows'][] = $r;
    }
    foreach ($groups as $k => $g) {
        $groups[$k]['qty'] = bg_round($g['qty']);
        $groups[$k]['amount'] = bg_round($g['amount']);
    }
    return $groups;
}

function bg_rec_group_ids($groups)
{
    $out = array();
    foreach ($groups as $g) {
        $out[] = $g;
    }
    /* 稳定顺序：日期、图号、单价 */
    usort($out, function ($a, $b) {
        if ($a['date'] !== $b['date']) {
            return strcmp($a['date'], $b['date']);
        }
        if ($a['part'] !== $b['part']) {
            return strcmp($a['part'], $b['part']);
        }
        return strcmp($a['priceKey'], $b['priceKey']);
    });
    return $out;
}

function bg_rec_index_groups($groups)
{
    $idx = array(1 => array(), 2 => array(), 3 => array(), 4 => array());
    foreach ($groups as $i => $g) {
        $idx[1][$g['date'] . '|' . $g['part'] . '|' . $g['proc'] . '|' . $g['priceKey']][] = $i;
        $idx[2][$g['date'] . '|' . $g['part'] . '|' . $g['priceKey']][] = $i;
        $idx[3][$g['date'] . '|' . $g['part'] . '|' . $g['proc']][] = $i;
        $idx[4][$g['date'] . '|' . $g['part']][] = $i;
    }
    return $idx;
}

function bg_rec_pick_system($pg, $sysGroups, $sysIdx, $used)
{
    $keys = array(
        1 => $pg['date'] . '|' . $pg['part'] . '|' . $pg['proc'] . '|' . $pg['priceKey'],
        2 => $pg['date'] . '|' . $pg['part'] . '|' . $pg['priceKey'],
        3 => $pg['date'] . '|' . $pg['part'] . '|' . $pg['proc'],
        4 => $pg['date'] . '|' . $pg['part'],
    );
    foreach ($keys as $level => $key) {
        if (!isset($sysIdx[$level][$key])) {
            continue;
        }
        $best = -1;
        $bestScore = 0;
        foreach ($sysIdx[$level][$key] as $i) {
            if (isset($used[$i])) {
                continue;
            }
            $g = $sysGroups[$i];
            $score = abs($pg['qty'] - $g['qty']) + abs($pg['amount'] - $g['amount']) / 100;
            if ($best < 0 || $score < $bestScore) {
                $best = $i;
                $bestScore = $score;
            }
        }
        if ($best >= 0) {
            return array($best, $level);
        }
    }
    return array(-1, 0);
}

function bg_rec_compare($photoRows, $systemRows, $photoTotal)
{
    $photoGroups = bg_rec_group_ids(bg_rec_group_rows($photoRows));
    $sysGroups = bg_rec_group_ids(bg_rec_group_rows($systemRows));
    $sysIdx = bg_rec_index_groups($sysGroups);
    $used = array();
    $groups = array();
    $counts = array('ok' => 0, 'diff' => 0, 'photoOnly' => 0, 'systemOnly' => 0);

    foreach ($photoGroups as $pg) {
        list($si, $level) = bg_rec_pick_system($pg, $sysGroups, $sysIdx, $used);
        $sg = $si >= 0 ? $sysGroups[$si] : null;
        if ($si >= 0) {
            $used[$si] = true;
        }
        $photoQty = $pg['qty'];
        $photoAmount = $pg['amount'];
        $sysQty = $sg ? $sg['qty'] : 0;
        $sysAmount = $sg ? $sg['amount'] : 0;
        $qtyDiff = bg_round($photoQty - $sysQty);
        $amountDiff = bg_round($photoAmount - $sysAmount);
        $qtySame = abs($qtyDiff) < 0.005;
        $amountSame = abs($amountDiff) < 0.005;
        /* 照片没识别到单价时不做单价判断，避免把缺价格误报成单价不符 */
        $priceKnown = $sg && $pg['price'] !== null && $sg['price'] !== null;
        $priceSame = $priceKnown ? abs((float)$pg['price'] - (float)$sg['price']) < 0.005 : true;
        $procSame = $sg ? $pg['proc'] === $sg['proc'] : false;

        if (!$sg) {
            $status = 'missing_system';
        } elseif (!$qtySame && !$amountSame) {
            $status = 'qty_amount_diff';
        } elseif (!$qtySame) {
            $status = 'qty_diff';
        } elseif (!$amountSame && !$priceSame) {
            $status = 'price_diff';
        } elseif (!$amountSame) {
            $status = 'amount_diff';
        } elseif (!$priceSame) {
            $status = 'price_diff';
        } elseif (!$procSame) {
            $status = 'process_diff';
        } else {
            $status = 'ok';
        }
        if ($status === 'ok') {
            $counts['ok']++;
        } elseif ($status === 'missing_system') {
            $counts['photoOnly']++;
            $counts['diff']++;
        } else {
            $counts['diff']++;
        }
        $groups[] = array(
            'status' => $status,
            'matchLevel' => $level,
            'date' => $pg['date'],
            'partNo' => $pg['partNo'],
            'photoProcess' => $pg['process'],
            'systemProcess' => $sg ? $sg['process'] : '',
            'photoPrice' => $pg['price'],
            'systemPrice' => $sg ? $sg['price'] : null,
            'photoQty' => $photoQty,
            'systemQty' => $sysQty,
            'qtyDiff' => $qtyDiff,
            'photoAmount' => $photoAmount,
            'systemAmount' => $sysAmount,
            'amountDiff' => $amountDiff,
            'photoRows' => $pg['rows'],
            'systemRows' => $sg ? $sg['rows'] : array(),
        );
    }

    /* 系统有、照片没有 */
    foreach ($sysGroups as $i => $sg) {
        if (isset($used[$i])) {
            continue;
        }
        $counts['systemOnly']++;
        $counts['diff']++;
        $groups[] = array(
            'status' => 'missing_photo',
            'matchLevel' => 0,
            'date' => $sg['date'],
            'partNo' => $sg['partNo'],
            'photoProcess' => '',
            'systemProcess' => $sg['process'],
            'photoPrice' => null,
            'systemPrice' => $sg['price'],
            'photoQty' => 0,
            'systemQty' => $sg['qty'],
            'qtyDiff' => bg_round(-$sg['qty']),
            'photoAmount' => 0,
            'systemAmount' => $sg['amount'],
            'amountDiff' => bg_round(-$sg['amount']),
            'photoRows' => array(),
            'systemRows' => $sg['rows'],
        );
    }

    usort($groups, function ($a, $b) {
        $ao = $a['status'] === 'ok' ? 1 : 0;
        $bo = $b['status'] === 'ok' ? 1 : 0;
        if ($ao !== $bo) {
            return $ao - $bo;
        }
        if ($a['date'] !== $b['date']) {
            return strcmp($a['date'], $b['date']);
        }
        return strcmp($a['partNo'], $b['partNo']);
    });

    $photoQty = 0;
    $photoAmount = 0;
    $invalid = array();
    $amountBad = array();
    foreach ($photoRows as $i => $r) {
        $photoQty += $r['qty'];
        $photoAmount += $r['amount'] === null ? 0 : $r['amount'];
        if ($r['date'] === '' || $r['partNo'] === '' || $r['qty'] <= 0) {
            $invalid[] = array('index' => $i + 1, 'row' => $r);
        }
        if ($r['price'] !== null && $r['amount'] !== null && abs($r['amount'] - $r['qty'] * $r['price']) > 0.005) {
            $amountBad[] = array('index' => $i + 1, 'row' => $r);
        }
    }
    $sysQty = 0;
    $sysAmount = 0;
    foreach ($systemRows as $r) {
        $sysQty += $r['qty'];
        $sysAmount += $r['amount'];
    }
    $totalQty = isset($photoTotal['qty']) && $photoTotal['qty'] !== null ? (float)$photoTotal['qty'] : null;
    $totalAmount = isset($photoTotal['amount']) && $photoTotal['amount'] !== null ? (float)$photoTotal['amount'] : null;

    return array(
        'generatedAt' => date('Y-m-d H:i:s'),
        'groups' => $groups,
        'counts' => $counts,
        'photoSummary' => array(
            'rows' => count($photoRows),
            'qty' => bg_round($photoQty),
            'amount' => bg_round($photoAmount),
            'totalQty' => $totalQty,
            'totalAmount' => $totalAmount,
            'totalQtyDiff' => $totalQty === null ? null : bg_round($totalQty - $photoQty),
            'totalAmountDiff' => $totalAmount === null ? null : bg_round($totalAmount - $photoAmount),
            'invalidRows' => $invalid,
            'amountBadRows' => $amountBad,
        ),
        'systemSummary' => array(
            'rows' => count($systemRows),
            'qty' => bg_round($sysQty),
            'amount' => bg_round($sysAmount),
        ),
    );
}
