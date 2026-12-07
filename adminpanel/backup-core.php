<?php
/*
 * VibeStream - backup engine (shared by backup.php and system-monitor.php).
 * Put this file in the adminpanel folder. It has no page of its own and nothing here needs a session.
 */

const VS_BACKUP_KEEP = 10;          // how many saved backups are kept on the server (older ones are deleted)
const VS_BACKUP_STALE_DAYS = 7;     // warn when the last backup is older than this

/* ---- settings (change them here) ---- */
if (!defined('VS_BACKUP_COPY_DIR'))        define('VS_BACKUP_COPY_DIR', '');        // optional second folder for an extra copy, e.g. 'D:/VibeStreamBackups'. '' = off
if (!defined('VS_BACKUP_EMAIL_COPY'))      define('VS_BACKUP_EMAIL_COPY', false);   // attach each automatic backup to the alert e-mail (needs a mailer that supports attachments)
if (!defined('VS_AUTO_BACKUP_ENABLED'))    define('VS_AUTO_BACKUP_ENABLED', true);  // the background monitor makes backups by itself
if (!defined('VS_AUTO_BACKUP_EVERY_DAYS')) define('VS_AUTO_BACKUP_EVERY_DAYS', 1);  // ...every this many days
if (!defined('VS_AUTO_BACKUP_FORMAT'))     define('VS_AUTO_BACKUP_FORMAT', 'zip');  // zip (database + uploads), gz or sql


/* ---------- helpers ---------- */

function vs_backup_dir(): string
{
    return __DIR__ . '/../backups';
}

function vs_backup_ensure_dir(): bool
{
    $dir = vs_backup_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Options -Indexes\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    return is_writable($dir);
}

function vs_backup_valid_name(string $name): bool
{
    return (bool)preg_match('/^vibestream-backup-\d{4}-\d{2}-\d{2}_\d{6}\.(zip|sql\.gz|sql)$/', $name);
}

function vs_backup_history(): array
{
    $f = vs_backup_dir() . '/history.json';
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
    return is_array($d) ? $d : [];
}

