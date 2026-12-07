<?php
/*
 * VibeStream - background monitor. Run from the command line / Windows Task Scheduler, never from the browser:
 *
 *   C:\xampppp\php\php.exe C:\xampppp\htdocs\VibeStream\adminpanel\system-monitor.php
 *
 * Every time it runs it:
 *   1. checks the database is reachable (e-mails the owner when it is not),
 *   2. makes an automatic backup when the last one is older than VS_AUTO_BACKUP_EVERY_DAYS,
 *   3. warns when the newest backup is too old or the disk is almost full,
 *   4. e-mails Premium members whose plan ends in 3 days or just ended,
 *   5. runs the same checks as system-check.php,
 *   6. when something fails: saves the alert (red bar in the admin panel) and e-mails the owner,
 *   7. writes a "last ran" heartbeat that the Backups page shows (Monitor / Automatic backups: Running).
 * Schedule it once an hour (or once a day). Nobody needs to have the admin panel open.
 *
 * The automatic-backup settings (on/off, how often, format, extra copy folder) are at the top of backup-core.php.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this file from the command line only.');
}

require_once __DIR__ . '/backup-core.php';

$pdo = null;
try {
    ob_start();
    include __DIR__ . '/../connection.php';   // creates $pdo
    ob_end_clean();
} catch (Throwable $e) {
    $pdo = null;
}
if (!isset($pdo) || !($pdo instanceof PDO)) {
    $pdo = null;
}

require_once __DIR__ . '/system-check-core.php';

/* If the monitor itself crashes, say so (e-mail + heartbeat) instead of dying silently. */
set_exception_handler(static function (Throwable $e): void {
    echo date('Y-m-d H:i:s') . ' - Monitor crashed: ' . $e->getMessage() . PHP_EOL;
    vs_backup_heartbeat_write(false, 'crashed: ' . mb_substr($e->getMessage(), 0, 200));
    vs_backup_notify('monitor-crash', 'VibeStream: the background monitor crashed',
        "The monitor stopped with an error.\n\n" . $e->getMessage() . "\n\nFile: " . $e->getFile() . ' line ' . $e->getLine(), 6 * 3600);
    exit(2);
});

$notes = [];

/* ---- 1. database reachable? ---- */
if ($pdo === null) {
    $notes[] = 'database unreachable';
    echo date('Y-m-d H:i:s') . ' - The database cannot be reached.' . PHP_EOL;
    vs_backup_notify('db-down', 'VibeStream: the database is not reachable',
        'The background monitor could not connect to the database. The site is probably down.' . "\nCheck that MySQL is running (XAMPP Control Panel).", 6 * 3600);
}

/* ---- 2. automatic backup ---- */
if (VS_AUTO_BACKUP_ENABLED && $pdo) {
    try {
        if (vs_backup_auto_due()) {
            $format = VS_AUTO_BACKUP_FORMAT;
            if (!in_array($format, ['zip', 'gz', 'sql'], true)) {
                $format = 'zip';
            }
            if ($format === 'zip' && !class_exists('ZipArchive')) {
                $format = function_exists('gzopen') ? 'gz' : 'sql';
            } elseif ($format === 'gz' && !function_exists('gzopen')) {
                $format = 'sql';
            }
            $entry = vs_backup_create($pdo, $format, 'automatic');
            $entry['kept'] = true;
            vs_backup_history_add($entry);
            vs_backup_prune();
            echo date('Y-m-d H:i:s') . ' - Automatic backup saved: ' . $entry['file'] . ' (' . vs_backup_human($entry['size']) . ')' . PHP_EOL;
            $notes[] = 'backup made';
            vs_backup_notify('backup-auto-ok', 'VibeStream: automatic backup made',
                'An automatic backup was saved: ' . $entry['file'] . ' (' . vs_backup_human($entry['size']) . ', '
                . $entry['tables'] . ' tables, ' . $entry['rows'] . ' rows'
                . ($entry['files'] > 0 ? ', ' . $entry['files'] . ' uploaded files' : '') . ').'
                . ($entry['copy'] === 'ok' ? "\nAn extra copy was saved in " . VS_BACKUP_COPY_DIR . '.' : '')
                . (($entry['copy'] !== '' && $entry['copy'] !== 'ok') ? "\nExtra copy " . $entry['copy'] . '.' : ''), 3600);
        }
        $st = vs_syscheck_state();
        if (($st['auto_backup_error'] ?? '') !== '') {
            unset($st['auto_backup_error']);
            vs_syscheck_save($st);
        }
    } catch (Throwable $e) {
        $st = vs_syscheck_state();
        $st['auto_backup_error'] = mb_substr($e->getMessage(), 0, 300);
        vs_syscheck_save($st);
        $notes[] = 'backup FAILED';
        echo date('Y-m-d H:i:s') . ' - Automatic backup FAILED: ' . $e->getMessage() . PHP_EOL;
        vs_backup_notify('backup-fail-auto', 'VibeStream: an automatic backup FAILED',
            "The automatic backup failed.\n\nReason: " . $e->getMessage(), 6 * 3600);
    }
}

