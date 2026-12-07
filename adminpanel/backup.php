<?php
/*
 * VibeStream admin panel - Backup page.
 * Put this file in the adminpanel folder, next to backup-core.php (the engine).
 * Create a backup (database + uploads, or database only), download it, delete it.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/admin-permissions.php';
vs_admin_enforce_route();

if (!isset($_SESSION['AdminSession']) && (!isset($_SESSION['role']) || strcasecmp((string)$_SESSION['role'], 'Admin') !== 0)) {
    echo "<script>alert('Access Denied: Administrator privileges required.'); window.location.href='../login.php';</script>";
    exit;
}

include_once "../connection.php";
include_once "ui_helpers.php";
require_once __DIR__ . '/backup-core.php';
require_once __DIR__ . '/system-check-core.php';   // e-mail sender used for alerts
require_once __DIR__ . '/owner-guard.php';          // vs_is_owner()

/* ---------- OWNER ONLY ----------
 * Backups hold the whole database (emails, password hashes) and every uploaded file,
 * and Restore can replace the live site. Checked on the SERVER before anything else runs
 * (download, checksum, create, upload, delete, restore, test e-mail), so a normal admin
 * cannot get in even by typing a backup.php URL by hand. */
if (!isset($pdo) || !($pdo instanceof PDO) || !vs_is_owner($pdo)) {
    http_response_code(403);
    echo "<script>alert('Access Denied: Only the site owner can open Backups.'); window.location.href='index.php';</script>";
    exit;
}

