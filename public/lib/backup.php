<?php
/* 模块: lib/backup
   职责: 快照元数据、自动备份状态、自动备份触发、清空业务数据
   依赖: lib/config lib/db lib/snapshot
   注意: 增量快照的创建/恢复/清理在 lib/snapshot */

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
    /* 缩略图缓存随图片一起清除，避免残留已删除图片的派生文件 */
    bg_clear_dir_files(dirname($PART_IMG_DIR) . '/thumbs');
    /* 识别与审查数据：审查工作台列表来自 OCR 日志，逐条判定存在审查记录与归档。
       handwriting_lexicon.json 是人工积累的词库资产，不随业务数据清除。 */
    $logs = bg_clear_dir_files($DATA_DIR . '/ocr-logs');
    $reviews = 0;
    $reviewFile = $DATA_DIR . '/handwriting_review.json';
    if (is_file($reviewFile) && @unlink($reviewFile)) {
        $reviews = 1;
    }
    bg_clear_dir_files($DATA_DIR . '/review-archive');
    /* 汇总表核对批次与原图记录随业务数据一起清除 */
    bg_clear_dir_files($DATA_DIR . '/reconcile/batches');
    bg_clear_dir_files($DATA_DIR . '/reconcile');
    @rmdir($DATA_DIR . '/reconcile/batches');
    @rmdir($DATA_DIR . '/reconcile');
    $BG_SNAP = null;
    return array(
        'cleared' => $counts,
        'images' => $images,
        'logs' => $logs,
        'reviews' => $reviews,
    );
}