function vs_backup_history_add(array $entry): void
{
    $h = vs_backup_history();
    array_unshift($h, $entry);
    @file_put_contents(vs_backup_dir() . '/history.json', json_encode(array_slice($h, 0, 50), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** @return string[] backup file names marked to be kept */
function vs_backup_pinned(): array
{
    $path = vs_backup_dir() . '/pinned.json';
    if (!is_file($path)) {
        return [];
    }

    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Could not read the pinned backup list.');
    }
    $pinned = json_decode($contents, true);
    if (!is_array($pinned) || json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('The pinned backup list is invalid JSON.');
    }
    foreach ($pinned as $name) {
        if (!is_string($name) || !vs_backup_valid_name($name)) {
            throw new RuntimeException('The pinned backup list contains an invalid file name.');
        }
    }

    return array_values(array_unique($pinned));
}

function vs_backup_pin(string $name, bool $pin): void
{
    if (!vs_backup_valid_name($name)) {
        throw new InvalidArgumentException('Choose a valid backup file.');
    }
    if (!vs_backup_ensure_dir()) {
        throw new RuntimeException('Could not access the backups folder.');
    }

    $dir = vs_backup_dir();
    $lock = fopen($dir . '/.pinned.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not lock the pinned backup list.');
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new RuntimeException('Could not lock the pinned backup list.');
    }

    $temporaryPath = null;
    try {
        $pinned = vs_backup_pinned();
        if ($pin) {
            $pinned[] = $name;
        } else {
            $pinned = array_values(array_filter($pinned, static function (string $pinnedName) use ($name): bool {
                return $pinnedName !== $name;
            }));
        }
        $contents = json_encode(array_values(array_unique($pinned)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($contents)) {
            throw new RuntimeException('Could not encode the pinned backup list.');
        }

        $temporaryPath = tempnam($dir, '.pinned-');
        if ($temporaryPath === false) {
            throw new RuntimeException('Could not create a temporary pinned backup list.');
        }
        if (file_put_contents($temporaryPath, $contents . PHP_EOL, LOCK_EX) === false
            || !rename($temporaryPath, $dir . '/pinned.json')) {
            throw new RuntimeException('Could not save the pinned backup list.');
        }
        $temporaryPath = null;
    } finally {
        if ($temporaryPath !== null && is_file($temporaryPath)) {
            unlink($temporaryPath);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** @return string[] saved backup file names, newest first */
function vs_backup_files(): array
{
    $out = [];
    foreach (glob(vs_backup_dir() . '/vibestream-backup-*') ?: [] as $p) {
        if (is_file($p) && vs_backup_valid_name(basename($p))) {
            $out[] = basename($p);
        }
    }
    rsort($out);   // the name starts with the date, so this is newest first
    return $out;
}

function vs_backup_prune(): void
{
    // Leftover temporary dumps from a backup that was interrupted.
    foreach (glob(vs_backup_dir() . '/dump-*') ?: [] as $tmp) {
        if (is_file($tmp) && (time() - (int)@filemtime($tmp)) > 3600) {
            @unlink($tmp);
        }
    }
    $pinned = vs_backup_pinned();
    $unpinned = array_values(array_filter(vs_backup_files(), static function (string $file) use ($pinned): bool {
        return !in_array($file, $pinned, true);
    }));
    foreach (array_slice($unpinned, VS_BACKUP_KEEP) as $old) {
        @unlink(vs_backup_dir() . '/' . $old);
    }
}

function vs_backup_ends(string $s, string $suffix): bool
{
    return substr($s, -strlen($suffix)) === $suffix;
}

function vs_backup_human(int $bytes): string
{
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576)    return round($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024)       return round($bytes / 1024) . ' KB';
    return $bytes . ' B';
}

function vs_backup_ago(int $ts): string
{
    $d = max(0, time() - $ts);
    if ($d < 90)    return 'just now';
    if ($d < 3600)  return floor($d / 60) . ' minutes ago';
    if ($d < 86400) return floor($d / 3600) . ' hours ago';
    $days = (int)floor($d / 86400);
    return $days . ($days === 1 ? ' day ago' : ' days ago');
}

/** Free and total space on the disk that holds the backups, or null when it cannot be read. */
function vs_backup_disk(): ?array
{
    $dir = vs_backup_dir();
    $probe = is_dir($dir) ? $dir : dirname($dir);
    $free = @disk_free_space($probe);
    $total = @disk_total_space($probe);
    if ($free === false || $total === false) {
        return null;
    }
    return ['free' => (int)$free, 'total' => (int)$total];
}

/* ---------- monitor heartbeat + e-mail alerts ---------- */

/** What the background monitor wrote the last time it ran: ['time' => unix time, 'ok' => bool, 'note' => text]. */
function vs_backup_heartbeat_read(): array
{
    $f = vs_backup_dir() . '/heartbeat.json';
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
    return is_array($d) ? $d : [];
}

function vs_backup_heartbeat_write(bool $ok, string $note = ''): void
{
    if (!vs_backup_ensure_dir()) {
        return;
    }
    @file_put_contents(vs_backup_dir() . '/heartbeat.json', json_encode(['time' => time(), 'ok' => $ok, 'note' => $note]), LOCK_EX);
}

/**
 * E-mails the owner (through the System check mailer). $key + $cooldown stop the same alert being
 * sent again and again: it is sent at most once per $cooldown seconds. Never throws.
 */
function vs_backup_notify(string $key, string $subject, string $body, int $cooldown = 0): bool
{
    try {
        vs_backup_ensure_dir();
        $file = vs_backup_dir() . '/notify-state.json';
        $state = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
        if (!is_array($state)) {
            $state = [];
        }
        $now = time();
        if ($cooldown > 0 && ($now - (int)($state[$key] ?? 0)) < $cooldown) {
            return false;
        }
        $sent = false;
        if (function_exists('vs_syscheck_mail')) {
            $sent = (bool)vs_syscheck_mail($subject, $body);
        } else {
            error_log('VibeStream backup alert (no mailer): ' . $subject . ' - ' . $body);
        }
        $state[$key] = $now;
        @file_put_contents($file, json_encode($state), LOCK_EX);
        return $sent;
    } catch (Throwable $e) {
        error_log('VibeStream backup alert failed: ' . $e->getMessage());
        return false;
    }
}

function vs_backup_value(PDO $pdo, $v): string
{
    if ($v === null) {
        return 'NULL';
    }
    $v = (string)$v;
    if ($v !== '' && !mb_check_encoding($v, 'UTF-8')) {
        return '0x' . bin2hex($v);   // binary data
    }
    return $pdo->quote($v);
}

/**
 * Writes the whole database as SQL through $w (tables, rows, views, then triggers).
 * @return array<string,int> table name => number of rows saved
 */
function vs_backup_dump(PDO $pdo, callable $w): array
{
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // Read everything as utf8mb4 so emoji / non-Latin text is not turned into "?".
    $pdo->exec('SET NAMES utf8mb4');
    // Exact values: no PHP float rounding. Rows are streamed instead of loaded in pages.
    // Some PDO builds refuse to READ these settings ("driver does not support that attribute"),
    // so the defaults are assumed and every change is wrapped: if streaming is not possible,
    // the backup simply falls back to normal (buffered) reading.
    $setAttr = static function (int $attr, bool $value) use ($pdo): void {
        try {
            $pdo->setAttribute($attr, $value);
        } catch (Throwable $e) {
            // not supported by this driver: carry on without it
        }
    };
    $setAttr(PDO::ATTR_STRINGIFY_FETCHES, true);
    try {
        $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $w("-- VibeStream database backup\n-- Created: " . date('Y-m-d H:i:s') . "\n-- Database: {$db}\n\n");
        $w("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        $counts = [];
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        $views  = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $trow) {
            $t = (string)$trow[0];
            $q = '`' . str_replace('`', '``', $t) . '`';
            $w("-- ----------------------------\n-- Table {$q}\n-- ----------------------------\nDROP TABLE IF EXISTS {$q};\n");
            $create = $pdo->query("SHOW CREATE TABLE {$q}")->fetch(PDO::FETCH_NUM);
            $w($create[1] . ";\n\n");

            $counts[$t] = 0;
            $setAttr(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $st = $pdo->query("SELECT * FROM {$q}");
            $cols = [];
            for ($i = 0, $n = $st->columnCount(); $i < $n; $i++) {
                $meta = $st->getColumnMeta($i);
                $cols[] = '`' . str_replace('`', '``', (string)$meta['name']) . '`';
            }
            $colSql = implode(', ', $cols);
            $vals = [];
            $flush = static function () use (&$vals, $w, $q, $colSql): void {
                if ($vals) {
                    $w("INSERT INTO {$q} ({$colSql}) VALUES\n" . implode(",\n", $vals) . ";\n");
                    $vals = [];
                }
            };
            while (($r = $st->fetch(PDO::FETCH_NUM)) !== false) {
                $vals[] = '(' . implode(', ', array_map(static fn($v) => vs_backup_value($pdo, $v), $r)) . ')';
                $counts[$t]++;
                if (count($vals) >= 100) {
                    $flush();
                }
            }
            $st->closeCursor();
            $setAttr(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            $flush();
            $w("\n");
        }

        foreach ($views as $vrow) {
            $vn = '`' . str_replace('`', '``', (string)$vrow[0]) . '`';
            $c = $pdo->query("SHOW CREATE VIEW {$vn}")->fetch(PDO::FETCH_NUM);
            $stmt = preg_replace('/\sDEFINER=`[^`]*`@`[^`]*`/', '', (string)$c[1], 1);
            $w("-- ----------------------------\n-- View {$vn}\n-- ----------------------------\nDROP VIEW IF EXISTS {$vn};\n{$stmt};\n\n");
        }

        // Triggers go last so they do not fire while the data is being restored.
        $triggers = $pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);
        if ($triggers) {
            $w("-- ----------------------------\n-- Triggers\n-- ----------------------------\nDELIMITER $$\n");
            foreach ($triggers as $tr) {
                $qn = '`' . str_replace('`', '``', (string)$tr['Trigger']) . '`';
                $c = $pdo->query("SHOW CREATE TRIGGER {$qn}")->fetch(PDO::FETCH_NUM);
                $stmt = preg_replace('/\sDEFINER=`[^`]*`@`[^`]*`/', '', (string)$c[2], 1);
                $w("DROP TRIGGER IF EXISTS {$qn}$$\n{$stmt}$$\n");
            }
            $w("DELIMITER ;\n\n");
        }
        $w("SET FOREIGN_KEY_CHECKS=1;\n-- End of backup\n");
        return $counts;
    } finally {
        $setAttr(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $setAttr(PDO::ATTR_STRINGIFY_FETCHES, false);
    }
}

/** Opens the finished backup again and makes sure it is complete (the page promises this check). */
function vs_backup_verify(string $path, string $format, int $uploadFiles): void
{
    $tail = '';
    $keepTail = static function (string $chunk) use (&$tail): void {
        $tail = substr($tail . $chunk, -300);
    };
    if ($format === 'zip') {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('The backup failed its check: the zip file is damaged.');
        }
        if ($zip->numFiles !== $uploadFiles + 2 || $zip->locateName('database.sql') === false) {
            $zip->close();
            throw new RuntimeException('The backup failed its check: files are missing from the zip.');
        }
        $in = $zip->getStream('database.sql');
        if (!$in) {
            $zip->close();
            throw new RuntimeException('The backup failed its check: database.sql cannot be read.');
        }
        while (!feof($in)) {
            $keepTail((string)fread($in, 1048576));
        }
        fclose($in);
        $zip->close();
    } elseif ($format === 'gz') {
        $gz = gzopen($path, 'rb');
        if (!$gz) {
            throw new RuntimeException('The backup failed its check: the compressed file cannot be opened.');
        }
        while (!gzeof($gz)) {
            $keepTail((string)gzread($gz, 1048576));
        }
        gzclose($gz);
    } else {
        $in = fopen($path, 'rb');
        if (!$in) {
            throw new RuntimeException('The backup failed its check: the file cannot be opened.');
        }
        fseek($in, -300, SEEK_END);
        $keepTail((string)stream_get_contents($in));
        fclose($in);
    }
    if (strpos($tail, '-- End of backup') === false) {
        throw new RuntimeException('The backup failed its check: it looks cut off (is the disk full?). Nothing was kept.');
    }
}

/** Sends a backup file to the browser without it being compressed, cut off or stopped half way. */
function vs_backup_stream(string $path, string $name, string $mime): void
{
    @set_time_limit(0);
    ignore_user_abort(true);
    session_write_close();
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    @ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    clearstatcache(true, $path);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    readfile($path);
}

/**
 * Builds a backup file inside the backups folder.
 * $format: 'zip' (database + uploads), 'gz' (database, compressed) or 'sql' (database).
 * @return array{file:string,created:string,by:string,size:int,sha256:string,format:string,tables:int,rows:int,files:int,copy:string}
 */
function vs_backup_create(PDO $pdo, string $format, string $by): array
{
    if (!vs_backup_ensure_dir()) {
        throw new RuntimeException('Could not create the "backups" folder next to the adminpanel folder. Check folder permissions.');
    }
    $dir = vs_backup_dir();
    $ext = ['zip' => 'zip', 'gz' => 'sql.gz', 'sql' => 'sql'][$format] ?? null;
    if ($ext === null) {
        throw new RuntimeException('Unknown backup type.');
    }
    if ($format === 'zip' && !class_exists('ZipArchive')) {
        throw new RuntimeException('Your PHP has no zip support. Turn on extension=zip in php.ini, or choose a database-only backup.');
    }
    if ($format === 'gz' && !function_exists('gzopen')) {
        throw new RuntimeException('Your PHP has no zlib support. Choose the plain .sql backup instead.');
    }

    @set_time_limit(0);
    $tmpSql = tempnam($dir, 'dump-');
    if ($tmpSql === false) {
        throw new RuntimeException('Could not write to the backups folder.');
    }
    $path = null;
    try {
        $fh = fopen($tmpSql, 'wb');
        if (!$fh) {
            throw new RuntimeException('Could not write to the backups folder.');
        }
        $counts = vs_backup_dump($pdo, static function (string $s) use ($fh): void {
            if ($s !== '' && fwrite($fh, $s) !== strlen($s)) {
                throw new RuntimeException('Could not write the backup. The disk may be full.');
            }
        });
        if (!fclose($fh)) {
            throw new RuntimeException('Could not finish writing the backup. The disk may be full.');
        }

        $stamp = date('Y-m-d_His');
        while (is_file($dir . "/vibestream-backup-{$stamp}.{$ext}")) {
            sleep(1);
            $stamp = date('Y-m-d_His');
        }
        $name = "vibestream-backup-{$stamp}.{$ext}";
        $path = $dir . '/' . $name;
        $files = 0;

        if ($format === 'zip') {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create the zip file.');
            }
            $zip->addFile($tmpSql, 'database.sql');
            $up = realpath(__DIR__ . '/../uploads');
            if ($up !== false && is_dir($up)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($up, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isLink() || !$f->isFile()) {
                        continue;
                    }
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($up) + 1));
                    if ($zip->addFile($f->getPathname(), 'uploads/' . $rel)) {
                        $files++;
                    }
                }
            }
            $manifest = "VibeStream backup\nCreated: " . date('Y-m-d H:i:s') . "\nCreated by: {$by}\nUploaded files: {$files}\n\nTable rows:\n";
            foreach ($counts as $t => $n) {
                $manifest .= "  {$t}: {$n}\n";
            }
            $manifest .= "\nTo restore: import database.sql in phpMyAdmin, then copy the uploads folder back into your VibeStream folder.\n";
            $zip->addFromString('manifest.txt', $manifest);
            if (!$zip->close()) {
                throw new RuntimeException('Could not finish the zip file. Check free disk space.');
            }
            @unlink($tmpSql);
        } elseif ($format === 'gz') {
            $in = fopen($tmpSql, 'rb');
            $gz = gzopen($path, 'wb6');
            if (!$in || !$gz) {
                throw new RuntimeException('Could not create the compressed file.');
            }
            while (!feof($in)) {
                $chunk = (string)fread($in, 1048576);
                if ($chunk !== '' && gzwrite($gz, $chunk) === 0) {
                    throw new RuntimeException('Could not write the compressed file. The disk may be full.');
                }
            }
            fclose($in);
            gzclose($gz);
            @unlink($tmpSql);
        } else {
            if (!@rename($tmpSql, $path)) {
                throw new RuntimeException('Could not save the backup file.');
            }
        }
        vs_backup_verify($path, $format, $files);
    } catch (Throwable $e) {
        @unlink($tmpSql);
        if ($path !== null) {
            @unlink($path);
        }
        throw $e;
    }

    // Optional extra copy in a second folder (another drive is best).
    $copy = '';
    $copyDir = trim((string)VS_BACKUP_COPY_DIR);
    if ($copyDir !== '') {
        try {
            if (!is_dir($copyDir) && !@mkdir($copyDir, 0755, true) && !is_dir($copyDir)) {
                throw new RuntimeException('could not create ' . $copyDir);
            }
            if (!@copy($path, rtrim($copyDir, '/\\') . '/' . $name)) {
                throw new RuntimeException('could not be written (disk full or no permission)');
            }
            $copy = 'ok';
        } catch (Throwable $copyError) {
            $copy = 'failed: ' . $copyError->getMessage();
        }
    }

    return [
        'file' => $name, 'created' => date('Y-m-d H:i:s'), 'by' => $by, 'size' => (int)filesize($path),
        'sha256' => (string)hash_file('sha256', $path), 'format' => $format,
        'tables' => count($counts), 'rows' => (int)array_sum($counts), 'files' => $files, 'copy' => $copy,
    ];
}


/* ---------- reading a backup back (check, upload, restore) ---------- */

/**
 * Cuts SQL text into single statements and hands each one to $onStatement.
 * $next returns the next line of the SQL (or false at the end). Understands quoted text (a ';' inside a
 * string does not end a statement), -- comment lines and the DELIMITER lines used around triggers.
 * @return int number of statements
 */
function vs_backup_sql_run(callable $next, callable $onStatement): int
{
    $buf = '';
    $inStr = '';
    $delim = ';';
    $count = 0;

    while (($line = $next()) !== false) {
        if ($inStr === '' && trim($buf) === '') {      // between statements (a little left-over white space does not count)
            $trim = ltrim($line);
            if ($trim === '' || strncmp($trim, '--', 2) === 0 || $trim[0] === '#') {
                continue;                                   // blank line or comment
            }
            if (stripos($trim, 'DELIMITER ') === 0) {
                $delim = trim(substr($trim, 10));
                if ($delim === '') {
                    $delim = ';';
                }
                continue;
            }
        }
        $n = strlen($line);
        $i = 0;
        while ($i < $n) {
            if ($inStr !== '') {
                $j = $i + strcspn($line, $inStr === '`' ? '`' : ($inStr . '\\'), $i);
                if ($j >= $n) {
                    $buf .= substr($line, $i);
                    break;
                }
                if ($line[$j] === '\\') {
                    $buf .= substr($line, $i, $j - $i + 2);  // a backslash and the character it escapes
                    $i = $j + 2;
                    continue;
                }
                $buf .= substr($line, $i, $j - $i + 1);       // the closing quote
                $i = $j + 1;
                $inStr = '';
                continue;
            }
            $dl = strlen($delim);
            $j = $i + strcspn($line, "'\"`" . $delim[0], $i);
            if ($j >= $n) {
                $buf .= substr($line, $i);
                break;
            }
            $c = $line[$j];
            if ($c === $delim[0] && substr($line, $j, $dl) === $delim) {
                $buf .= substr($line, $i, $j - $i);
                $i = $j + $dl;
                $stmt = trim($buf);
                $buf = '';
                if ($stmt !== '') {
                    $count++;
                    $onStatement($stmt);
                }
                continue;
            }
            $buf .= substr($line, $i, $j - $i + 1);
            $i = $j + 1;
            if ($c !== $delim[0]) {
                $inStr = $c;                                  // a quote opened
            }
        }
    }
    $rest = trim($buf);
    if ($rest !== '') {
        $count++;
        $onStatement($rest);
    }
    return $count;
}

/**
 * Opens the SQL part of a backup (.zip, .sql.gz or .sql) for reading line by line.
 * @return array{0:callable,1:callable,2:int} [next line, close, number of uploaded files inside]
 */
function vs_backup_open_sql(string $path): array
{
    if (vs_backup_ends($path, '.zip')) {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Your PHP has no zip support, so this backup cannot be read. Turn on extension=zip in php.ini.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The zip file cannot be opened. It may be damaged.');
        }
        $in = $zip->getStream('database.sql');
        if (!$in) {
            $zip->close();
            throw new RuntimeException('This zip has no database.sql inside, so it is not a VibeStream backup.');
        }
        $uploads = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string)$zip->getNameIndex($i);
            if (strpos($entry, 'uploads/') === 0 && substr($entry, -1) !== '/') {
                $uploads++;
            }
        }
        return [
            static function () use ($in) { $l = fgets($in); return $l === false ? false : $l; },
            static function () use ($in, $zip): void { fclose($in); $zip->close(); },
            $uploads,
        ];
    }
    if (vs_backup_ends($path, '.sql.gz')) {
        if (!function_exists('gzopen')) {
            throw new RuntimeException('Your PHP has no zlib support, so this backup cannot be read.');
        }
        $gz = gzopen($path, 'rb');
        if (!$gz) {
            throw new RuntimeException('The compressed file cannot be opened. It may be damaged.');
        }
        return [
            static function () use ($gz) { $l = gzgets($gz); return $l === false ? false : $l; },
            static function () use ($gz): void { gzclose($gz); },
            0,
        ];
    }
    $in = fopen($path, 'rb');
    if (!$in) {
        throw new RuntimeException('The file cannot be opened.');
    }
    return [
        static function () use ($in) { $l = fgets($in); return $l === false ? false : $l; },
        static function () use ($in): void { fclose($in); },
        0,
    ];
}