function bk_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['backup_csrf'])) {
    $_SESSION['backup_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['backup_csrf'];
$by   = (string)($_SESSION['AdminSession'] ?? $_SESSION['username'] ?? 'admin');

function bk_flash(string $type, string $text): void
{
    $_SESSION['backup_flash'] = ['type' => $type, 'text' => $text];
}

function bk_redirect(): void
{
    header('Location: backup.php');
    exit;
}

/* ---------- download (GET) ---------- */
if (isset($_GET['download'])) {
    $name = basename((string)$_GET['download']);
    $path = vs_backup_dir() . '/' . $name;
    if (!hash_equals($csrf, (string)($_GET['t'] ?? '')) || !vs_backup_valid_name($name) || !is_file($path)) {
        bk_flash('danger', 'That backup could not be downloaded. Refresh the page and try again.');
        bk_redirect();
    }
    $mime = vs_backup_ends($name, '.zip') ? 'application/zip' : (vs_backup_ends($name, '.sql.gz') ? 'application/gzip' : 'application/sql');
    vs_backup_stream($path, $name, $mime);
    exit;
}

/* ---------- checksum download (GET) ---------- */
if (isset($_GET['checksum'])) {
    $name = basename((string)$_GET['checksum']);
    $path = vs_backup_dir() . '/' . $name;
    if (!hash_equals($csrf, (string)($_GET['t'] ?? '')) || !vs_backup_valid_name($name) || !is_file($path)) {
        bk_flash('danger', 'That backup checksum could not be downloaded. Refresh the page and try again.');
        bk_redirect();
    }
    $sha256 = hash_file('sha256', $path);
    if ($sha256 === false) {
        bk_flash('danger', 'Could not calculate the backup checksum.');
        bk_redirect();
    }
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . $name . '.sha256"');
    echo $sha256 . '  ' . $name . "\n";
    exit;
}

/* ---------- actions (POST) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        error_log('backup csrf: session=' . ($_SESSION['backup_csrf'] ?? 'MISSING') . ' posted=' . ($_POST['csrf'] ?? 'MISSING')); // TEMPORARY debug line, remove once fixed
        bk_flash('danger', 'Your session expired. Please try again.');
        bk_redirect();
    }
    $action = (string)($_POST['action'] ?? '');
    $hasPdo = isset($pdo) && ($pdo instanceof PDO);

    if ($action === 'create') {
        $format = (string)($_POST['format'] ?? 'zip');
        $wantsDownload = !empty($_POST['dl']);
        $downloadUrl = '';
        if (!$hasPdo) {
            bk_flash('danger', 'No database connection found. Check that ../connection.php creates $pdo.');
            bk_redirect();
        }
        try {
            $entry = vs_backup_create($pdo, $format, $by);
            vs_backup_history_add($entry);
            vs_backup_prune();
            $msg = 'Backup saved: ' . $entry['file'] . ' (' . vs_backup_human($entry['size']) . ', ' . $entry['tables'] . ' tables, ' . $entry['rows'] . ' rows' . ($entry['files'] > 0 ? ', ' . $entry['files'] . ' uploaded files' : '') . '). It was opened again and checked.';
            if ($entry['copy'] === 'ok') {
                $msg .= ' An extra copy was saved in ' . VS_BACKUP_COPY_DIR . '.';
            } elseif ($entry['copy'] !== '') {
                $msg .= ' Extra copy ' . $entry['copy'] . '.';
            }
            if ($wantsDownload) {
                $msg .= ' Your download was started.';
                $downloadUrl = 'backup.php?download=' . rawurlencode((string)$entry['file']) . '&t=' . rawurlencode($csrf);
            }
            bk_flash($entry['copy'] !== '' && $entry['copy'] !== 'ok' ? 'warning' : 'success', $msg);
        } catch (Throwable $e) {
            bk_flash('danger', 'Backup failed: ' . $e->getMessage());
            vs_backup_notify('backup-fail-manual', 'VibeStream: a backup FAILED', "A backup started from the admin panel failed.\n\nReason: " . $e->getMessage(), 3600);
        }
        if ($downloadUrl !== '') {
            header('Location: ' . $downloadUrl);
            exit;
        }
        bk_redirect();
    }

    if ($action === 'upload') {
        try {
            $entry = vs_backup_accept_upload($_FILES['backup_file'] ?? [], $by);
            vs_backup_history_add($entry);
            vs_backup_prune();
            bk_flash('success', 'Backup uploaded and checked: ' . $entry['file'] . ' (' . $entry['tables'] . ' tables). You can restore it from the list below.');
        } catch (Throwable $e) {
            bk_flash('danger', $e->getMessage());
        }
        bk_redirect();
    }

    $name = basename((string)($_POST['file'] ?? ''));
    $path = vs_backup_dir() . '/' . $name;

    if ($action === 'delete') {
        if (vs_backup_valid_name($name) && is_file($path) && @unlink($path)) {
            vs_backup_pin($name, false);
            bk_flash('success', 'Deleted ' . $name . '.');
        } else {
            bk_flash('danger', 'Could not delete that backup.');
        }
        bk_redirect();
    }

    if ($action === 'pin' || $action === 'unpin') {
        if (vs_backup_valid_name($name) && is_file($path)) {
            vs_backup_pin($name, $action === 'pin');
            bk_flash('success', $action === 'pin' ? $name . ' is marked Keep: it will never be deleted automatically.' : $name . ' is no longer marked Keep.');
        }
        bk_redirect();
    }

    if ($action === 'check') {
        try {
            if (!vs_backup_valid_name($name) || !is_file($path)) {
                throw new RuntimeException('That backup was not found.');
            }
            $info = vs_backup_inspect($path);
            $sha256 = hash_file('sha256', $path);
            if ($sha256 === false) {
                throw new RuntimeException('Could not calculate the backup checksum.');
            }
            $recordedSha = '';
            foreach (vs_backup_history() as $historyEntry) {
                if (($historyEntry['file'] ?? '') === $name) {
                    $recordedSha = (string)($historyEntry['sha256'] ?? '');
                    break;
                }
            }
            if ($recordedSha !== '' && !hash_equals($recordedSha, $sha256)) {
                throw new RuntimeException('The backup checksum does not match the saved history. The file may have changed or been damaged.');
            }
            $checksumStatus = $recordedSha !== '' ? ' Its SHA-256 checksum matches the saved history.' : ' No saved checksum baseline exists; the Checksum download can verify copies against this file.';
            bk_flash('success', $name . ' is complete and readable: ' . $info['tables'] . ' tables, ' . number_format($info['inserts']) . ' insert blocks, ' . $info['statements'] . ' SQL steps' . ($info['uploads'] > 0 ? ', ' . $info['uploads'] . ' uploaded files' : '') . '.' . $checksumStatus);
        } catch (Throwable $e) {
            bk_flash('danger', 'Check failed: ' . $e->getMessage());
        }
        bk_redirect();
    }

    if ($action === 'restore') {
        if (strtoupper(trim((string)($_POST['confirm_text'] ?? ''))) !== 'RESTORE') {
            bk_flash('danger', 'Nothing was restored: you must type RESTORE in the box to confirm.');
            bk_redirect();
        }
        if (!$hasPdo) {
            bk_flash('danger', 'No database connection found. Check that ../connection.php creates $pdo.');
            bk_redirect();
        }
        try {
            $r = vs_backup_restore($pdo, $name, !empty($_POST['with_uploads']), $by);
            bk_flash('success', 'Restored ' . $name . ' (' . number_format($r['statements']) . ' steps' . ($r['uploads'] > 0 ? ', ' . $r['uploads'] . ' uploaded files' : '') . '). Your database as it was just before is saved as ' . $r['safety'] . ' (marked Keep). You may be signed out: sign in again.');
            vs_backup_notify('restore-done', 'VibeStream: a backup was restored', 'The backup ' . $name . " was restored by {$by}.\nThe database as it was before is saved as " . $r['safety'] . '.');
        } catch (Throwable $e) {
            bk_flash('danger', 'Restore failed: ' . $e->getMessage());
            vs_backup_notify('restore-fail', 'VibeStream: a restore FAILED', 'Restoring ' . $name . " failed.\n\n" . $e->getMessage());
        }
        bk_redirect();
    }

    if ($action === 'test_mail') {
        $ok = vs_syscheck_mail('VibeStream: test e-mail from Backups', "This is a test from the VibeStream Backups page.\nIf you can read this, backup and problem alerts reach you by e-mail.\n");
        bk_flash($ok ? 'success' : 'danger', $ok ? 'Test e-mail sent. Check your inbox (and the spam folder).' : 'The test e-mail could not be sent. ' . vs_syscheck_mail_last_error());
        bk_redirect();
    }

    bk_redirect();
}

/* ---------- data for the page ---------- */
$flash = $_SESSION['backup_flash'] ?? null;
unset($_SESSION['backup_flash']);

vs_backup_ensure_dir();
$files   = vs_backup_files();
$history = vs_backup_history();
$pinned  = vs_backup_pinned();
$meta    = [];
foreach ($history as $h) {
    if (!empty($h['file']) && !isset($meta[$h['file']])) {
        $meta[$h['file']] = $h;
    }
}

$totalSize = 0;
$rows = [];
$autoWho = ['auto', 'automatic', 'monitor', 'system', 'schedule', 'scheduled', 'cron', 'task'];
foreach ($files as $f) {
    $p  = vs_backup_dir() . '/' . $f;
    $sz = (int)@filesize($p);
    $ts = (int)@filemtime($p);
    $totalSize += $sz;
    $who = (string)($meta[$f]['by'] ?? '');
    $rows[] = [
        'name' => $f, 'size' => $sz, 'time' => $ts, 'by' => $who,
        'sha' => (string)($meta[$f]['sha256'] ?? ''), 'full' => vs_backup_ends($f, '.zip'), 'kept' => in_array($f, $pinned, true),
        'auto' => $who !== '' && (in_array(strtolower(trim($who)), $autoWho, true) || stripos($who, 'auto') !== false),
    ];
}
$lastTs  = $rows ? $rows[0]['time'] : 0;
$isStale = !$rows || (time() - $lastTs) > VS_BACKUP_STALE_DAYS * 86400;
$hasZip  = class_exists('ZipArchive');
$hasGz   = function_exists('gzopen');

$disk     = vs_backup_disk();
$beat     = vs_backup_heartbeat_read();
$beatTs   = (int)($beat['time'] ?? 0);
$beatLate = $beatTs === 0 || (time() - $beatTs) > 26 * 3600;
$mailReady = function_exists('vs_syscheck_mail_configured') && vs_syscheck_mail_configured();
$mailTo   = defined('VS_OWNER_EMAIL') ? (string)VS_OWNER_EMAIL : '';
$mailLog  = function_exists('vs_syscheck_mail_log_read') ? array_slice(vs_syscheck_mail_log_read(), 0, 6) : [];

// The Task Scheduler command for this computer (php.exe, not Apache's httpd.exe).
$phpExe = basename((string)PHP_BINARY) === 'php.exe' || basename((string)PHP_BINARY) === 'php' ? (string)PHP_BINARY : '';
if ($phpExe === '') {
    $guess = dirname((string)PHP_BINARY, 3) . '/php/php.exe';
    $phpExe = is_file($guess) ? $guess : 'C:\\xampp\\php\\php.exe';
}
$phpExe = str_replace('/', '\\', $phpExe);
$monitorPath = str_replace('/', '\\', (string)(realpath(__DIR__ . '/system-monitor.php') ?: __DIR__ . '/system-monitor.php'));
$taskCmd = 'schtasks /Create /TN "VibeStream Monitor" /SC HOURLY /MO 1 /TR "\\"' . $phpExe . '\\" \\"' . $monitorPath . '\\"" /F';

$autoOn = defined('VS_AUTO_BACKUP_ENABLED') && VS_AUTO_BACKUP_ENABLED;

include "header.php";
if (function_exists('vs_print_styles')) {
    vs_print_styles();
}
$flashClass = ['success' => 'success', 'warning' => 'warning'][$flash['type'] ?? ''] ?? 'danger';
?>
<style>
/* ===== Backup page (red + black design) ===== */
.bkx { --bk-red: #ff2a35; --bk-red2: #b50d18; --bk-card: #0d0d11; --bk-line: rgba(255,255,255,.10); --bk-text: #f4f4f6; --bk-muted: #a8a8b3; --bk-ok: #2fe08a; --bk-danger: #ff7b83; color: var(--bk-text); }
.bkx a { text-decoration: none; }
.bkx-hero { position: relative; overflow: hidden; display: flex; align-items: center; gap: clamp(16px, 3vw, 40px); min-height: 220px; padding: 28px clamp(18px, 3vw, 40px); border-radius: 20px; border: 1px solid rgba(255,42,53,.55);
    background: repeating-linear-gradient(115deg, transparent 0 60px, rgba(255,42,53,.06) 60px 62px), radial-gradient(520px 240px at 12% 40%, rgba(255,42,53,.35), transparent 70%), radial-gradient(500px 260px at 100% 100%, rgba(200,12,24,.55), transparent 70%), linear-gradient(110deg, #0a0507 0%, #1d060b 55%, #0a0406 100%);
    box-shadow: 0 0 0 1px rgba(255,42,53,.12), 0 20px 60px -30px rgba(255,42,53,.8); }
.bkx-cloud { width: clamp(120px, 16vw, 210px); height: auto; flex: 0 0 auto; filter: drop-shadow(0 0 18px rgba(255,42,53,.8)); position: relative; z-index: 1; }
.bkx-hero-copy { position: relative; z-index: 1; min-width: 0; max-width: 620px; }
.bkx-title { margin: 0; font-size: clamp(46px, 7vw, 88px); line-height: .95; font-style: italic; font-weight: 800; letter-spacing: -.03em; }
.bkx-title .a { background: linear-gradient(180deg, #fff, #aeaeb6); -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
.bkx-title .b { color: var(--bk-red); text-shadow: 0 0 24px rgba(255,42,53,.55); }
.bkx-sub { margin: 12px 0 0; font-size: clamp(14px, 1.6vw, 17px); line-height: 1.5; color: #e9e9ee; }
.bkx-sub em { font-style: normal; color: var(--bk-red); }
.bkx-film { position: absolute; right: -30px; top: 50%; width: min(48%, 520px); height: auto; transform: translateY(-50%); opacity: .95; pointer-events: none; }
.bkx-back { position: absolute; right: 16px; top: 14px; z-index: 2; display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border-radius: 999px; border: 1px solid var(--bk-line); background: rgba(10,10,14,.7); color: var(--bk-text); font-size: 13px; font-weight: 600; }
.bkx-back:hover { border-color: var(--bk-red); color: #fff; }

.bkx-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-top: 16px; }
.bkx-stat { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px; border: 1px solid var(--bk-line); background: var(--bk-card); min-width: 0; }
.bkx-stat > i { display: grid; place-items: center; width: 40px; height: 40px; flex: 0 0 40px; border-radius: 50%; background: rgba(255,42,53,.14); color: var(--bk-red); font-size: 18px; }
.bkx-stat.warn > i { background: rgba(255,190,50,.14); color: #ffbe32; }
.bkx-stat b { display: block; font-size: 18px; line-height: 1.15; }
.bkx-stat span { display: block; color: var(--bk-muted); font-size: 12px; }

.bkx-panel { margin-top: 18px; padding: 18px clamp(14px, 2vw, 22px) 20px; border-radius: 18px; border: 1px solid var(--bk-line); background: linear-gradient(180deg, #101015, #0a0a0d); }
.bkx-panel > h2, .bkx-panel-head h2 { display: flex; align-items: center; gap: 12px; margin: 0; font-size: 21px; font-weight: 700; color: var(--bk-text); }
.bkx-panel h2 i { color: var(--bk-red); font-size: 24px; }
.bkx-panel-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
.bkx-note { margin: 4px 0 0; color: var(--bk-muted); font-size: 13px; }

.bkx-options { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-top: 14px; }
.bkx-opt { position: relative; display: flex; flex-direction: column; gap: 14px; padding: 20px; border-radius: 14px; border: 1px solid rgba(255,42,53,.6);
    background: radial-gradient(280px 160px at 0 0, rgba(255,42,53,.22), transparent 70%), linear-gradient(180deg, #14090c, #0a0608); box-shadow: 0 0 22px -8px rgba(255,42,53,.55), inset 0 0 40px -22px rgba(255,42,53,.5); }
.bkx-opt-head { display: flex; align-items: flex-start; gap: 16px; }
.bkx-opt-ico { display: grid; place-items: center; width: 62px; height: 62px; flex: 0 0 62px; border-radius: 50%; color: #fff; font-size: 30px; background: linear-gradient(145deg, #ff3b46, #c40f1b); box-shadow: 0 0 20px rgba(255,42,53,.55); }
.bkx-opt-ico.plain { background: none; box-shadow: none; color: var(--bk-red); font-size: 54px; width: 62px; }
.bkx-opt h3 { margin: 4px 0 4px; font-size: 20px; font-weight: 700; }
.bkx-opt p { margin: 0; color: #dcdce2; font-size: 14.5px; line-height: 1.45; }
.bkx-opt form { margin: 0; display: grid; gap: 10px; margin-top: auto; }
.bkx-select { width: 100%; height: 40px; padding: 0 12px; border-radius: 10px; border: 1px solid var(--bk-line); background: #0b0b0f; color: var(--bk-text); font: inherit; font-size: 13.5px; }
.bkx-select:focus, .bkx-field:focus { outline: none; border-color: var(--bk-red); box-shadow: 0 0 0 3px rgba(255,42,53,.22); }
.bkx-btn { display: inline-flex; align-items: center; justify-content: center; gap: 9px; height: 46px; padding: 0 22px; border-radius: 10px; border: 1px solid var(--bk-line); background: #07070a; color: #fff; font: inherit; font-weight: 700; font-size: 15px; cursor: pointer; transition: border-color .15s, box-shadow .15s, transform .15s; }
.bkx-btn:hover:not(:disabled) { border-color: var(--bk-red); box-shadow: 0 0 16px rgba(255,42,53,.35); transform: translateY(-1px); }
.bkx-btn:disabled { opacity: .6; cursor: default; }
.bkx-btn.red { background: linear-gradient(180deg, #ff3b46, #c40f1b); border-color: transparent; box-shadow: 0 0 20px rgba(255,42,53,.45); }
.bkx-btn.pill { border-radius: 999px; border-color: rgba(255,42,53,.7); }
.bkx-btn.sm { height: 34px; padding: 0 14px; font-size: 13px; border-radius: 999px; font-weight: 600; }
.bkx-link { background: none; border: 0; padding: 0; color: var(--bk-muted); font: inherit; font-size: 12.5px; text-align: center; cursor: pointer; text-decoration: underline; }
.bkx-link:hover { color: #fff; }
.bkx-auto { display: flex; flex-direction: column; align-items: center; gap: 8px; margin-top: auto; }
.bkx-switch { position: relative; width: 62px; height: 32px; border-radius: 999px; background: #33333a; flex: 0 0 auto; }
.bkx-switch::after { content: ""; position: absolute; top: 3px; left: 3px; width: 26px; height: 26px; border-radius: 50%; background: #fff; transition: transform .2s; }
.bkx-switch.on { background: linear-gradient(90deg, #ff3b46, #c40f1b); box-shadow: 0 0 16px rgba(255,42,53,.55); }
.bkx-switch.on::after { transform: translateX(30px); }
.bkx-state { display: inline-flex; align-items: center; gap: 7px; font-weight: 600; font-size: 15px; color: #2fe08a; }
.bkx-state.off { color: #ffbe32; }
.bkx-auto small { color: var(--bk-muted); text-align: center; }
.bkx-file-name { color: var(--bk-muted); font-size: 12px; text-align: center; min-height: 1em; overflow-wrap: anywhere; }

.bkx-table-wrap { overflow-x: auto; }
.bkx-table { width: 100%; border-collapse: collapse; min-width: 760px; }
.bkx-table th { padding: 10px 14px; text-align: left; font-weight: 500; font-size: 14px; color: var(--bk-muted); border-bottom: 1px solid var(--bk-line); }
.bkx-table td { padding: 14px; border-bottom: 1px solid rgba(255,255,255,.07); font-size: 15px; vertical-align: middle; }
.bkx-table tr:last-child td { border-bottom: 0; }
.bkx-table .r { text-align: right; }
.bkx-badge { display: inline-block; min-width: 76px; padding: 4px 14px; border-radius: 999px; text-align: center; font-size: 13px; font-weight: 600; background: #26262d; color: #f4f4f6; }
.bkx-badge.auto { background: #5a0912; color: #ffd9dc; }
.bkx-badge.keep { min-width: 0; padding: 2px 10px; margin-left: 6px; background: rgba(47,224,138,.14); color: #2fe08a; font-size: 11px; }
.bkx-ok { display: inline-flex; align-items: center; gap: 8px; color: #2fe08a; font-weight: 500; }
.bkx-ok i { font-size: 20px; }
.bkx-fname { display: block; font-size: 12px; color: var(--bk-muted); margin-top: 3px; overflow-wrap: anywhere; }
.bkx-actions { display: inline-flex; align-items: center; justify-content: flex-end; gap: 8px; flex-wrap: wrap; }
.bkx-actions form { margin: 0; }
.bkx-more { position: relative; }
.bkx-more > summary { list-style: none; display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; border: 1px solid var(--bk-line); cursor: pointer; color: var(--bk-text); }
.bkx-more > summary::-webkit-details-marker { display: none; }
.bkx-more > summary:hover, .bkx-more[open] > summary { border-color: var(--bk-red); }
.bkx-menu { position: absolute; right: 0; top: calc(100% + 6px); z-index: 30; min-width: 190px; padding: 6px; border-radius: 12px; border: 1px solid rgba(255,42,53,.5); background: #0d0d11; box-shadow: 0 14px 40px rgba(0,0,0,.6); text-align: left; }
.bkx-menu form { margin: 0; }
.bkx-menu a, .bkx-menu button { display: flex; align-items: center; gap: 10px; width: 100%; padding: 9px 12px; border: 0; border-radius: 8px; background: none; color: var(--bk-text); font: inherit; font-size: 14px; cursor: pointer; text-align: left; }
.bkx-menu a:hover, .bkx-menu button:hover { background: rgba(255,42,53,.14); }
.bkx-menu .danger { color: #ff7b83; }
.bkx-restore-row[hidden] { display: none; }
.bkx-restore { margin: 0; padding: 14px; border-radius: 12px; border: 1px solid rgba(255,190,50,.45); background: rgba(255,190,50,.06); }
.bkx-restore p { margin: 0 0 10px; font-size: 13px; color: #ff9aa0; }
.bkx-restore label.chk { display: flex; align-items: center; gap: 8px; font-size: 13px; margin-bottom: 10px; }
.bkx-restore .row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.bkx-field { height: 40px; padding: 0 12px; border-radius: 10px; border: 1px solid var(--bk-line); background: #0b0b0f; color: var(--bk-text); font: inherit; min-width: 220px; }
.bkx-empty { text-align: center; color: var(--bk-muted); padding: 30px 12px; }
.bkx-cmd { margin: 8px 0 0; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--bk-line); background: #07070a; color: #e9e9ee; font-size: 12.5px; white-space: pre-wrap; overflow-wrap: anywhere; }
.bkx-panel .table { color: var(--bk-text); --bs-table-bg: transparent; --bs-table-color: var(--bk-text); --bs-table-border-color: rgba(255,255,255,.08); }
.bkx-panel code { color: #ffb3b8; }
.bkx-pill { display: inline-block; margin-left: 8px; padding: 2px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; vertical-align: middle; }
.bkx-pill.on { background: rgba(47,224,138,.16); color: #2fe08a; }
.bkx-pill.off { background: rgba(255,190,50,.16); color: #ffbe32; }

@media (max-width: 1100px) { .bkx-options { grid-template-columns: 1fr; } .bkx-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } .bkx-film { opacity: .35; } }
@media (max-width: 720px) {
    .bkx-hero { flex-direction: column; align-items: flex-start; padding-top: 54px; }
    .bkx-cloud { width: 110px; }
    .bkx-film { display: none; }
    .bkx-stats { grid-template-columns: 1fr; }
    .bkx-btn { width: 100%; }
    .bkx-field { min-width: 0; width: 100%; }
}
@media (prefers-reduced-motion: reduce) { .bkx-btn, .bkx-switch::after { transition: none; } }

html[data-theme="light"] .admin-shell main.bkx-page {
    background: radial-gradient(900px 420px at 100% 0, rgba(255,42,53,.08), transparent 62%), #fff8f8 !important;
    color: #281c1d;
}
html[data-theme="light"] .bkx {
    --bk-red: #cf1823;
    --bk-red2: #a90d17;
    --bk-card: #fff;
    --bk-line: rgba(144,31,38,.19);
    --bk-text: #281c1d;
    --bk-muted: #695b5d;
    --bk-ok: #08783e;
    --bk-danger: #b4232d;
    color-scheme: light;
    color: var(--bk-text);
}
html[data-theme="light"] .admin-shell .dashboard-content .bkx :is(h1,h2,h3,h4,h5,h6) { color: var(--bk-text) !important; }
html[data-theme="light"] .admin-shell .dashboard-content .bkx .bkx-title .b { color: var(--bk-red) !important; }
html[data-theme="light"] .admin-shell .dashboard-content .bkx :is(p,small,.bkx-note,.bkx-file-name,.bkx-fname,.bkx-stat span) { color: var(--bk-muted) !important; }
html[data-theme="light"] .admin-shell .dashboard-content .bkx .bkx-sub { color: #514446 !important; }
html[data-theme="light"] .admin-shell .dashboard-content .bkx .bkx-restore p { color: var(--bk-danger) !important; }
html[data-theme="light"] .bkx-hero {
    border-color: rgba(207,24,35,.28);
    background: repeating-linear-gradient(115deg, transparent 0 60px, rgba(207,24,35,.035) 60px 62px), radial-gradient(520px 240px at 12% 40%, rgba(255,42,53,.16), transparent 70%), radial-gradient(500px 260px at 100% 100%, rgba(255,220,222,.78), transparent 70%), linear-gradient(110deg, #fff 0%, #fff4f4 55%, #fff 100%);
    box-shadow: 0 12px 36px rgba(110,24,30,.08), 0 0 0 1px rgba(207,24,35,.04);
}
html[data-theme="light"] .bkx-title .a { background: linear-gradient(180deg, #25191a, #65595a); -webkit-background-clip: text; background-clip: text; }
html[data-theme="light"] .bkx-sub { color: #514446; }
html[data-theme="light"] .bkx-back { background: rgba(255,255,255,.9); }
html[data-theme="light"] .bkx-back:hover,
html[data-theme="light"] .bkx-link:hover { color: #8e1019; }
html[data-theme="light"] .bkx-cloud path:first-of-type { fill: #fff7f7; }
html[data-theme="light"] .bkx-film > g > rect { fill: #fff3f3; }
html[data-theme="light"] .bkx-stat,
html[data-theme="light"] .bkx-panel { background: #fff; box-shadow: 0 8px 26px rgba(95,29,34,.07); }
html[data-theme="light"] .bkx-opt {
    background: radial-gradient(280px 160px at 0 0, rgba(255,42,53,.09), transparent 70%), linear-gradient(180deg, #fff, #fffafa);
    box-shadow: 0 8px 20px rgba(106,25,30,.06), inset 0 0 34px -26px rgba(255,42,53,.22);
}
html[data-theme="light"] .bkx-opt p { color: #5e5153; }
html[data-theme="light"] .bkx-select,
html[data-theme="light"] .bkx-field { background: #fff; color: var(--bk-text); }
html[data-theme="light"] .bkx-btn:not(.red) { background: #fff; color: #352729; }
html[data-theme="light"] .bkx-btn:not(.red):hover:not(:disabled) { background: #fff5f5; }
html[data-theme="light"] .bkx-switch:not(.on) { background: #c9c4c5; }
html[data-theme="light"] .bkx-state { color: var(--bk-ok); }
html[data-theme="light"] .bkx-state.off,
html[data-theme="light"] .bkx-stat.warn > i { color: #865500; }
html[data-theme="light"] .bkx-badge { background: #eee9ea; color: #392e30; }
html[data-theme="light"] .bkx-badge.auto { background: #fbe2e4; color: #94121b; }
html[data-theme="light"] .bkx-badge.keep { background: rgba(8,120,62,.1); color: var(--bk-ok); }
html[data-theme="light"] .bkx-ok,
html[data-theme="light"] .bkx-pill.on { color: var(--bk-ok); }
html[data-theme="light"] .bkx-more > summary { background: #fff; }
html[data-theme="light"] .bkx-menu { background: #fff; box-shadow: 0 14px 36px rgba(54,24,27,.18); }
html[data-theme="light"] .bkx-menu .danger { color: var(--bk-danger); }
html[data-theme="light"] .bkx-restore { background: #fffaf0; }
html[data-theme="light"] .bkx-cmd { background: #f8f5f5; color: #35292b; }
html[data-theme="light"] .bkx-panel code { color: #a3151e; }
html[data-theme="light"] .bkx-pill.off { background: rgba(138,89,0,.1); color: #805100; }
html[data-theme="light"] .admin-shell .dashboard-content .bkx table { color: var(--bk-text) !important; --bs-table-color: var(--bk-text); }
</style>

      <main class="dashboard-content bkx-page">
        <div class="container-fluid px-3 px-lg-4 py-4 bkx">

          <section class="bkx-hero" aria-labelledby="bkxTitle">
            <a class="bkx-back" href="index.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Dashboard</a>
            <svg class="bkx-cloud" viewBox="0 0 240 200" aria-hidden="true">
              <defs>
                <linearGradient id="bkArrow" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ff5a63"/><stop offset="1" stop-color="#c40f1b"/></linearGradient>
              </defs>
              <ellipse cx="120" cy="150" rx="104" ry="26" fill="none" stroke="#ff2a35" stroke-width="3" opacity=".85" transform="rotate(-8 120 150)"/>
              <ellipse cx="120" cy="150" rx="92" ry="20" fill="none" stroke="#ff6a72" stroke-width="1.5" opacity=".6" transform="rotate(-8 120 150)"/>
              <path d="M70 140a34 34 0 0 1-4-67 46 46 0 0 1 88-12 40 40 0 0 1 18 79z" fill="#0b0508" stroke="#ff2a35" stroke-width="5" stroke-linejoin="round"/>
              <path d="M120 128V86l-18 18M120 86l18 18" fill="none" stroke="url(#bkArrow)" stroke-width="13" stroke-linecap="round" stroke-linejoin="round"/>
              <path d="M120 128V92" stroke="url(#bkArrow)" stroke-width="13" stroke-linecap="round"/>
            </svg>
            <div class="bkx-hero-copy">
              <h1 class="bkx-title" id="bkxTitle"><span class="a">Back</span><span class="b">up</span></h1>
              <p class="bkx-sub">Keep your data <em>safe!</em> Save a copy of your database and uploaded files, check it, and put it back whenever you need it. Every backup is opened again and checked before it is kept.</p>
            </div>
            <svg class="bkx-film" viewBox="0 0 520 220" aria-hidden="true">
              <g transform="rotate(-14 300 110)">
                <rect x="120" y="60" width="520" height="104" rx="6" fill="#12050a" stroke="#ff2a35" stroke-width="4"/>
                <g fill="#ff2a35" opacity=".9">
                  <rect x="140" y="70" width="14" height="10" rx="2"/><rect x="176" y="70" width="14" height="10" rx="2"/><rect x="212" y="70" width="14" height="10" rx="2"/><rect x="248" y="70" width="14" height="10" rx="2"/><rect x="284" y="70" width="14" height="10" rx="2"/><rect x="320" y="70" width="14" height="10" rx="2"/><rect x="356" y="70" width="14" height="10" rx="2"/><rect x="392" y="70" width="14" height="10" rx="2"/><rect x="428" y="70" width="14" height="10" rx="2"/><rect x="464" y="70" width="14" height="10" rx="2"/>
                  <rect x="140" y="144" width="14" height="10" rx="2"/><rect x="176" y="144" width="14" height="10" rx="2"/><rect x="212" y="144" width="14" height="10" rx="2"/><rect x="248" y="144" width="14" height="10" rx="2"/><rect x="284" y="144" width="14" height="10" rx="2"/><rect x="320" y="144" width="14" height="10" rx="2"/><rect x="356" y="144" width="14" height="10" rx="2"/><rect x="392" y="144" width="14" height="10" rx="2"/><rect x="428" y="144" width="14" height="10" rx="2"/><rect x="464" y="144" width="14" height="10" rx="2"/>
                </g>
                <path d="M200 92v40l36-20z" fill="none" stroke="#ff2a35" stroke-width="4" stroke-linejoin="round"/>
                <path d="M380 88v48l42-24z" fill="#ff2a35"/>
              </g>
            </svg>
          </section>

          <?php if ($flash): ?>
            <div class="alert alert-<?php echo $flashClass; ?> mt-3" role="alert"><?php echo bk_e($flash['text']); ?></div>
          <?php endif; ?>
          <?php if ($isStale): ?>
            <div class="alert alert-warning mt-3" role="alert">
              <?php echo $rows ? 'Your last backup is ' . bk_e(vs_backup_ago($lastTs)) . '. Make a new one.' : 'No backup has been made yet. Make your first one below.'; ?>
            </div>
          <?php endif; ?>
          <?php if (!$mailReady): ?>
            <div class="alert alert-warning mt-3" role="alert">
              <strong>E-mail alerts are not set up.</strong> Without them nobody tells you when a backup fails. Open <a href="system-check.php">System check</a> and fill in the e-mail settings (only the app password is missing), then use <em>Send a test e-mail</em> below.
            </div>
          <?php endif; ?>
          <?php if ($beatLate): ?>
            <div class="alert alert-warning mt-3" role="alert">
              <strong>Automatic backups are not running.</strong> The background monitor <?php echo $beatTs ? 'last ran ' . bk_e(vs_backup_ago($beatTs)) : 'has never run'; ?>. Set it up once (see "Automatic backups" below).
            </div>
          <?php endif; ?>

          <section class="bkx-stats" aria-label="Backup summary">
            <div class="bkx-stat"><i class="bi bi-archive" aria-hidden="true"></i><div><b><?php echo count($rows); ?></b><span>Saved backups (newest <?php echo (int)VS_BACKUP_KEEP; ?> + Keep)</span></div></div>
            <div class="bkx-stat<?php echo $isStale ? ' warn' : ''; ?>"><i class="bi bi-clock-history" aria-hidden="true"></i><div><b><?php echo $rows ? bk_e(vs_backup_ago($lastTs)) : 'Never'; ?></b><span>Last backup &middot; warns after <?php echo (int)VS_BACKUP_STALE_DAYS; ?> days</span></div></div>
            <div class="bkx-stat"><i class="bi bi-hdd" aria-hidden="true"></i><div><b><?php echo bk_e(vs_backup_human($totalSize)); ?></b><span><?php echo $disk ? bk_e(vs_backup_human($disk['free'])) . ' free on the disk' : 'in the backups folder'; ?></span></div></div>
            <div class="bkx-stat<?php echo $beatLate ? ' warn' : ''; ?>"><i class="bi bi-activity" aria-hidden="true"></i><div><b><?php echo $beatTs ? bk_e(vs_backup_ago($beatTs)) : 'Never ran'; ?></b><span>Monitor<?php echo $beatTs && empty($beat['ok']) ? ' &middot; last run found problems' : ''; ?></span></div></div>
          </section>

          <section class="bkx-panel" aria-labelledby="bkxOptTitle">
            <div class="bkx-panel-head">
              <div>
                <h2 id="bkxOptTitle"><i class="bi bi-cloud-arrow-up-fill" aria-hidden="true"></i><span>Backup Options</span></h2>
                <p class="bkx-note">Large sites can take a minute. Keep this page open until it finishes.<?php echo trim((string)VS_BACKUP_COPY_DIR) !== '' ? ' An extra copy is also saved in ' . bk_e(VS_BACKUP_COPY_DIR) . '.' : ''; ?></p>
              </div>
            </div>
            <div class="bkx-options">

              <article class="bkx-opt">
                <div class="bkx-opt-head">
                  <span class="bkx-opt-ico"><i class="bi bi-arrow-down" aria-hidden="true"></i></span>
                  <div><h3>Download Backup</h3><p>Save your data as a file (on your device).</p></div>
                </div>
                <form method="post" action="backup.php" id="bkxCreate">
                  <input type="hidden" name="csrf" value="<?php echo bk_e($csrf); ?>">
                  <input type="hidden" name="action" value="create">
                  <label class="visually-hidden" for="bk-format">Backup type</label>
                  <select class="bkx-select" id="bk-format" name="format">
                    <option value="zip"<?php echo $hasZip ? '' : ' disabled'; ?>>Full backup: database + files (.zip)<?php echo $hasZip ? '' : ' - zip not enabled'; ?></option>
                    <option value="gz"<?php echo $hasGz ? '' : ' disabled'; ?>>Database only, compressed (.sql.gz)<?php echo $hasGz ? '' : ' - zlib not enabled'; ?></option>
                    <option value="sql">Database only, plain (.sql)</option>
                  </select>
                  <button class="bkx-btn red" type="submit" name="dl" value="1"><i class="bi bi-download" aria-hidden="true"></i> Download Backup</button>
                  <button class="bkx-link" type="submit">Save on the server only (no download)</button>
                </form>
              </article>

              <article class="bkx-opt">
                <div class="bkx-opt-head">
                  <span class="bkx-opt-ico plain"><i class="bi bi-cloud-upload-fill" aria-hidden="true"></i></span>
                  <div><h3>Upload Backup</h3><p>Restore your data from a previous backup file (.zip, .sql.gz or .sql).</p></div>
                </div>
                <form method="post" action="backup.php" enctype="multipart/form-data" id="bkxUpload">
                  <input type="hidden" name="csrf" value="<?php echo bk_e($csrf); ?>">
                  <input type="hidden" name="action" value="upload">
                  <input id="bk-upload" type="file" name="backup_file" accept=".zip,.gz,.sql" required hidden>
                  <label class="bkx-btn pill" for="bk-upload" style="cursor:pointer"><i class="bi bi-folder2-open" aria-hidden="true"></i> Choose File</label>
                  <div class="bkx-file-name" id="bkxFileName">It is checked as soon as you choose it. Up to <?php echo bk_e(ini_get('upload_max_filesize')); ?>.</div>
                </form>
              </article>

              <article class="bkx-opt">
                <div class="bkx-opt-head">
                  <span class="bkx-opt-ico plain"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                  <div><h3>Auto Backup</h3><p>Automatically back up your data<?php echo $autoOn ? ' every ' . (int)VS_AUTO_BACKUP_EVERY_DAYS . ' days.' : '.'; ?></p></div>
                </div>
                <div class="bkx-auto">
                  <span class="bkx-switch<?php echo $autoOn ? ' on' : ''; ?>" role="img" aria-label="Automatic backups are <?php echo $autoOn ? 'on' : 'off'; ?>"></span>
                  <span class="bkx-state<?php echo $autoOn ? '' : ' off'; ?>"><i class="bi bi-<?php echo $autoOn ? 'check-circle-fill' : 'exclamation-circle-fill'; ?>" aria-hidden="true"></i> <?php echo $autoOn ? 'Enabled' : 'Disabled'; ?></span>
                  <small>Change it at the top of <code>backup-core.php</code>.</small>
                </div>
              </article>

            </div>
          </section>

          <section class="bkx-panel" aria-labelledby="bkxRecentTitle">
            <div class="bkx-panel-head">
              <div>
                <h2 id="bkxRecentTitle"><i class="bi bi-clock-history" aria-hidden="true"></i><span>Recent Backups</span></h2>
                <p class="bkx-note"><strong>Check</strong> opens a backup and makes sure it is complete. <strong>Keep</strong> protects it from being deleted. <strong>Restore</strong> puts it back (a safety backup of your current data is made first).</p>
              </div>
            </div>
            <div class="bkx-table-wrap">
              <table class="bkx-table">
                <thead>
                  <tr>
                    <th scope="col">Date &amp; Time</th>
                    <th scope="col">Type</th>
                    <th scope="col">Size</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="r">Actions</th>
                  </tr>
                </thead>
                <tbody>
                <?php if ($rows): foreach ($rows as $i => $r): ?>
                  <tr>
                    <td>
                      <?php echo bk_e(date('M j, Y – h:i A', $r['time'])); ?>
                      <span class="bkx-fname"><?php echo bk_e($r['name']); ?> &middot; <?php echo $r['full'] ? 'database + files' : 'database only'; ?><?php echo $r['by'] !== '' ? ' &middot; by ' . bk_e($r['by']) : ''; ?><?php if ($r['sha'] !== ''): ?> &middot; <span title="Checksum (SHA-256): proves the file was not changed or damaged"><code><?php echo bk_e(substr($r['sha'], 0, 12)); ?>&hellip;</code></span><?php endif; ?></span>
                    </td>
                    <td><span class="bkx-badge<?php echo $r['auto'] ? ' auto' : ''; ?>"><?php echo $r['auto'] ? 'Auto' : 'Manual'; ?></span><?php if ($r['kept']): ?><span class="bkx-badge keep">Keep</span><?php endif; ?></td>
                    <td><?php echo bk_e(vs_backup_human($r['size'])); ?></td>
                    <td><span class="bkx-ok"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Successful</span></td>
                    <td class="r">
                      <div class="bkx-actions">
                        <a class="bkx-btn sm" href="backup.php?download=<?php echo urlencode($r['name']); ?>&amp;t=<?php echo urlencode($csrf); ?>"><i class="bi bi-download" aria-hidden="true"></i> Download</a>
                        <button type="button" class="bkx-btn sm" data-restore="bkxRestore<?php echo (int)$i; ?>" aria-expanded="false"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restore</button>
                        <details class="bkx-more">
                          <summary aria-label="More actions for <?php echo bk_e($r['name']); ?>"><i class="bi bi-three-dots" aria-hidden="true"></i></summary>
                          <div class="bkx-menu">
                            <form method="post" action="backup.php">
                              <input type="hidden" name="csrf" value="<?php echo bk_e($csrf); ?>">
                              <input type="hidden" name="file" value="<?php echo bk_e($r['name']); ?>">
                              <button type="submit" name="action" value="check"><i class="bi bi-shield-check" aria-hidden="true"></i> Check backup</button>
                            </form>
                            <a href="backup.php?checksum=<?php echo urlencode($r['name']); ?>&amp;t=<?php echo urlencode($csrf); ?>" title="Download a SHA-256 checksum to verify this backup after copying it"><i class="bi bi-fingerprint" aria-hidden="true"></i> Checksum</a>
                            <form method="post" action="backup.php">
                              <input type="hidden" name="csrf" value="<?php echo bk_e($csrf); ?>">
                              <input type="hidden" name="file" value="<?php echo bk_e($r['name']); ?>">
                              <button type="submit" name="action" value="<?php echo $r['kept'] ? 'unpin' : 'pin'; ?>"><i class="bi bi-pin-angle" aria-hidden="true"></i> <?php echo $r['kept'] ? 'Unkeep' : 'Keep this backup'; ?></button>
                            </form>
                            <form method="post" action="backup.php" onsubmit="return confirm('Delete this backup? This cannot be undone.');">
                              <input type="hidden" name="csrf" value="<?php echo bk_e($csrf); ?>">
                              <input type="hidden" name="action" value="delete">
                              <input type="hidden" name="file" value="<?php echo bk_e($r['name']); ?>">
                              <button type="submit" class="danger"><i class="bi bi-trash" aria-hidden="true"></i> Delete</button>
                            </form>
                          </div>
                        </details>
                      </div>
                    </td>
                  </tr>
                  <tr class="bkx-restore-row" id="bkxRestore<?php echo (int)$i; ?>" hidden>
                    <td colspan="5">
                      <form method="post" action="backup.php" class="bkx-restore" onsubmit="if(!confirm('Replace your current database with this backup?')){return false;}var b=this.querySelector('button[type=submit]');setTimeout(function(){b.disabled=true;b.textContent='Restoring... keep this page open';},0);">
                        <input type="hidden" name="csrf" value="<?php echo bk_e($csrf); ?>">
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="file" value="<?php echo bk_e($r['name']); ?>">
                        <p><strong>This replaces your current database</strong> with this backup. Anything added since <?php echo bk_e(date('M d, H:i', $r['time'])); ?> is lost, but a safety backup of the current data is saved first.</p>
                        <?php if ($r['full']): ?>
                          <label class="chk"><input class="form-check-input mt-0" type="checkbox" name="with_uploads" value="1" checked> Also put back the uploaded files (videos, avatars, icons)</label>
                        <?php endif; ?>
                        <div class="row">
                          <input class="bkx-field" name="confirm_text" placeholder="Type RESTORE to confirm" autocomplete="off" aria-label="Type RESTORE to confirm">
                          <button class="bkx-btn sm red" type="submit"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restore now</button>
                          <button class="bkx-btn sm" type="button" data-restore-cancel="bkxRestore<?php echo (int)$i; ?>">Cancel</button>
                        </div>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td colspan="5" class="bkx-empty">No backups saved yet. Press &ldquo;Download Backup&rdquo; above to make your first one.</td></tr>
                <?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>

          <section class="bkx-panel" aria-labelledby="bkxMailTitle">
            <div class="bkx-panel-head">
              <div>
                <h2 id="bkxMailTitle"><i class="bi bi-envelope-check" aria-hidden="true"></i><span>E-mail alerts</span><?php echo $mailReady ? '<span class="bkx-pill on">On</span>' : '<span class="bkx-pill off">Not set up</span>'; ?></h2>
                <p class="bkx-note">
                  <?php echo $mailTo !== '' ? 'Alerts go to <strong>' . bk_e($mailTo) . '</strong>' : 'No owner e-mail is set in owner-guard.php.'; ?>.
                  You are e-mailed when: a backup fails, the newest backup is older than <?php echo (int)VS_BACKUP_STALE_DAYS; ?> days, the disk is almost full, the database is unreachable, a system check fails, the monitor crashes, a restore happens, and after each automatic backup.
                  <?php echo VS_BACKUP_EMAIL_COPY ? 'A copy of each automatic backup is attached.' : 'Attaching a copy of the backup is off (VS_BACKUP_EMAIL_COPY in backup-core.php).'; ?>
                </p>
              </div>
              <form method="post" action="backup.php" class="m-0">
                <input type="hidden" name="csrf" value="<?php echo bk_e($csrf); ?>">
                <button class="bkx-btn sm" type="submit" name="action" value="test_mail"><i class="bi bi-send" aria-hidden="true"></i> Send a test e-mail</button>
              </form>
            </div>
            <?php if ($mailLog): ?>
              <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                  <thead><tr><th scope="col">When</th><th scope="col">E-mail</th><th scope="col">Result</th></tr></thead>
                  <tbody>
                  <?php foreach ($mailLog as $m): ?>
                    <tr>
                      <td class="small" style="color:var(--bk-muted)"><?php echo bk_e(date('M d, H:i', (int)($m['time'] ?? 0))); ?></td>
                      <td><?php echo bk_e($m['subject'] ?? ''); ?></td>
                      <td class="small"><?php echo !empty($m['ok']) ? '<span style="color:var(--bk-ok)">Sent</span>' : '<span style="color:var(--bk-danger)">Failed</span> ' . bk_e($m['error'] ?? ''); ?></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php else: ?>
              <p class="bkx-note mb-0">No e-mail has been sent yet. Press the test button to check that it works.</p>
            <?php endif; ?>
          </section>

          <section class="bkx-panel" aria-labelledby="bkxAutoTitle">
            <div class="bkx-panel-head">
              <div>
                <h2 id="bkxAutoTitle"><i class="bi bi-calendar-check" aria-hidden="true"></i><span>Automatic backups</span><?php echo $beatLate ? '<span class="bkx-pill off">Not running</span>' : '<span class="bkx-pill on">Running</span>'; ?></h2>
                <p class="bkx-note">
                  <?php echo $autoOn ? 'A new backup is made every ' . (int)VS_AUTO_BACKUP_EVERY_DAYS . ' days (' . bk_e(strtoupper(VS_AUTO_BACKUP_FORMAT)) . ')' : 'Automatic backups are turned off'; ?>,
                  by the background monitor, which also checks your site and sends the e-mail alerts. Monitor last ran: <strong><?php echo $beatTs ? bk_e(vs_backup_ago($beatTs)) : 'never'; ?></strong>.
                  Change the settings at the top of <code>backup-core.php</code>.
                </p>
              </div>
            </div>
            <p class="small mb-1"><strong>Set it up once:</strong> double-click <code>schedule-monitor.bat</code> (in the adminpanel folder), or open Command Prompt as administrator and paste:</p>
            <pre class="bkx-cmd"><?php echo bk_e($taskCmd); ?></pre>
          </section>

          <?php if ($history): ?>
          <section class="bkx-panel" aria-labelledby="bkxHistTitle">
            <div class="bkx-panel-head">
              <div>
                <h2 id="bkxHistTitle"><i class="bi bi-journal-text" aria-hidden="true"></i><span>History</span></h2>
                <p class="bkx-note">The last <?php echo min(10, count($history)); ?> backups that were made.</p>
              </div>
            </div>
            <div class="table-responsive">
              <table class="table align-middle mb-0">
                <thead>
                  <tr><th scope="col">When</th><th scope="col">By</th><th scope="col">Type</th><th scope="col" class="text-end">Tables</th><th scope="col" class="text-end">Rows</th><th scope="col" class="text-end">Files</th><th scope="col" class="text-end">Size</th><th scope="col">Extra copy</th></tr>
                </thead>
                <tbody>
                <?php foreach (array_slice($history, 0, 10) as $h): ?>
                  <tr>
                    <td><?php echo bk_e($h['created'] ?? ''); ?></td>
                    <td style="color:var(--bk-muted)"><?php echo bk_e($h['by'] ?? ''); ?></td>
                    <td><?php echo bk_e(strtoupper((string)($h['format'] ?? ''))); ?></td>
                    <td class="text-end"><?php echo (int)($h['tables'] ?? 0); ?></td>
                    <td class="text-end"><?php echo number_format((int)($h['rows'] ?? 0)); ?></td>
                    <td class="text-end"><?php echo (int)($h['files'] ?? 0); ?></td>
                    <td class="text-end"><?php echo bk_e(vs_backup_human((int)($h['size'] ?? 0))); ?></td>
                    <td class="small" style="color:<?php echo (($h['copy'] ?? '') === 'ok') ? 'var(--bk-ok)' : 'var(--bk-muted)'; ?>"><?php echo bk_e(($h['copy'] ?? '') === '' ? '—' : (string)$h['copy']); ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
          <?php endif; ?>
        </div>
      </main>

      <footer class="admin-footer">
        <div class="container-fluid px-3 px-lg-4">
          <span>VibeStream Admin Panel</span>
        </div>
      </footer>
    </div>
  </div>

  <script src="./assets/js/bootstrap.bundle.min.js"></script>
  <script src="./assets/js/main.js"></script>
  <script>
  (function () {
    // Download Backup: show that it is working (after the form data has been collected)
    var create = document.getElementById('bkxCreate');
    if (create) {
      create.addEventListener('submit', function () {
        setTimeout(function () {
          Array.prototype.forEach.call(create.querySelectorAll('button'), function (b) { b.disabled = true; });
          var main = create.querySelector('.bkx-btn.red');
          if (main) { main.textContent = 'Working... keep this page open'; }
        }, 0);
      });
    }
    // Upload Backup: the file is sent (and checked on the server) as soon as it is chosen
    var file = document.getElementById('bk-upload');
    var form = document.getElementById('bkxUpload');
    var label = document.getElementById('bkxFileName');
    if (file && form) {
      file.addEventListener('change', function () {
        if (file.files && file.files.length) {
          if (label) { label.textContent = 'Uploading ' + file.files[0].name + ' ...'; }
          form.submit();
        }
      });
    }
    // Restore: open / close the confirmation row under a backup
    document.querySelectorAll('[data-restore]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var row = document.getElementById(btn.getAttribute('data-restore'));
        if (!row) { return; }
        var open = row.hidden;
        row.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) { var f = row.querySelector('input[name="confirm_text"]'); if (f) { f.focus(); } }
      });
    });
    document.querySelectorAll('[data-restore-cancel]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var row = document.getElementById(btn.getAttribute('data-restore-cancel'));
        if (row) { row.hidden = true; }
      });
    });
    // close the "..." menus when clicking elsewhere
    document.addEventListener('click', function (e) {
      document.querySelectorAll('.bkx-more[open]').forEach(function (d) { if (!d.contains(e.target)) { d.removeAttribute('open'); } });
    });
  })();
  </script>
</body>
</html>