<?php
/* 模块: actions/orders
   Action: orders.list orders.search orders.get orders.detail order.create order.update order.delete order.merge orders.repair_merged
   职责: 订单查询、报工轨迹汇总与增删改，附带已报量、剩余量与报工次数
   依赖: lib/repo lib/validate lib/query
   注意: 已报量来自报工明细，勿重复累计 */

function act_orders_list()
{
    $pdo = bg_pdo();
    $q = bg_get('q', 100);
    $from = bg_get('from', 10);
    $to = bg_get('to', 10);
    list($page, $size, $offset) = bg_page();
    $params = array();
    $w = bg_date_where($params, 'o', $from, $to, 'od');
    $w[] = bg_like_any($params, $q, array('o.no', 'o.part_no', 'o.part_name', 'o.process', 'o.note'), 'oq');
    $where = implode(' AND ', $w);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM orders o WHERE ' . $where);
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare(
        'SELECT o.* FROM orders o WHERE ' . $where .
        ' ORDER BY COALESCE(o.date, \'\') DESC, COALESCE(o.created_at, \'\') DESC, o.id DESC LIMIT ' . $size . ' OFFSET ' . $offset
    );
    $stmt->execute($params);
    $items = array();
    foreach ($stmt as $row) {
        $items[] = bg_order_row($row);
    }
    $items = bg_orders_enrich($pdo, $items);
    bg_json(200, array(
        'ok' => true,
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'pageSize' => $size,
        'hasMore' => $offset + count($items) < $total,
    ));
    return;
}

function act_orders_search()
{
    $pdo = bg_pdo();
    $partId = bg_get('partId', 60);
    $process = bg_get('process', 100);
    $q = bg_get('q', 100);
    $exclude = bg_get('excludeReportId', 60);
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
    if ($limit < 1) {
        $limit = 50;
    }
    if ($limit > 100) {
        $limit = 100;
    }
    $params = array();
    $w = array();
    if ($partId !== '') {
        $w[] = 'o.part_id = :pid';
        $params[':pid'] = $partId;
    }
    if ($process !== '') {
        $w[] = "(o.process = '' OR o.process = :proc)";
        $params[':proc'] = $process;
    }
    $w[] = bg_like_any($params, $q, array('o.no', 'o.part_no', 'o.part_name', 'o.process', 'o.note'), 'os');
    $where = implode(' AND ', $w);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM orders o WHERE ' . $where);
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare(
        'SELECT o.* FROM orders o WHERE ' . $where .
        ' ORDER BY COALESCE(o.date, \'\') DESC, COALESCE(o.created_at, \'\') DESC, o.id DESC LIMIT ' . $limit
    );
    $stmt->execute($params);
    $items = array();
    foreach ($stmt as $row) {
        $items[] = bg_order_row($row);
    }
    $items = bg_orders_enrich($pdo, $items, $exclude);
    bg_json(200, array('ok' => true, 'items' => $items, 'total' => $total));
    return;
}

function act_orders_get()
{
    $pdo = bg_pdo();
    $id = bg_get('id', 60);
    if ($id === '') {
        bg_fail(400, '缺少订单 id');
    }
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $stmt->execute(array($id));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        bg_fail(404, '订单不存在');
    }
    $list = bg_orders_enrich($pdo, array(bg_order_row($row)));
    bg_json(200, array('order' => $list[0]));
    return;
}