/**
 * Reads a backup from start to end WITHOUT changing anything and makes sure it is complete.
 * @return array{tables:int,inserts:int,statements:int,uploads:int}
 */
function vs_backup_inspect(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('That backup was not found.');
    }
    @set_time_limit(0);
    [$next, $close, $uploads] = vs_backup_open_sql($path);
    $tail = '';
    $tables = 0;
    $inserts = 0;
    try {
        $statements = vs_backup_sql_run(
            static function () use ($next, &$tail) {
                $l = $next();
                if ($l !== false) {
                    $tail = substr($tail . $l, -300);
                }
                return $l;
            },
            static function (string $stmt) use (&$tables, &$inserts): void {
                if (stripos($stmt, 'CREATE TABLE') === 0) {
                    $tables++;
                } elseif (stripos($stmt, 'INSERT INTO') === 0) {
                    $inserts++;
                }
            }
        );
    } finally {
        $close();
    }
    if ($tables === 0) {
        throw new RuntimeException('This does not look like a VibeStream backup: it has no tables in it.');
    }
    if (strpos($tail, '-- End of backup') === false) {
        throw new RuntimeException('This backup looks cut off (the end marker is missing), so it cannot be used.');
    }
    return ['tables' => $tables, 'inserts' => $inserts, 'statements' => $statements, 'uploads' => $uploads];
}