/* ---- 3. old backup / full disk ---- */
try {
    $files = vs_backup_files();
    $newest = $files ? (int)@filemtime(vs_backup_dir() . '/' . $files[0]) : 0;
    if ($newest === 0 || (time() - $newest) > VS_BACKUP_STALE_DAYS * 86400) {
        $notes[] = 'backup too old';
        vs_backup_notify('backup-stale', 'VibeStream: your newest backup is too old',
            $newest === 0 ? 'No backup has been made yet.' : 'The newest backup is ' . vs_backup_ago($newest) . '.'
            . "\nOpen the admin panel > Backups and make a new one.", 24 * 3600);
    }
    $disk = vs_backup_disk();
    if ($disk && ($disk['free'] < 500 * 1048576 || ($disk['total'] > 0 && $disk['free'] / $disk['total'] < 0.05))) {
        $notes[] = 'disk almost full';
        echo date('Y-m-d H:i:s') . ' - The disk is almost full (' . vs_backup_human($disk['free']) . ' free).' . PHP_EOL;
        vs_backup_notify('disk-low', 'VibeStream: the disk is almost full',
            'Only ' . vs_backup_human($disk['free']) . ' is free on the disk that holds your backups. New backups may fail.', 24 * 3600);
    }
} catch (Throwable $e) {
    echo date('Y-m-d H:i:s') . ' - Backup age/disk check failed: ' . $e->getMessage() . PHP_EOL;
}

/* ---- 4. Premium reminders: "ends in 3 days" and "has ended" e-mails to members (each sent once) ---- */
if ($pdo && is_file(__DIR__ . '/../premium-store.php')) {
    try {
        require_once __DIR__ . '/../premium-store.php';
        $n = vs_premium_send_reminders($pdo);
        if ($n > 0) {
            echo date('Y-m-d H:i:s') . ' - ' . $n . ' Premium reminder e-mail(s) sent.' . PHP_EOL;
        }
    } catch (Throwable $e) {
        echo date('Y-m-d H:i:s') . ' - Premium reminders failed: ' . $e->getMessage() . PHP_EOL;
    }
}

/* ---- 5 + 6. checks and alerts ---- */
$state = vs_syscheck_record(vs_syscheck_run($pdo));
$bad = count($state['bad']);
echo date('Y-m-d H:i:s') . ' - ' . ($bad === 0 ? 'OK, no problems.' : $bad . ' problem(s): ' . implode(', ', array_column($state['bad'], 'label'))) . PHP_EOL;

/* ---- 7. heartbeat (the Backups page shows when the monitor last ran) ---- */
$healthy = $bad === 0 && $pdo !== null && !in_array('backup FAILED', $notes, true);
vs_backup_heartbeat_write($healthy, $notes ? implode(', ', $notes) : 'ok');
exit($bad === 0 ? 0 : 1);