/* 订单详情：订单本身 + 每次报工明细 + 按日期汇总，供订单轨迹页使用 */
function act_orders_detail()
{
    $pdo = bg_pdo();
    $id = bg_get('id', 60);
    if ($id === '') {
        bg_fail(400, '缺少订单 id');
    }
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
    $stmt->execute(array($id));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        bg_fail(404, '订单不存在');
    }
    $list = bg_orders_enrich($pdo, array(bg_order_row($row)));
    $order = $list[0];

    $stmt = $pdo->prepare(
        'SELECT r.id AS report_id, r.no AS report_no, r.date AS report_date, r.worker, r.workshop, r.note, r.images,
                ri.part_no, ri.part_name, ri.process, ri.qty, ri.price, ri.amount
         FROM report_items ri JOIN reports r ON r.id = ri.report_id
         WHERE COALESCE(NULLIF(ri.order_id, \'\'), r.order_id) = ?
         ORDER BY COALESCE(r.date, \'\') DESC, COALESCE(r.created_at, \'\') DESC, ri.sort, ri.id'
    );
    $stmt->execute(array($id));

    $reports = array();
    $days = array();
    foreach ($stmt as $it) {
        $rid = $it['report_id'];
        $date = isset($it['report_date']) ? (string)$it['report_date'] : '';
        if (!isset($reports[$rid])) {
            $imgs = json_decode(isset($it['images']) ? (string)$it['images'] : '[]', true);
            $reports[$rid] = array(
                'id' => $rid,
                'no' => $it['report_no'],
                'date' => $date,
                'worker' => isset($it['worker']) ? $it['worker'] : '',
                'workshop' => isset($it['workshop']) ? $it['workshop'] : '',
                'note' => isset($it['note']) ? $it['note'] : '',
                'images' => is_array($imgs) ? $imgs : array(),
                'qty' => 0,
                'amount' => 0,
                'items' => array(),
            );
            if (!isset($days[$date])) {
                $days[$date] = array('date' => $date, 'qty' => 0, 'amount' => 0, 'reports' => array());
            }
            $days[$date]['reports'][] = $rid;
        }
        $qty = (float)$it['qty'];
        $amount = (float)$it['amount'];
        $reports[$rid]['items'][] = array(
            'partNo' => isset($it['part_no']) ? $it['part_no'] : '',
            'partName' => isset($it['part_name']) ? $it['part_name'] : '',
            'process' => isset($it['process']) ? $it['process'] : '',
            'qty' => $qty,
            'price' => (float)$it['price'],
            'amount' => $amount,
        );
        $reports[$rid]['qty'] += $qty;
        $reports[$rid]['amount'] += $amount;
        $days[$date]['qty'] += $qty;
        $days[$date]['amount'] += $amount;
    }

    $reportList = array_values($reports);
    $dayList = array();
    foreach ($days as $d) {
        $dayList[] = array(
            'date' => $d['date'],
            'qty' => $d['qty'],
            'amount' => $d['amount'],
            'reportIds' => $d['reports'],
        );
    }
    bg_json(200, array(
        'order' => $order,
        'reports' => $reportList,
        'days' => $dayList,
        'trace' => array(
            'times' => $order['reportTimes'],
            'days' => count($dayList),
            'qty' => $order['reportedQty'],
            'amount' => $order['reportedAmount'],
            'firstDate' => $order['firstReportDate'],
            'lastDate' => $order['lastReportDate'],
        ),
    ));
    return;
}

function act_order_create()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $body = bg_body();
    $in = isset($body['order']) && is_array($body['order']) ? $body['order'] : $body;
    $pdo = bg_pdo();
    $date = bg_date(isset($in['date']) ? $in['date'] : '');
    $partId = isset($in['partId']) && is_string($in['partId']) ? $in['partId'] : '';
    $part = $partId !== '' ? bg_part_by_id($pdo, $partId) : null;
    $in['no'] = isset($in['no']) && is_string($in['no']) ? trim($in['no']) : '';

    $pdo->beginTransaction();
    try {
        if ($in['no'] === '') {
            $in['no'] = bg_seq_next_no($pdo, 'orders', 'PO' . str_replace('-', '', $date) . '-');
        }
        $conflict = bg_order_row_by_no($pdo, $in['no']);
        $order = bg_normalize_order($in, null, $part ? array($part) : array(), $conflict ? array($conflict) : array());
        bg_order_insert($pdo, $order);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (bg_unique_error($e)) {
            bg_fail(400, '订单号「' . $in['no'] . '」已存在');
        }
        throw $e;
    }
    bg_json(200, array('order' => $order));
    return;
}

function act_order_update()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
    $body = bg_body();
    $in = isset($body['order']) && is_array($body['order']) ? $body['order'] : $body;
    $pdo = bg_pdo();
    $existing = bg_order_by_id($pdo, $id);
    if (!$existing) {
        bg_fail(404, '订单不存在');
    }
    if (isset($in['updatedAt']) && is_string($in['updatedAt']) && $in['updatedAt'] !== ''
        && $in['updatedAt'] !== $existing['updatedAt']) {
        bg_fail(409, '该订单已被他人修改，请刷新后重试');
    }
    $date = bg_date(isset($in['date']) ? $in['date'] : '');
    $partId = isset($in['partId']) && is_string($in['partId']) ? $in['partId'] : '';
    $part = $partId !== '' ? bg_part_by_id($pdo, $partId) : null;
    $in['no'] = isset($in['no']) && is_string($in['no']) ? trim($in['no']) : '';

    $pdo->beginTransaction();
    try {
        if ($in['no'] === '') {
            $in['no'] = bg_seq_next_no($pdo, 'orders', 'PO' . str_replace('-', '', $date) . '-');
        }
        $conflict = bg_order_row_by_no($pdo, $in['no']);
        $order = bg_normalize_order($in, $existing, $part ? array($part) : array(), $conflict ? array($conflict) : array());
        if (bg_order_update($pdo, $order, $existing['updatedAt']) < 1) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            bg_fail(409, '该订单已被他人修改，请刷新后重试');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (bg_unique_error($e)) {
            bg_fail(400, '订单号「' . $in['no'] . '」已存在');
        }
        throw $e;
    }
    bg_json(200, array('order' => $order));
    return;
}