/**
 * Takes a backup file chosen on the "Upload a backup" form, checks it and saves it in the backups folder.
 * @return array the same kind of entry vs_backup_create() returns
 */
function vs_backup_accept_upload(array $file, string $by): array
{
    if (!vs_backup_ensure_dir()) {
        throw new RuntimeException('Could not create the "backups" folder. Check folder permissions.');
    }
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('Choose a backup file first.');
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('That file is bigger than PHP allows (upload_max_filesize = ' . ini_get('upload_max_filesize') . '). Copy it into the "backups" folder by hand instead.');
    }
    if ($err !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The file could not be uploaded (error ' . $err . '). Please try again.');
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp) || (int)($file['size'] ?? 0) <= 0) {
        throw new RuntimeException('The uploaded file is empty or invalid.');
    }

    $orig = strtolower((string)($file['name'] ?? ''));
    if (vs_backup_ends($orig, '.zip')) {
        $format = 'zip';
        $ext = 'zip';
    } elseif (vs_backup_ends($orig, '.sql.gz') || vs_backup_ends($orig, '.gz')) {
        $format = 'gz';
        $ext = 'sql.gz';
    } elseif (vs_backup_ends($orig, '.sql')) {
        $format = 'sql';
        $ext = 'sql';
    } else {
        throw new RuntimeException('Only .zip, .sql.gz or .sql backups can be uploaded.');
    }

    $dir = vs_backup_dir();
    $stamp = date('Y-m-d_His');
    while (is_file($dir . "/vibestream-backup-{$stamp}.{$ext}")) {
        sleep(1);
        $stamp = date('Y-m-d_His');
    }
    $name = "vibestream-backup-{$stamp}.{$ext}";
    $path = $dir . '/' . $name;
    if (!move_uploaded_file($tmp, $path)) {
        throw new RuntimeException('Could not save the uploaded file in the backups folder.');
    }
    try {
        $info = vs_backup_inspect($path);
    } catch (Throwable $e) {
        @unlink($path);
        throw new RuntimeException('That file was not kept: ' . $e->getMessage());
    }
    return [
        'file' => $name, 'created' => date('Y-m-d H:i:s'), 'by' => $by . ' (uploaded)', 'size' => (int)filesize($path),
        'sha256' => (string)hash_file('sha256', $path), 'format' => $format,
        'tables' => $info['tables'], 'rows' => 0, 'files' => $info['uploads'], 'copy' => '',
    ];
}

