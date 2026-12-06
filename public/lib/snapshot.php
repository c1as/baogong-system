<?php
/* 模块: lib/snapshot
   职责: 增量快照（块级去重 + gzip）创建/清理/恢复/下载/回收、旧快照兼容
   依赖: lib/config lib/db lib/backup
   注意: 清单最后写入；块与清单均原子落盘；创建/删除/回收共用文件锁 */

if (!defined('BG_SNAP_CHUNK')) {
    define('BG_SNAP_CHUNK', 65536);
}

/* ---------------- 增量快照：清单 + 去重块 ---------------- */

function bg_snapshot_manifest_name_ok($name)
{
    return (bool)preg_match('/^db-\d{8}-\d{6}-[\d.]{4}\.json$/', (string)$name);
}

function bg_snapshot_manifest_path($name)
{
    global $BACKUP_DIR;
    $name = basename((string)$name);
    if (!bg_snapshot_manifest_name_ok($name)) {
        return '';
    }
    return $BACKUP_DIR . '/' . $name;
}

/* 统一解析：新格式返回清单，旧格式返回 sqlite；不存在返回 null */
function bg_snapshot_resolve($name)
{
    $name = basename((string)$name);
    $path = bg_snapshot_manifest_path($name);
    if ($path !== '' && is_file($path)) {
        return array('format' => 'incremental', 'path' => $path);
    }
    $path = bg_snapshot_path($name);
    if ($path !== '') {
        return array('format' => 'legacy', 'path' => $path);
    }
    return null;
}

function bg_snapshot_manifest_read($name)
{
    $path = bg_snapshot_manifest_path($name);
    if ($path === '' || !is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $m = json_decode($raw, true);
    if (!is_array($m) || !isset($m['v']) || (int)$m['v'] !== 1) {
        return null;
    }
    if (!isset($m['chunkSize']) || (int)$m['chunkSize'] !== BG_SNAP_CHUNK) {
        return null;
    }
    if (!isset($m['logicalBytes']) || !is_numeric($m['logicalBytes']) || (int)$m['logicalBytes'] <= 0) {
        return null;
    }
    if (!isset($m['sha256']) || !is_string($m['sha256']) || !preg_match('/^[0-9a-f]{64}$/', $m['sha256'])) {
        return null;
    }
    if (!isset($m['chunks']) || !is_array($m['chunks'])) {
        return null;
    }
    foreach ($m['chunks'] as $h) {
        if (!is_string($h) || !preg_match('/^[0-9a-f]{64}$/', $h)) {
            return null;
        }
    }
    $logical = (int)$m['logicalBytes'];
    if (count($m['chunks']) !== (int)ceil($logical / BG_SNAP_CHUNK)) {
        return null;
    }
    $m['logicalBytes'] = $logical;
    $m['bytes'] = $logical;
    $m['file'] = basename((string)$name);
    $m['reason'] = isset($m['reason']) && is_string($m['reason']) ? $m['reason'] : 'manual';
    $m['note'] = isset($m['note']) && is_string($m['note']) ? $m['note'] : '';
    if (!isset($m['createdAt']) || !is_string($m['createdAt'])) {
        $m['createdAt'] = date('Y-m-d H:i:s', (int)@filemtime($path));
    }
    foreach (array('parts', 'orders', 'reports') as $k) {
        if (!isset($m[$k]) || !is_numeric($m[$k])) {
            $m[$k] = 0;
        }
    }
    return $m;
}

function bg_snapshot_manifest_write($name, $m)
{
    $path = bg_snapshot_manifest_path($name);
    if ($path === '') {
        throw new RuntimeException('快照名称不合法');
    }
    $tmp = $path . '.tmp-' . getmypid() . '-' . random_int(1000, 9999);
    $json = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('写入快照清单失败，请检查 data/snapshots 目录权限');
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('写入快照清单失败，请检查 data/snapshots 目录权限');
    }
}