function act_order_delete()
{
    $id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
    $pdo = bg_pdo();
    if (bg_order_delete($pdo, $id) < 1) {
        bg_fail(404, '订单不存在');
    }
    bg_json(200, array('ok' => true));
    return;
}

/* 把源订单并入目标订单：报工记录改挂目标，数量取最大值，源订单删除 */
function act_order_merge()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $body = bg_body();
    $sourceId = isset($body['sourceId']) && is_string($body['sourceId']) ? $body['sourceId'] : '';
    $targetId = isset($body['targetId']) && is_string($body['targetId']) ? $body['targetId'] : '';
    if ($sourceId === '' || $targetId === '') {
        bg_fail(400, '请选择要合并的两个订单');
    }
    $pdo = bg_pdo();
    $pdo->beginTransaction();
    try {
        $result = bg_order_merge_into($pdo, $sourceId, $targetId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof RuntimeException) {
            bg_fail(400, $e->getMessage());
        }
        throw $e;
    }
    $list = bg_orders_enrich($pdo, array($result['order']));
    bg_json(200, array('ok' => true, 'order' => $list[0], 'moved' => $result['moved']));
    return;
}

/* 修复历史数据：报工日期早于所属自动订单日期（旧报工被并入新日期订单）。
   只看备注为「报工自动创建」的订单；按 报工日期 + 零件 + 工序 分组，
   能并入同日期或更早的未报满订单就并入，否则按报工日期新建自动订单。
   apply 为空时只返回检查结果，便于前端确认后再修复。 */