/** Puts the uploaded files of a .zip backup back into the uploads folder. Returns how many files were written. */
function vs_backup_restore_uploads(string $zipPath): int
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Your PHP has no zip support, so the uploaded files cannot be put back.');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('The zip file cannot be opened.');
    }
    $root = __DIR__ . '/../uploads';
    if (!is_dir($root) && !@mkdir($root, 0755, true) && !is_dir($root)) {
        $zip->close();
        throw new RuntimeException('Could not create the uploads folder.');
    }
    $written = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = (string)$zip->getNameIndex($i);
        if (strpos($entry, 'uploads/') !== 0 || substr($entry, -1) === '/') {
            continue;
        }
        $rel = substr($entry, 8);
        // refuse anything that could write outside the uploads folder
        if ($rel === '' || strpos($rel, '..') !== false || strpos($rel, '\\') !== false || strpos($rel, ':') !== false || $rel[0] === '/') {
            continue;
        }
        $target = $root . '/' . $rel;
        $folder = dirname($target);
        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            continue;
        }
        $in = $zip->getStream($entry);
        $out = $in ? @fopen($target, 'wb') : false;
        if ($in && $out) {
            stream_copy_to_stream($in, $out);
            $written++;
        }
        if ($in) {
            fclose($in);
        }
        if ($out) {
            fclose($out);
        }
    }
    $zip->close();
    return $written;
}

