<?php
/* 模块: lib/backup
   职责: 快照创建/清理/恢复、自动备份、清空业务数据
   依赖: lib/config lib/db
   注意: 恢复前会先存一份“恢复前”快照 */

/* ---------------- 快照：把当前数据库整份存到 data/snapshots，并记录元数据 ---------------- */

function bg_snapshot_meta_file()
{
    global $BACKUP_DIR;
    return $BACKUP_DIR . '/snapshots.json';
}

function bg_snapshot_meta_load()
{
    $file = bg_snapshot_meta_file();
    $out = array();
    if (!is_file($file)) {
        return $out;
    }
    $raw = @file_get_contents($file);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) {
        return $out;
    }
    foreach ($data as $name => $item) {
        if (is_string($name) && is_array($item)) {
            $out[$name] = $item;
        }
    }
    return $out;
}

function bg_snapshot_meta_save($meta)
{
    @file_put_contents(
        bg_snapshot_meta_file(),
        json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}

/* 校验快照文件名，返回可读路径，不存在返回空串 */
function bg_snapshot_path($name)
{
    global $BACKUP_DIR;
    $name = basename((string)$name);
    if (!preg_match('/^db-\d{8}-\d{6}-[\d.]{4}\.sqlite$/', $name)) {
        return '';
    }
    $path = $BACKUP_DIR . '/' . $name;
    return is_file($path) ? $path : '';
}

function bg_snapshot_counts()
{
    $pdo = bg_pdo();
    $out = array('parts' => 0, 'orders' => 0, 'reports' => 0);
    foreach (array_keys($out) as $k) {
        try {
            $out[$k] = (int)$pdo->query('SELECT COUNT(*) FROM ' . $k)->fetchColumn();
        } catch (Throwable $e) {
            $out[$k] = 0;
        }
    }
    return $out;
}

/* 自动备份状态：记录最近成功时间与失败原因，供备份面板展示 */
function bg_backup_status_load()
{
    global $BACKUP_DIR;
    $out = array('lastSuccessAt' => '', 'lastAutoAt' => '', 'lastError' => null);
    $file = $BACKUP_DIR . '/status.json';
    if (!is_file($file)) {
        return $out;
    }
    $raw = @file_get_contents($file);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) {
        return $out;
    }
    if (isset($data['lastSuccessAt']) && is_string($data['lastSuccessAt'])) {
        $out['lastSuccessAt'] = $data['lastSuccessAt'];
    }
    if (isset($data['lastAutoAt']) && is_string($data['lastAutoAt'])) {
        $out['lastAutoAt'] = $data['lastAutoAt'];
    }
    if (isset($data['lastError']) && is_array($data['lastError'])) {
        $out['lastError'] = $data['lastError'];
    }
    return $out;
}