function bg_snapshot_manifests()
{
    global $BACKUP_DIR;
    $out = array();
    $files = glob($BACKUP_DIR . '/db-*.json');
    if (!is_array($files)) {
        return $out;
    }
    foreach ($files as $f) {
        $name = basename($f);
        $m = bg_snapshot_manifest_read($name);
        if (is_array($m)) {
            $out[$name] = $m;
        }
    }
    return $out;
}

function bg_snapshot_blob_path($hash)
{
    global $BACKUP_DIR;
    return $BACKUP_DIR . '/blobs/' . substr((string)$hash, 0, 2) . '/' . $hash . '.gz';
}

/* 块已存在则复用；否则 gzip 后临时文件原子改名 */
function bg_snapshot_blob_put($hash, $raw)
{
    $path = bg_snapshot_blob_path($hash);
    if (is_file($path) && (int)@filesize($path) > 0) {
        return;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('创建快照块目录失败，请检查 data/snapshots 目录权限');
    }
    $gz = gzencode($raw, 6);
    if ($gz === false) {
        throw new RuntimeException('压缩快照数据块失败');
    }
    $tmp = $path . '.tmp-' . getmypid() . '-' . random_int(1000, 9999);
    if (@file_put_contents($tmp, $gz, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('写入快照数据块失败，请检查磁盘空间');
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('写入快照数据块失败，请检查 data/snapshots 目录权限');
    }
}

function bg_snapshot_blob_get($hash)
{
    $path = bg_snapshot_blob_path($hash);
    if (!is_file($path)) {
        return false;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return false;
    }
    return @gzdecode($raw);
}

function bg_snapshot_lock()
{
    global $BACKUP_DIR;
    $fp = @fopen($BACKUP_DIR . '/.snap.lock', 'c');
    if (!$fp) {
        throw new RuntimeException('无法创建快照锁文件，请检查 data/snapshots 目录权限');
    }
    if (!flock($fp, LOCK_EX)) {
        @fclose($fp);
        throw new RuntimeException('快照目录正在被占用，请稍后重试');
    }
    return $fp;
}

function bg_snapshot_unlock($fp)
{
    if ($fp) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

function bg_snapshot_dir_bytes($dir)
{
    if (!is_dir($dir)) {
        return 0;
    }
    $items = @scandir($dir);
    if (!is_array($items)) {
        return 0;
    }
    $sum = 0;
    foreach ($items as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $path = $dir . '/' . $f;
        if (is_dir($path)) {
            $sum += bg_snapshot_dir_bytes($path);
        } elseif (substr($f, -3) === '.gz') {
            $sum += (int)@filesize($path);
        }
    }
    return $sum;
}

/* 把增量快照拼回临时 sqlite 并校验，成功返回临时文件路径 */
function bg_snapshot_assemble($name)
{
    global $BACKUP_DIR;
    $m = bg_snapshot_manifest_read($name);
    if ($m === null) {
        throw new RuntimeException('快照清单损坏，无法恢复');
    }
    $tmp = $BACKUP_DIR . '/.tmp-restore-' . getmypid() . '-' . random_int(1000, 9999) . '.sqlite';
    $out = @fopen($tmp, 'wb');
    if (!$out) {
        throw new RuntimeException('创建恢复临时文件失败，请检查 data 目录权限');
    }
    $lock = null;
    try {
        $lock = bg_snapshot_lock();
        $hash = hash_init('sha256');
        $written = 0;
        foreach ($m['chunks'] as $h) {
            $raw = bg_snapshot_blob_get($h);
            if ($raw === false) {
                throw new RuntimeException('快照数据块缺失，无法恢复');
            }
            hash_update($hash, $raw);
            if (@fwrite($out, $raw) === false) {
                throw new RuntimeException('写入恢复临时文件失败，请检查磁盘空间');
            }
            $written += strlen($raw);
        }
        @fclose($out);
        $out = null;
        if ($written !== (int)$m['logicalBytes']) {
            throw new RuntimeException('快照校验失败：数据长度不一致');
        }
        if (!hash_equals($m['sha256'], hash_final($hash))) {
            throw new RuntimeException('快照校验失败：数据内容不一致');
        }
        if (!bg_snapshot_verify($tmp)) {
            throw new RuntimeException('快照校验失败：备份文件不完整');
        }
        return $tmp;
    } catch (Throwable $e) {
        if ($out) {
            @fclose($out);
        }
        @unlink($tmp);
        throw $e;
    } finally {
        bg_snapshot_unlock($lock);
    }
}

/* 旧新两种格式统一列表；totalBytes 为去重后实际磁盘占用 */
function bg_snapshot_items()
{
    global $BACKUP_DIR;
    $items = array();
    $manifests = bg_snapshot_manifests();
    $refs = array();
    foreach ($manifests as $m) {
        foreach ($m['chunks'] as $h) {
            $refs[$h] = isset($refs[$h]) ? $refs[$h] + 1 : 1;
        }
    }
    $blobBytes = array();
    $meta = bg_snapshot_meta_load();
    foreach ($meta as $name => $m) {
        $path = $BACKUP_DIR . '/' . $name;
        if (!is_file($path)) {
            continue;
        }
        $size = (int)@filesize($path);
        $m['file'] = $name;
        $m['bytes'] = $size;
        $m['format'] = 'legacy';
        $m['actualBytes'] = $size;
        $items[] = $m;
    }
    foreach ($manifests as $name => $m) {
        $exclusive = 0;
        foreach ($m['chunks'] as $h) {
            if (isset($refs[$h]) && $refs[$h] === 1) {
                if (!isset($blobBytes[$h])) {
                    $blobBytes[$h] = (int)@filesize(bg_snapshot_blob_path($h));
                }
                $exclusive += $blobBytes[$h];
            }
        }
        $m['format'] = 'incremental';
        $m['bytes'] = (int)$m['logicalBytes'];
        $m['actualBytes'] = (int)@filesize(bg_snapshot_manifest_path($name)) + $exclusive;
        $m['file'] = $name;
        $items[] = $m;
    }
    usort($items, function ($a, $b) {
        return strcmp((string)$b['createdAt'], (string)$a['createdAt']);
    });
    $total = bg_snapshot_dir_bytes($BACKUP_DIR . '/blobs');
    foreach (array('sqlite', 'json') as $ext) {
        $files = glob($BACKUP_DIR . '/db-*.' . $ext);
        if (!is_array($files)) {
            continue;
        }
        foreach ($files as $f) {
            $total += (int)@filesize($f);
        }
    }
    return array('items' => $items, 'totalBytes' => $total);
}

/* 锁内调用：删除没有任何清单引用的块；清单损坏时放弃回收，避免误删 */
function bg_snapshot_gc()
{
    global $BACKUP_DIR;
    $keep = array();
    $files = glob($BACKUP_DIR . '/db-*.json');
    if (!is_array($files)) {
        return;
    }
    foreach ($files as $f) {
        $name = basename($f);
        $m = bg_snapshot_manifest_read($name);
        if ($m === null) {
            @error_log('[baogong] snapshot gc skipped: bad manifest ' . $name);
            return;
        }
        foreach ($m['chunks'] as $h) {
            $keep[$h] = true;
        }
    }
    $root = $BACKUP_DIR . '/blobs';
    $dirs = @scandir($root);
    if (!is_array($dirs)) {
        return;
    }
    foreach ($dirs as $d) {
        if ($d === '.' || $d === '..') {
            continue;
        }
        $dir = $root . '/' . $d;
        if (!is_dir($dir)) {
            continue;
        }
        $blobs = @scandir($dir);
        if (!is_array($blobs)) {
            continue;
        }
        foreach ($blobs as $f) {
            if (substr($f, -3) !== '.gz') {
                continue;
            }
            if (!isset($keep[substr($f, 0, -3)])) {
                @unlink($dir . '/' . $f);
            }
        }
        @rmdir($dir);
    }
}

/* 删除单个快照并回收无引用块 */
function bg_snapshot_delete($name)
{
    $src = bg_snapshot_resolve($name);
    if ($src === null) {
        return false;
    }
    $lock = bg_snapshot_lock();
    try {
        if (!@unlink($src['path'])) {
            return false;
        }
        if ($src['format'] === 'legacy') {
            $meta = bg_snapshot_meta_load();
            if (isset($meta[$name])) {
                unset($meta[$name]);
                bg_snapshot_meta_save($meta);
            }
        }
        bg_snapshot_gc();
    } finally {
        bg_snapshot_unlock($lock);
    }
    return true;
}

/* 下载：新格式流式解码输出 .sqlite，旧格式直接 readfile */
function bg_snapshot_output($name)
{
    $src = bg_snapshot_resolve($name);
    if ($src === null) {
        throw new RuntimeException('快照不存在，可能已被清理');
    }
    if ($src['format'] === 'legacy') {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($src['path']) . '"');
        header('Content-Length: ' . (string)@filesize($src['path']));
        header('Cache-Control: no-store');
        readfile($src['path']);
        exit;
    }
    $m = bg_snapshot_manifest_read($name);
    if ($m === null) {
        throw new RuntimeException('快照清单损坏，无法下载');
    }
    foreach ($m['chunks'] as $h) {
        if (!is_file(bg_snapshot_blob_path($h))) {
            throw new RuntimeException('快照数据块缺失，无法下载');
        }
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . substr(basename($name), 0, -5) . '.sqlite"');
    header('Content-Length: ' . (string)$m['logicalBytes']);
    header('Cache-Control: no-store');
    foreach ($m['chunks'] as $h) {
        $raw = bg_snapshot_blob_get($h);
        if ($raw === false) {
            break;
        }
        echo $raw;
        @flush();
    }
    exit;
}

function bg_snapshot_create($reason = 'manual', $note = '')
{
    global $BACKUP_DIR, $DB_FILE;
    if (!is_file($DB_FILE)) {
        return null;
    }
    $base = 'db-' . date('Ymd-His') . '-' . sprintf('%04d', random_int(0, 9999));
    $name = $base . '.json';
    $tmp = $BACKUP_DIR . '/.tmp-' . $base . '.sqlite';
    $item = null;
    try {
        $pdo = bg_pdo();
        try {
            $pdo->exec('VACUUM INTO ' . $pdo->quote($tmp));
        } catch (Throwable $e) {
            if (!@copy($DB_FILE, $tmp)) {
                throw new RuntimeException('创建快照失败：' . $e->getMessage());
            }
        }
        /* 文件不完整（磁盘满 / 复制中断）时不写清单，并让调用方知道失败 */
        if (!bg_snapshot_verify($tmp)) {
            throw new RuntimeException('快照校验失败：备份文件不完整');
        }
        $lock = null;
        try {
            $lock = bg_snapshot_lock();
            $in = @fopen($tmp, 'rb');
            if (!$in) {
                throw new RuntimeException('创建快照失败：无法读取临时文件');
            }
            $hash = hash_init('sha256');
            $chunks = array();
            try {
                while (!feof($in)) {
                    $buf = '';
                    $eof = false;
                    while (strlen($buf) < BG_SNAP_CHUNK) {
                        $part = fread($in, BG_SNAP_CHUNK - strlen($buf));
                        if ($part === false) {
                            throw new RuntimeException('创建快照失败：读取临时文件出错');
                        }
                        if ($part === '') {
                            $eof = true;
                            break;
                        }
                        $buf .= $part;
                    }
                    if ($buf !== '') {
                        hash_update($hash, $buf);
                        $h = hash('sha256', $buf);
                        bg_snapshot_blob_put($h, $buf);
                        $chunks[] = $h;
                    }
                    if ($eof) {
                        break;
                    }
                }
            } finally {
                @fclose($in);
            }
            $bytes = (int)@filesize($tmp);
            if (count($chunks) !== (int)ceil($bytes / BG_SNAP_CHUNK)) {
                throw new RuntimeException('创建快照失败：分块结果不完整');
            }
            $counts = bg_snapshot_counts();
            $item = array(
                'file' => $name,
                'v' => 1,
                'chunkSize' => BG_SNAP_CHUNK,
                'logicalBytes' => $bytes,
                'sha256' => hash_final($hash),
                'chunks' => $chunks,
                'reason' => (string)$reason,
                'note' => (string)$note,
                'createdAt' => date('Y-m-d H:i:s'),
                'bytes' => $bytes,
                'parts' => $counts['parts'],
                'orders' => $counts['orders'],
                'reports' => $counts['reports'],
            );
            bg_snapshot_manifest_write($name, $item);
        } finally {
            bg_snapshot_unlock($lock);
        }
    } finally {
        @unlink($tmp);
    }
    bg_snapshot_prune();
    /* 只有快照真正落盘并通过校验后才更新成功状态 */
    $status = bg_backup_status_load();
    $status['lastSuccessAt'] = date('Y-m-d H:i:s');
    if ($reason === 'auto') {
        $status['lastAutoAt'] = $status['lastSuccessAt'];
    }
    $status['lastError'] = null;
    bg_backup_status_save($status);
    return $item;
}

/* 自动快照保留 20 份，手动快照保留 60 份；新旧格式统一计数，删除后回收无引用块 */
function bg_snapshot_prune()
{
    global $BACKUP_DIR;
    try {
        $lock = bg_snapshot_lock();
    } catch (Throwable $e) {
        @error_log('[baogong] snapshot prune skipped: ' . $e->getMessage());
        return bg_snapshot_meta_load();
    }
    $meta = array();
    try {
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
        $manifests = bg_snapshot_manifests();
        $groups = array('auto' => array(), 'manual' => array());
        foreach ($meta as $name => $m) {
            $key = isset($m['reason']) && $m['reason'] === 'auto' ? 'auto' : 'manual';
            $groups[$key][$name] = substr($name, 0, -7);
        }
        foreach ($manifests as $name => $m) {
            $key = isset($m['reason']) && $m['reason'] === 'auto' ? 'auto' : 'manual';
            $groups[$key][$name] = substr($name, 0, -5);
        }
        $limits = array('auto' => 20, 'manual' => 60);
        $deletedManifest = false;
        foreach ($groups as $key => $list) {
            asort($list);
            while (count($list) > $limits[$key]) {
                $name = array_key_first($list);
                unset($list[$name]);
                if (isset($manifests[$name])) {
                    @unlink(bg_snapshot_manifest_path($name));
                    unset($manifests[$name]);
                    $deletedManifest = true;
                } else {
                    @unlink($BACKUP_DIR . '/' . $name);
                }
                if (isset($meta[$name])) {
                    unset($meta[$name]);
                }
                $changed = true;
            }
        }
        if ($changed) {
            bg_snapshot_meta_save($meta);
        }
        if ($deletedManifest) {
            bg_snapshot_gc();
        }
    } finally {
        bg_snapshot_unlock($lock);
    }
    return $meta;
}

/* 用快照覆盖当前数据库；覆盖前先自动存一份“恢复前”快照 */
function bg_snapshot_restore($name)
{
    global $BACKUP_DIR, $DB_FILE, $BG_PDO, $BG_SNAP;
    $src = bg_snapshot_resolve($name);
    if ($src === null) {
        throw new RuntimeException('快照不存在，可能已被清理');
    }
    $prepared = $src['path'];
    if ($src['format'] === 'incremental') {
        $prepared = bg_snapshot_assemble($name);
    }
    try {
        bg_snapshot_create('pre-restore', '恢复《' . basename($src['path']) . '》前自动备份');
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
        if (!@copy($prepared, $DB_FILE)) {
            throw new RuntimeException('写入数据库失败，请检查 data 目录权限');
        }
    } finally {
        if ($src['format'] === 'incremental') {
            @unlink($prepared);
        }
    }
    return true;
}