/**
 * Replaces the current database with a saved backup.
 * First checks the backup is complete, then saves the CURRENT database as a safety backup (marked Keep).
 * @return array{statements:int,uploads:int,safety:string}
 */
function vs_backup_restore(PDO $pdo, string $name, bool $withUploads, string $by): array
{
    if (!vs_backup_valid_name($name)) {
        throw new RuntimeException('Choose a valid backup file.');
    }
    $path = vs_backup_dir() . '/' . $name;
    if (!is_file($path)) {
        throw new RuntimeException('That backup was not found.');
    }
    @set_time_limit(0);
    ignore_user_abort(true);

    vs_backup_inspect($path);                 // refuse a damaged backup before anything is touched

    // Safety copy of what is there now, so a restore can always be undone.
    $safetyEntry = vs_backup_create($pdo, function_exists('gzopen') ? 'gz' : 'sql', $by . ' (safety copy before a restore)');
    vs_backup_history_add($safetyEntry);
    vs_backup_pin($safetyEntry['file'], true);
    $safety = $safetyEntry['file'];

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('SET NAMES utf8mb4');
    [$next, $close, $uploadCount] = vs_backup_open_sql($path);
    $step = 0;
    try {
        $statements = vs_backup_sql_run($next, static function (string $stmt) use ($pdo, &$step): void {
            $step++;
            $pdo->exec($stmt);
        });
    } catch (Throwable $e) {
        throw new RuntimeException('The restore stopped at step ' . $step . ': ' . $e->getMessage() . ' Your data from before the restore is saved as ' . $safety . '.');
    } finally {
        $close();
    }

    $uploads = 0;
    if ($withUploads && vs_backup_ends($name, '.zip') && $uploadCount > 0) {
        $uploads = vs_backup_restore_uploads($path);
    }
    return ['statements' => $statements, 'uploads' => $uploads, 'safety' => $safety];
}