function bg_backup_status_save($status)
{
    global $BACKUP_DIR;
    @file_put_contents(
        $BACKUP_DIR . '/status.json',
        json_encode($status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}

/* 快照完整性校验：文件非空，且 SQLite integrity_check 为 ok */
function bg_snapshot_verify($path)
{
    if (!is_file($path) || (int)@filesize($path) <= 0) {
        return false;
    }
    try {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $res = $pdo->query('PRAGMA integrity_check')->fetchColumn();
        $pdo = null;
        return strtolower(trim((string)$res)) === 'ok';
    } catch (Throwable $e) {
        return false;
    }
}

function bg_snapshot_create($reason = 'manual', $note = '')
{
    global $BACKUP_DIR, $DB_FILE;
    if (!is_file($DB_FILE)) {
        return null;
    }
    $name = 'db-' . date('Ymd-His') . '-' . sprintf('%04d', random_int(0, 9999)) . '.sqlite';
    $target = $BACKUP_DIR . '/' . $name;
    $pdo = bg_pdo();
    try {
        $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
    } catch (Throwable $e) {
        if (!@copy($DB_FILE, $target)) {
            throw new RuntimeException('创建快照失败：' . $e->getMessage());
        }
    }
    /* 文件不完整（磁盘满 / 复制中断）时不写元数据，并让调用方知道失败 */
    if (!bg_snapshot_verify($target)) {
        @unlink($target);
        throw new RuntimeException('快照校验失败：备份文件不完整');
    }
    $counts = bg_snapshot_counts();
    $meta = bg_snapshot_meta_load();
    $meta[$name] = array(
        'file' => $name,
        'reason' => (string)$reason,
        'note' => (string)$note,
        'createdAt' => date('Y-m-d H:i:s'),
        'bytes' => (int)@filesize($target),
        'parts' => $counts['parts'],
        'orders' => $counts['orders'],
        'reports' => $counts['reports'],
    );
    bg_snapshot_meta_save($meta);
    bg_snapshot_prune();
    /* 只有快照真正落盘并通过校验后才更新成功状态 */
    $status = bg_backup_status_load();
    $status['lastSuccessAt'] = date('Y-m-d H:i:s');
    if ($reason === 'auto') {
        $status['lastAutoAt'] = $status['lastSuccessAt'];
    }
    $status['lastError'] = null;
    bg_backup_status_save($status);
    return $meta[$name];
}

/* 自动快照保留 20 份，手动快照保留 60 份；顺手补齐/清理元数据 */
function bg_snapshot_prune()
{
    global $BACKUP_DIR;
    $meta = bg_snapshot_meta_load();
    $files = glob($BACKUP_DIR . '/db-*.sqlite');
    if (!is_array($files)) {
        $files = array();
    }
    $changed = false;
    $onDisk = array();
    foreach ($files as $f) {
        $name = basename($f);
        $onDisk[$name] = true;
        if (!isset($meta[$name])) {
            $meta[$name] = array(
                'file' => $name,
                'reason' => 'auto',
                'note' => '',
                'createdAt' => date('Y-m-d H:i:s', (int)@filemtime($f)),
                'bytes' => (int)@filesize($f),
                'parts' => 0,
                'orders' => 0,
                'reports' => 0,
            );
            $changed = true;
        }
    }
    foreach (array_keys($meta) as $name) {
        if (!isset($onDisk[$name])) {
            unset($meta[$name]);
            $changed = true;
        }
    }
    $auto = array();
    $manual = array();
    foreach ($meta as $name => $m) {
        if (isset($m['reason']) && $m['reason'] === 'auto') {
            $auto[] = $name;
        } else {
            $manual[] = $name;
        }
    }
    sort($auto);
    sort($manual);
    while (count($auto) > 20) {
        $name = array_shift($auto);
        @unlink($BACKUP_DIR . '/' . $name);
        unset($meta[$name]);
        $changed = true;
    }
    while (count($manual) > 60) {
        $name = array_shift($manual);
        @unlink($BACKUP_DIR . '/' . $name);
        unset($meta[$name]);
        $changed = true;
    }
    if ($changed) {
        bg_snapshot_meta_save($meta);
    }
    return $meta;
}

/* 用已有快照文件覆盖当前数据库（不做校验与额外备份）；供恢复与自动回滚复用 */
function bg_snapshot_overwrite($src)
{
    global $DB_FILE, $BG_PDO, $BG_SNAP;
    $pdo = bg_pdo();
    try {
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    } catch (Throwable $e) {
        /* 校验点失败不影响后续覆盖 */
    }
    $BG_PDO = null;
    $BG_SNAP = null;
    @unlink($DB_FILE . '-wal');
    @unlink($DB_FILE . '-shm');
    if (!@copy($src, $DB_FILE)) {
        throw new RuntimeException('写入数据库失败，请检查 data 目录权限');
    }
}

/* 用快照覆盖当前数据库；覆盖前先自动存一份“恢复前”快照，返回该快照元信息 */
function bg_snapshot_restore($name)
{
    $src = bg_snapshot_path($name);
    if ($src === '') {
        throw new RuntimeException('快照不存在，可能已被清理');
    }
    $pre = bg_snapshot_create('pre-restore', '恢复《' . basename($src) . '》前自动备份');
    bg_snapshot_overwrite($src);
    return $pre;
}

/* 恢复后条数校验：与期望条数比对，不一致时用恢复前快照覆盖回滚，并写校验日志 */
function bg_restore_verify($expect, $before, $preFile, $target)
{
    $after = bg_snapshot_counts();
    $mismatch = array();
    foreach (array('parts', 'orders', 'reports') as $k) {
        if (!isset($expect[$k]) || !is_numeric($expect[$k])) {
            continue;
        }
        if ((int)$after[$k] !== (int)$expect[$k]) {
            $mismatch[] = $k;
        }
    }
    $rolledBack = false;
    if ($mismatch) {
        $prePath = (string)$preFile !== '' ? bg_snapshot_path($preFile) : '';
        if ($prePath !== '') {
            bg_snapshot_overwrite($prePath);
            $after = bg_snapshot_counts();
            $rolledBack = true;
        }
    }
    bg_log_write(array(
        'action' => 'restore_verify',
        'target' => (string)$target,
        'before' => $before,
        'after' => $after,
        'expected' => $expect,
        'mismatch' => $mismatch,
        'rollback' => $rolledBack,
    ));
    return array('ok' => count($mismatch) === 0, 'rolledBack' => $rolledBack, 'mismatch' => $mismatch);
}

function bg_backup_once()
{
    global $DB_FILE, $BACKUP_DIR;
    if (!is_file($DB_FILE)) {
        return;
    }
    $stamp = $BACKUP_DIR . '/.last';
    $last = 0;
    if (is_file($stamp)) {
        $last = (int)@file_get_contents($stamp);
    }
    if ($last > 0 && time() - $last < 43200) {
        return;
    }
    $status = bg_backup_status_load();
    $lastError = isset($status['lastError']) && is_array($status['lastError']) ? $status['lastError'] : null;
    /* 失败后 10 分钟内不重试，避免每次请求都重复失败拖慢页面 */
    if ($lastError && isset($lastError['ts']) && time() - (int)$lastError['ts'] < 600) {
        return;
    }
    try {
        $item = bg_snapshot_create('auto', '');
        if (!$item) {
            return;
        }
        /* 快照成功后再更新时间戳，失败时下个请求仍会重试 */
        @file_put_contents($stamp, (string)time());
    } catch (Throwable $e) {
        $status = bg_backup_status_load();
        $status['lastError'] = array(
            'at' => date('Y-m-d H:i:s'),
            'ts' => time(),
            'message' => $e->getMessage(),
        );
        bg_backup_status_save($status);
        @error_log('[baogong] auto backup failed: ' . $e->getMessage());
    }
}

function bg_backup_force($reason = 'manual', $note = '')
{
    return bg_snapshot_create($reason, $note);
}

/* 递归删除目录内文件与子目录（保留目录本身），返回删除的文件数 */
function bg_clear_dir_files($dir)
{
    $items = @scandir($dir);
    if (!is_array($items)) {
        return 0;
    }
    $n = 0;
    foreach ($items as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $path = $dir . '/' . $f;
        if (is_dir($path)) {
            $n += bg_clear_dir_files($path);
            @rmdir($path);
        } elseif (@unlink($path)) {
            $n++;
        }
    }
    return $n;
}

/* 清空全部业务数据：零件 / 订单 / 报工单、全部图片、识别日志与审查记录；快照保留，便于误清除后恢复 */
function bg_data_clear()
{
    global $PART_IMG_DIR, $ATT_IMG_DIR, $DRAW_DIR, $DATA_DIR, $BG_SNAP;
    $counts = bg_snapshot_counts();
    $pdo = bg_pdo();
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM report_items');
        $pdo->exec('DELETE FROM reports');
        $pdo->exec('DELETE FROM orders');
        $pdo->exec('DELETE FROM parts');
        /* 清空业务数据的同时重置单号序列，下次从 01 开始 */
        $pdo->exec('DELETE FROM seq');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $images = 0;
    foreach (array($PART_IMG_DIR, $ATT_IMG_DIR, $DRAW_DIR) as $dir) {
        $items = @scandir($dir);
        if (!is_array($items)) {
            continue;
        }
        foreach ($items as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            if (is_file($dir . '/' . $f) && @unlink($dir . '/' . $f)) {
                $images++;
            }
        }
    }
    /* 识别与审查数据：审查工作台列表来自 OCR 日志，逐条判定存在审查记录与归档。
       handwriting_lexicon.json 是人工积累的词库资产，不随业务数据清除。 */
    $logs = bg_clear_dir_files($DATA_DIR . '/ocr-logs');
    $reviews = 0;
    $reviewFile = $DATA_DIR . '/handwriting_review.json';
    if (is_file($reviewFile) && @unlink($reviewFile)) {
        $reviews = 1;
    }
    bg_clear_dir_files($DATA_DIR . '/review-archive');
    $BG_SNAP = null;
    return array(
        'cleared' => $counts,
        'images' => $images,
        'logs' => $logs,
        'reviews' => $reviews,
    );
}