function act_orders_repair_merged()
{
    global $method;
    if ($method !== 'POST') {
        bg_fail(405, '请求方法不支持');
    }
    $body = bg_body();
    $apply = !empty($body['apply']);
    $pdo = bg_pdo();
    $sql = 'SELECT ri.id AS item_id, ri.report_id, ri.part_id, ri.part_no, ri.part_name, ri.process,
                   ri.qty, ri.order_id, ri.order_no,
                   r.no AS report_no, r.date AS report_date,
                   o.no AS order_no_old, o.date AS order_date
            FROM report_items ri
            JOIN reports r ON r.id = ri.report_id
            JOIN orders o ON o.id = ri.order_id
            WHERE COALESCE(ri.order_id, \'\') <> \'\'
              AND COALESCE(r.date, \'\') <> \'\'
              AND COALESCE(o.date, \'\') <> \'\'
              AND r.date < o.date
              AND o.note LIKE \'报工自动创建%\'
            ORDER BY r.date, ri.report_id, ri.sort, ri.id';
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $total = count($rows);
    $affected = array();
    foreach ($rows as $row) {
        $affected[$row['report_id']] = true;
    }
    if (!$apply) {
        $samples = array();
        foreach (array_slice($rows, 0, 10) as $row) {
            $samples[] = array(
                'reportNo' => $row['report_no'],
                'reportDate' => $row['report_date'],
                'orderNo' => $row['order_no_old'],
                'orderDate' => $row['order_date'],
                'partNo' => $row['part_no'],
                'process' => $row['process'],
                'qty' => (float)$row['qty'],
            );
        }
        bg_json(200, array(
            'ok' => true,
            'apply' => false,
            'items' => $total,
            'reports' => count($affected),
            'samples' => $samples,
        ));
        return;
    }
    if (!$total) {
        bg_json(200, array(
            'ok' => true, 'apply' => true, 'items' => 0, 'reports' => 0,
            'ordersCreated' => 0, 'ordersReused' => 0, 'ordersRemoved' => 0,
        ));
        return;
    }

    $groups = array();
    $oldOrderIds = array();
    foreach ($rows as $row) {
        $key = $row['report_date'] . "\x1f" . $row['part_id'] . "\x1f" . $row['process'];
        if (!isset($groups[$key])) {
            $groups[$key] = array(
                'date' => $row['report_date'],
                'partId' => $row['part_id'],
                'process' => $row['process'],
                'rows' => array(),
            );
        }
        $groups[$key]['rows'][] = $row;
        $oldOrderIds[$row['order_id']] = true;
    }

    $created = 0;
    $reused = 0;
    $moved = 0;
    $removed = 0;
    $pdo->beginTransaction();
    try {
        $updItem = $pdo->prepare('UPDATE report_items SET order_id = ?, order_no = ? WHERE id = ?');
        foreach ($groups as $group) {
            $first = $group['rows'][0];
            $order = bg_order_find_reusable($pdo, $group['partId'], (string)$group['process'], $group['date']);
            if ($order) {
                $reused++;
            } else {
                $qty = 0;
                foreach ($group['rows'] as $row) {
                    $qty += (float)$row['qty'];
                }
                $no = bg_seq_next_no($pdo, 'orders', 'PO' . str_replace('-', '', $group['date']) . '-');
                $now = gmdate('Y-m-d\TH:i:s\Z');
                $order = array(
                    'id' => bg_uuid(),
                    'no' => $no,
                    'date' => $group['date'],
                    'partId' => $first['part_id'],
                    'partNo' => isset($first['part_no']) ? $first['part_no'] : '',
                    'partName' => isset($first['part_name']) ? $first['part_name'] : '',
                    'process' => (string)$group['process'],
                    'qty' => bg_round($qty),
                    'note' => '报工自动创建',
                    'createdAt' => $now,
                    'updatedAt' => $now,
                );
                bg_order_insert($pdo, $order);
                $created++;
            }
            foreach ($group['rows'] as $row) {
                $updItem->execute(array($order['id'], $order['no'], $row['item_id']));
                $moved++;
            }
        }
        /* 表头订单号跟随第一条明细，保持列表展示一致 */
        $updHead = $pdo->prepare(
            'UPDATE reports SET
               order_id = (SELECT order_id FROM report_items WHERE report_id = reports.id ORDER BY sort, id LIMIT 1),
               order_no = (SELECT order_no FROM report_items WHERE report_id = reports.id ORDER BY sort, id LIMIT 1)
             WHERE id = ?'
        );
        foreach (array_keys($affected) as $rid) {
            $updHead->execute(array($rid));
        }
        $removed = bg_order_cleanup_auto($pdo, array_keys($oldOrderIds));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    bg_json(200, array(
        'ok' => true,
        'apply' => true,
        'items' => $moved,
        'reports' => count($affected),
        'ordersCreated' => $created,
        'ordersReused' => $reused,
        'ordersRemoved' => $removed,
    ));
    return;
}