/* ---------- automatic backups (used by system-monitor.php) ---------- */

/** True when automatic backups are on and the newest backup is older than VS_AUTO_BACKUP_EVERY_DAYS. */
function vs_backup_auto_due(): bool
{
    if (!VS_AUTO_BACKUP_ENABLED) {
        return false;
    }
    $files = vs_backup_files();
    if (!$files) {
        return true;
    }
    $newest = (int)@filemtime(vs_backup_dir() . '/' . $files[0]);
    return (time() - $newest) >= max(1, (int)VS_AUTO_BACKUP_EVERY_DAYS) * 86400 - 600;
}

/** Makes an automatic backup if one is due. Returns the new entry, or null when nothing was due. */
function vs_backup_auto_run(PDO $pdo): ?array
{
    if (!vs_backup_auto_due()) {
        return null;
    }
    $format = in_array(VS_AUTO_BACKUP_FORMAT, ['zip', 'gz', 'sql'], true) ? VS_AUTO_BACKUP_FORMAT : 'zip';
    if ($format === 'zip' && !class_exists('ZipArchive')) {
        $format = function_exists('gzopen') ? 'gz' : 'sql';
    }
    try {
        $entry = vs_backup_create($pdo, $format, 'automatic');
        vs_backup_history_add($entry);
        vs_backup_prune();
        vs_backup_notify('backup-auto-ok', 'VibeStream: automatic backup made',
            'An automatic backup was saved: ' . $entry['file'] . ' (' . vs_backup_human($entry['size']) . ').', 3600);
        return $entry;
    } catch (Throwable $e) {
        vs_backup_notify('backup-fail-auto', 'VibeStream: an automatic backup FAILED',
            "The automatic backup failed.\n\nReason: " . $e->getMessage(), 3600);
        return null;
    }
}
