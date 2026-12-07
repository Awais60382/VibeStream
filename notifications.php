<?php
/**
 * VibeStream - Main Website Notifications & Settings
 * Clean YouTube-style interface for both regular users and administrators.
 * Shows the exact settings layout with real-time saving and an optional notifications feed tab.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Any user or admin must be logged in to view their notifications/settings
if (empty($_SESSION['username'])) {
    header('Location: login.php?redirect=notifications.php');
    exit;
}

require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/notifications-store.php';

$isAdmin = isset($_SESSION['AdminSession']) || (isset($_SESSION['role']) && strcasecmp((string)$_SESSION['role'], 'Admin') === 0);
$useAdminShell = $isAdmin && !empty($_SESSION['AdminSession']);
$notificationPageUrl = $useAdminShell ? '../notifications.php' : 'notifications.php';
$notificationApiUrl = $useAdminShell ? '../notifications-api.php' : 'notifications-api.php';
if ($useAdminShell && empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

if (empty($_SESSION['notif_settings_csrf'])) {
    $_SESSION['notif_settings_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['notif_settings_csrf'];
$hasDb = isset($pdo) && $pdo instanceof PDO;

$uid = (int)($_SESSION['user_id'] ?? $_SESSION['UserId'] ?? $_SESSION['AdminId'] ?? $_SESSION['AdminID'] ?? 0);
if ($uid <= 0 && !empty($_SESSION['username']) && $hasDb) {
    try {
        $st = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $st->execute([$_SESSION['username']]);
        $uid = (int)$st->fetchColumn();
        if ($uid > 0) {
            $_SESSION['user_id'] = $uid;
        }
    } catch (Throwable $e) {}
}
if ($uid > 0 && empty($_SESSION['user_id'])) {
    $_SESSION['user_id'] = $uid;
}

$e = static function ($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

function ns_page_ensure_table(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS user_notification_prefs (
            user_id INT NOT NULL PRIMARY KEY,
            desktop_notifs TINYINT(1) NOT NULL DEFAULT 0,
            subscriptions TINYINT(1) NOT NULL DEFAULT 1,
            recommended TINYINT(1) NOT NULL DEFAULT 1,
            channel_activity TINYINT(1) NOT NULL DEFAULT 1,
            comment_activity TINYINT(1) NOT NULL DEFAULT 1,
            mentions TINYINT(1) NOT NULL DEFAULT 1,
            content_reuse TINYINT(1) NOT NULL DEFAULT 1,
            promotions TINYINT(1) NOT NULL DEFAULT 0,
            uploads TINYINT(1) NOT NULL DEFAULT 1,
            comments TINYINT(1) NOT NULL DEFAULT 1,
            likes TINYINT(1) NOT NULL DEFAULT 1,
            subscribers TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    $colsNeeded = [
        'desktop_notifs'   => 'TINYINT(1) NOT NULL DEFAULT 0',
        'subscriptions'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        'recommended'      => 'TINYINT(1) NOT NULL DEFAULT 1',
        'channel_activity' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'comment_activity' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'mentions'         => 'TINYINT(1) NOT NULL DEFAULT 1',
        'content_reuse'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        'promotions'       => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];
    try {
        $existing = $pdo->query('SHOW COLUMNS FROM user_notification_prefs')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($colsNeeded as $col => $type) {
            if (!in_array($col, $existing, true)) {
                $pdo->exec("ALTER TABLE user_notification_prefs ADD COLUMN `$col` $type");
            }
        }
    } catch (Throwable $e) {}
}

// Handle AJAX settings save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['csrf'])) {
    header('Content-Type: application/json');
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Session expired. Reload the page.');
        }
        if (!$hasDb) {
            throw new RuntimeException('Database unavailable.');
        }
        if ($uid <= 0) {
            throw new RuntimeException('User account ID not found. Please log in again.');
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        ns_page_ensure_table($pdo);

        $isDesk = isset($_POST['n_desktop_notifs']) ? 1 : 0;
        $isSub  = isset($_POST['n_subscriptions']) ? 1 : 0;
        $isRec  = isset($_POST['n_recommended']) ? 1 : 0;
        $isCh   = isset($_POST['n_channel_activity']) ? 1 : 0;
        $isCm   = isset($_POST['n_comment_activity']) ? 1 : 0;
        $isMen  = isset($_POST['n_mentions']) ? 1 : 0;
        $isReu  = isset($_POST['n_content_reuse']) ? 1 : 0;
        $isPro  = isset($_POST['n_promotions']) ? 1 : 0;

        $st = $pdo->prepare(
            'INSERT INTO user_notification_prefs (
                user_id, desktop_notifs, subscriptions, recommended, channel_activity,
                comment_activity, mentions, content_reuse, promotions,
                uploads, comments, likes, subscribers
            ) VALUES (
                :id, :desk, :sub, :rec, :ch, :cm, :men, :reu, :pro,
                :up, :com, :lik, :subs
            ) ON DUPLICATE KEY UPDATE
                desktop_notifs   = VALUES(desktop_notifs),
                subscriptions    = VALUES(subscriptions),
                recommended      = VALUES(recommended),
                channel_activity = VALUES(channel_activity),
                comment_activity = VALUES(comment_activity),
                mentions         = VALUES(mentions),
                content_reuse    = VALUES(content_reuse),
                promotions       = VALUES(promotions),
                uploads          = VALUES(uploads),
                comments         = VALUES(comments),
                likes            = VALUES(likes),
                subscribers      = VALUES(subscribers)'
        );
        $st->execute([
            ':id'   => $uid,
            ':desk' => $isDesk,
            ':sub'  => $isSub,
            ':rec'  => $isRec,
            ':ch'   => $isCh,
            ':cm'   => $isCm,
            ':men'  => $isMen,
            ':reu'  => $isReu,
            ':pro'  => $isPro,
            ':up'   => $isSub,
            ':com'  => $isCm,
            ':lik'  => $isCm,
            ':subs' => $isCh,
        ]);
        echo json_encode(['ok' => true]);
    } catch (Throwable $err) {
        error_log('notifications.php save failed: ' . $err->getMessage());
        echo json_encode(['ok' => false, 'error' => $err instanceof RuntimeException ? $err->getMessage() : 'Could not save settings.']);
    }
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = new mysqli('localhost', 'root', '', 'vibestream');
        $conn->set_charset('utf8mb4');
    } catch (Throwable $e) {}
}

if (isset($conn) && $conn instanceof mysqli) {
    vs_notifications_ensure_table($conn);
}

// Handle Mark All As Read on the feed
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'read_all') {
    if (isset($conn) && $conn instanceof mysqli && $uid > 0) {
        $stmt = $conn->prepare('UPDATE user_notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
        if ($stmt) {
            $stmt->bind_param('i', $uid);
            $stmt->execute();
            $stmt->close();
        }
    }
    header('Location: notifications.php?tab=feed');
    exit;
}

$prefs = [
    'desktop_notifs'   => 0,
    'subscriptions'    => 1,
    'recommended'      => 1,
    'channel_activity' => 1,
    'comment_activity' => 1,
    'mentions'         => 1,
    'content_reuse'    => 1,
    'promotions'       => 0,
];

if ($hasDb && $uid > 0) {
    try {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        ns_page_ensure_table($pdo);
        $ps = $pdo->prepare('SELECT * FROM user_notification_prefs WHERE user_id = :id LIMIT 1');
        $ps->execute([':id' => $uid]);
        $row = $ps->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            foreach ($prefs as $k => $v) {
                if (isset($row[$k])) {
                    $prefs[$k] = (int)$row[$k] === 1 ? 1 : 0;
                }
            }
            if (!isset($row['subscriptions']) && isset($row['uploads'])) {
                $prefs['subscriptions'] = (int)$row['uploads'] === 1 ? 1 : 0;
            }
            if (!isset($row['channel_activity']) && isset($row['subscribers'])) {
                $prefs['channel_activity'] = (int)$row['subscribers'] === 1 ? 1 : 0;
            }
            if (!isset($row['comment_activity']) && isset($row['comments'])) {
                $prefs['comment_activity'] = (int)$row['comments'] === 1 ? 1 : 0;
            }
        }
    } catch (Throwable $e) {}
}

$prefRows = [
    [
        'subscriptions',
        'Subscriptions',
        'Notify me about activity from the <a href="index.php">channels that I\'m subscribed to</a>',
        true
    ],
    [
        'recommended',
        'Recommended videos',
        'Notify me of videos that I might like based on what I watch',
        false
    ],
    [
        'channel_activity',
        'Activity on my channel',
        'Notify me about comments and other activity on my channel or videos',
        false
    ],
    [
        'comment_activity',
        'Activity on my comments',
        'Notify me about replies, likes and other activity on my comments, and activity on my posts on other channels',
        false
    ],
    [
        'mentions',
        'Mentions',
        'Notify me when others mention my channel',
        false
    ],
    [
        'content_reuse',
        'Others reusing my content',
        'Notify me when others share, remix or respond to my content on their channels',
        false
    ],
    [
        'promotions',
        'Promotional content and offerings',
        'Notify me of promotional content and offerings, like members-only perks',
        false
    ],
];

$activeTab = ($_GET['tab'] ?? 'feed') === 'settings' ? 'settings' : 'feed';
$notificationPage = max(1, (int)($_GET['page'] ?? 1));
$notificationsPerPage = 6;
$totalNotifications = 0;
$notificationPages = 1;
$notificationLoadError = '';
$items = [];
if (isset($conn) && $conn instanceof mysqli && $uid > 0) {
    try {
        $countStmt = $conn->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ?');
        if (!$countStmt) {
            throw new RuntimeException('Could not prepare notification count query.');
        }
        $countStmt->bind_param('i', $uid);
        $countStmt->execute();
        $totalNotifications = (int)$countStmt->get_result()->fetch_row()[0];
        $countStmt->close();

        $notificationPages = max(1, (int)ceil($totalNotifications / $notificationsPerPage));
        $notificationPage = min($notificationPage, $notificationPages);
        $offset = ($notificationPage - 1) * $notificationsPerPage;
        $listStmt = $conn->prepare(
            'SELECT id, type, channel_name, actor, video_id, title, message, link, is_read, created_at
             FROM user_notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?'
        );
        if (!$listStmt) {
            throw new RuntimeException('Could not prepare notification list query.');
        }
        $listStmt->bind_param('iii', $uid, $notificationsPerPage, $offset);
        $listStmt->execute();
        $items = $listStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $listStmt->close();
    } catch (Throwable $error) {
        error_log('Notifications page could not load user notifications: ' . $error->getMessage());
        $notificationLoadError = 'Notifications could not be loaded. Please try again.';
    }
} else {
    $notificationLoadError = 'Notifications could not be loaded. Please try again.';
}
$unreadCount = (isset($conn) && $conn instanceof mysqli && $uid > 0) ? vs_notifications_unread_count($conn, $uid) : 0;

$css = vs_notification_css() . <<<'CSS'
/* VibeStream - neon look for notifications.php.
   Non-neon red palette: dark by default and light in light mode. */

html:not([data-theme="light"]) {
    --na-bg: #05060f; --na-card: rgba(10, 13, 31, 0.88);
    --na-text: #eaf0ff; --na-muted: #8f9bd0;
    --na-cyan: #ff2a32; --na-cyan-text: #ff2a32; --na-pink: #ff2a32; --na-violet: #b50d16;
    --na-line: rgba(138, 92, 255, 0.55);
    --na-off: #171c42; --na-chip: rgba(23, 28, 66, 0.55);
    --na-glow-text: 0 0 10px rgba(255,42,50, 0.55);
    --yt-bg: #05060f; --yt-text: #eaf0ff; --yt-muted: #8f9bd0; --yt-blue: #ff2a32; --yt-switch-off: #171c42;
}
html[data-theme="light"] {
    --na-bg: #f4f6ff; --na-card: rgba(255, 255, 255, 0.92);
    --na-text: #0b1030; --na-muted: #55608f;
    --na-cyan: #ff2a32; --na-cyan-text: #00758f; --na-pink: #ff2a32; --na-violet: #b50d16;
    --na-line: rgba(124, 77, 255, 0.5);
    --na-off: #d9defa; --na-chip: rgba(255,42,50, 0.08);
    --na-glow-text: none;
    --yt-bg: #f4f6ff; --yt-text: #0b1030; --yt-muted: #55608f; --yt-blue: #00758f; --yt-switch-off: #d9defa;
}

/* page background */
html body { color: var(--na-text); background-attachment: fixed; }
html:not([data-theme="light"]) body {
    background:
        radial-gradient(900px 480px at 8% -8%, rgba(138, 92, 255, 0.20), transparent 70%),
        radial-gradient(800px 420px at 100% 0, rgba(255,42,50, 0.12), transparent 70%),
        radial-gradient(700px 500px at 50% 110%, rgba(255, 46, 147, 0.10), transparent 70%),
        #05060f;
    background-attachment: fixed;
}
html[data-theme="light"] body {
    background:
        radial-gradient(900px 480px at 8% -8%, rgba(124, 77, 255, 0.14), transparent 70%),
        radial-gradient(800px 420px at 100% 0, rgba(255,42,50, 0.14), transparent 70%),
        radial-gradient(700px 500px at 50% 110%, rgba(255, 46, 147, 0.10), transparent 70%),
        #f4f6ff;
    background-attachment: fixed;
}

.yt-container {
    max-width: 1040px;
    margin: 0 auto;
    padding: 24px 20px 80px;
}

/* title bar with a glowing underline */
.yt-topbar {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 16px;
    margin-bottom: 28px;
    padding-bottom: 16px;
}
.yt-topbar::after {
    content: ""; position: absolute; left: 0; right: 0; bottom: 0; height: 2px; border-radius: 2px;
    background: linear-gradient(90deg, var(--na-cyan), var(--na-violet) 55%, var(--na-pink));
    box-shadow: 0 0 14px var(--na-violet), 0 0 28px rgba(255, 46, 147, 0.5);
    pointer-events: none;
}
.yt-topbar h1 {
    margin: 0;
    font-size: 26px;
    font-weight: 800;
    letter-spacing: -0.2px;
    background: linear-gradient(90deg, var(--na-cyan), var(--na-violet) 55%, var(--na-pink));
    -webkit-background-clip: text; background-clip: text;
    -webkit-text-fill-color: transparent; color: transparent;
    filter: drop-shadow(0 0 8px rgba(138, 92, 255, 0.6));
}

/* tabs */
.yt-tabs { display: flex; align-items: center; gap: 10px; }
.yt-tab-btn {
    background: var(--na-chip);
    color: var(--na-text);
    padding: 7px 18px;
    border-radius: 999px;
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;
    border: 1px solid var(--na-line);
    box-shadow: 0 0 12px -4px rgba(138, 92, 255, 0.6);
    transition: box-shadow .2s ease, border-color .2s ease, color .2s ease, transform .2s ease;
}
.yt-tab-btn:hover {
    background: var(--na-chip);
    color: var(--na-cyan-text);
    border-color: var(--na-cyan);
    box-shadow: 0 0 18px -2px rgba(255,42,50, 0.55);
}
.yt-tab-btn.active,
.yt-tab-btn.active:hover {
    background: linear-gradient(90deg, var(--na-violet), var(--na-pink));
    color: #fff;
    border-color: transparent;
    font-weight: 700;
    box-shadow: 0 0 20px rgba(255, 46, 147, 0.55), 0 0 44px -8px rgba(138, 92, 255, 0.7);
}
.yt-tab-btn:focus-visible { outline: 2px solid var(--na-cyan); outline-offset: 3px; }

/* settings sections are glowing cards */
.yt-section {
    position: relative;
    display: flex;
    gap: 52px;
    margin: 0 0 22px;
    padding: 28px 30px;
    background: var(--na-card);
    border: 1px solid var(--na-line);
    border-radius: 20px;
    box-shadow: 0 0 0 1px rgba(255,42,50, 0.10), 0 0 34px -6px rgba(138, 92, 255, 0.55), 0 0 70px -20px rgba(255,42,50, 0.45), inset 0 0 40px -24px rgba(255,42,50, 0.5);
    -webkit-backdrop-filter: blur(10px);
    backdrop-filter: blur(10px);
}
html[data-theme="light"] .yt-section {
    box-shadow: 0 0 0 1px rgba(255,42,50, 0.10), 0 8px 30px -10px rgba(124, 77, 255, 0.35);
}
.yt-section::before {                      /* glowing top edge */
    content: ""; position: absolute; left: 18px; right: 18px; top: -1px; height: 2px; border-radius: 2px;
    background: linear-gradient(90deg, var(--na-cyan), var(--na-violet) 55%, var(--na-pink));
    box-shadow: 0 0 14px var(--na-violet), 0 0 28px rgba(255, 46, 147, 0.5);
    pointer-events: none;
}
.yt-section-title {
    width: 240px;
    flex-shrink: 0;
    padding-top: 3px;
    font-size: 13px;
    font-weight: 700;
    line-height: 22px;
    letter-spacing: .12em;
    text-transform: uppercase;
    color: var(--na-cyan-text);
    text-shadow: var(--na-glow-text);
}
.yt-section-items { flex: 1; display: flex; flex-direction: column; gap: 28px; min-width: 0; }
.yt-row { display: flex; align-items: flex-start; gap: 20px; }

/* neon switches */
.yt-toggle {
    position: relative;
    width: 38px;
    height: 20px;
    flex-shrink: 0;
    margin-top: 2px;
    cursor: pointer;
    display: inline-block;
}
.yt-toggle input { position: absolute; opacity: 0; width: 0; height: 0; pointer-events: none; }
.yt-track {
    position: absolute;
    inset: 0;
    border-radius: 999px;
    background: var(--na-off);
    box-shadow: 0 0 0 1px var(--na-line), 0 0 10px -3px rgba(138, 92, 255, 0.5);
    transition: background .2s ease, box-shadow .2s ease;
}
.yt-track::after {
    content: "";
    position: absolute;
    top: 2px;
    left: 2px;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: #ffffff;
    transition: transform .2s ease, box-shadow .2s ease;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.4);
}
.yt-toggle input:checked + .yt-track {
    background: linear-gradient(90deg, var(--na-violet), var(--na-pink));
    box-shadow: 0 0 0 1px transparent, 0 0 14px rgba(255, 46, 147, 0.65), 0 0 26px -4px rgba(138, 92, 255, 0.8);
}
.yt-toggle input:checked + .yt-track::after {
    transform: translateX(18px);
    box-shadow: 0 0 8px rgba(255,42,50, 0.9);
}
.yt-toggle input:focus-visible + .yt-track { outline: 2px solid var(--na-cyan); outline-offset: 3px; }

/* text */
.yt-info { flex: 1; min-width: 0; }
.yt-title {
    display: block;
    font-size: 15px;
    font-weight: 600;
    color: var(--na-text);
    cursor: pointer;
    line-height: 20px;
    margin-bottom: 4px;
}
.yt-desc { font-size: 13px; line-height: 1.5; color: var(--na-muted); }
.yt-desc a { color: var(--na-cyan-text); text-decoration: none; text-shadow: var(--na-glow-text); }
.yt-desc a:hover { color: var(--na-pink); text-decoration: underline; text-shadow: 0 0 12px rgba(255, 46, 147, 0.8); }
html[data-theme="light"] .yt-desc a:hover { text-shadow: none; }

.yt-browser-row {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin: 6px 0 4px;
    font-size: 14px;
    font-weight: 700;
    color: var(--na-text);
}
.yt-browser-row svg { filter: drop-shadow(0 0 6px rgba(255,42,50, 0.55)); }

.yt-status-msg {
    min-height: 20px;
    font-size: 13px;
    color: var(--na-cyan-text);
    text-shadow: var(--na-glow-text);
    margin-top: 14px;
}

/* activity feed */
.yt-feed-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 18px;
}
.yt-feed-intro { margin: 0; color: var(--na-muted); font-size: 14px; }
.yt-readall {
    background: transparent;
    color: var(--na-text);
    border: 1px solid var(--na-cyan);
    padding: 6px 16px;
    border-radius: 999px;
    cursor: pointer;
    font-size: 13px;
    font-weight: 700;
    box-shadow: 0 0 14px -4px rgba(255,42,50, 0.6);
    transition: box-shadow .2s ease, background .2s ease, color .2s ease, transform .2s ease;
}
.yt-readall:hover {
    background: linear-gradient(90deg, var(--na-violet), var(--na-pink));
    border-color: transparent;
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 0 22px rgba(255, 46, 147, 0.6), 0 0 44px -8px rgba(138, 92, 255, 0.7);
}
.yt-readall:focus-visible { outline: 2px solid var(--na-cyan); outline-offset: 3px; }

.notif-feed-card {
    position: relative;
    background: var(--na-card);
    color: var(--na-text);
    border: 1px solid var(--na-line);
    border-radius: 20px;
    overflow: hidden;
    box-shadow: 0 0 0 1px rgba(255,42,50, 0.10), 0 0 34px -6px rgba(138, 92, 255, 0.55), 0 0 70px -20px rgba(255,42,50, 0.45), inset 0 0 40px -24px rgba(255,42,50, 0.5);
    -webkit-backdrop-filter: blur(10px);
    backdrop-filter: blur(10px);
}
html[data-theme="light"] .notif-feed-card {
    box-shadow: 0 0 0 1px rgba(255,42,50, 0.10), 0 8px 30px -10px rgba(124, 77, 255, 0.35);
}
.notif-feed-card::before {
    content: ""; position: absolute; left: 0; right: 0; top: 0; height: 2px; z-index: 1;
    background: linear-gradient(90deg, var(--na-cyan), var(--na-violet) 55%, var(--na-pink));
    box-shadow: 0 0 14px var(--na-violet), 0 0 28px rgba(255, 46, 147, 0.5);
    pointer-events: none;
}
.notif-feed-card .vs-n-list { max-height: none; background: transparent; }

/* Screenshot-matched notification activity feed */
html:not([data-theme="light"]) {
    --na-bg: #090708; --na-card: #10090a; --na-text: #f5f1f1; --na-muted: #b6aaac;
    --na-cyan: #ff343c; --na-cyan-text: #ff343c; --na-pink: #ff343c; --na-violet: #b80e16;
    --na-line: rgba(255, 42, 50, .36); --na-chip: #14090a; --na-glow-text: 0 0 10px rgba(255,42,50,.24);
}
html[data-theme="light"] {
    --na-bg: #f6f2f2; --na-card: #fff; --na-text: #261b1c; --na-muted: #766668;
    --na-cyan: #df1620; --na-cyan-text: #c41620; --na-pink: #f12d35; --na-violet: #a50d15;
    --na-line: rgba(194, 27, 35, .28); --na-chip: #fff; --na-glow-text: none;
}
html:not([data-theme="light"]) body {
    background:
        radial-gradient(820px 420px at 100% 0,rgba(255,26,26,.10),transparent 68%),
        radial-gradient(680px 420px at 0 100%,rgba(255,26,26,.055),transparent 70%),
        #090708 !important;
}
html[data-theme="light"] body { background:#f6f2f2 !important; }
.yt-container { max-width:1040px; }
.notif-hero {
    position:relative; isolation:isolate; display:flex; align-items:center; justify-content:space-between;
    gap:18px; min-height:104px; margin-bottom:16px; padding:10px 0;
}
.notif-hero::before {
    content:""; position:absolute; inset:-24px -20px 0; z-index:-1; pointer-events:none;
    background:
        linear-gradient(132deg,transparent 0 56%,rgba(255,26,30,.11) 56% 64%,transparent 64% 69%,rgba(255,26,30,.08) 69% 76%,transparent 76%),
        linear-gradient(90deg,rgba(255,26,26,.08),transparent 50%);
}
.notif-hero-copy { display:flex; align-items:center; gap:20px; min-width:0; }
.notif-hero-icon {
    width:82px; height:76px; flex:0 0 82px; display:grid; place-items:center;
    border:1px solid rgba(255,42,50,.46); border-radius:14px;
    background:linear-gradient(145deg,#321014,#17090b);
    color:#ff343c; font-size:2.6rem; box-shadow:0 0 22px rgba(255,26,26,.20);
}
.notif-hero-copy h1 {
    margin:0; color:#f8f4f4; font-size:38px; line-height:1.15; font-weight:800; letter-spacing:-.03em;
    background:none; filter:none; -webkit-text-fill-color:currentColor;
}
.notif-hero-copy h1 span { color:#ff343c; }
.notif-hero-copy p { margin:5px 0 0; color:#d0c6c8; font-size:16px; }
.notif-hero-actions { display:flex; align-items:center; justify-content:flex-end; gap:10px; }
.notif-settings-link, .notif-clear-all {
    min-height:42px; display:inline-flex; align-items:center; justify-content:center; gap:8px;
    border:1px solid #ff2a32; border-radius:9px; background:#10090a; color:#fff;
    text-decoration:none; font-size:14px; font-weight:650; transition:background .16s,box-shadow .16s;
}
.notif-settings-link { width:42px; color:#f4eeee; }
.notif-clear-all { padding:0 16px; cursor:pointer; }
.notif-mark-all-form { margin:0; }
.notif-mark-all {
    min-height:42px; display:inline-flex; align-items:center; justify-content:center; gap:8px;
    padding:0 13px; border:1px solid rgba(255,42,50,.48); border-radius:9px;
    background:transparent; color:#ff8589; font:inherit; font-size:13px; font-weight:600; cursor:pointer;
}
.notif-mark-all:hover { background:rgba(255,42,50,.12); color:#fff; }
.notif-settings-link:hover, .notif-clear-all:hover {
    background:linear-gradient(135deg,#e81720,#a90d15); color:#fff;
    box-shadow:0 0 16px rgba(255,26,26,.25);
}
.notif-clear-all:disabled { opacity:.55; cursor:wait; }
.notif-clear-status { position:absolute; right:0; top:calc(100% + 2px); color:#ff7378; font-size:12px; }

.notif-feed-card {
    overflow:hidden; padding:10px 8px 0; border:1px solid rgba(255,42,50,.38);
    border-radius:14px; background:linear-gradient(145deg,#12090a,#0c0809);
    box-shadow:0 14px 36px rgba(0,0,0,.28),0 0 20px -12px rgba(255,26,26,.44);
    -webkit-backdrop-filter:none; backdrop-filter:none;
}
.notif-feed-card::before { display:none; }
.notif-feed-list { display:grid; gap:8px; }
.notif-row {
    position:relative; display:grid !important; grid-template-columns:58px minmax(0,1fr) 10px 96px 116px;
    align-items:center; gap:12px; min-height:76px; padding:8px 14px;
    border:1px solid rgba(255,255,255,.07); border-left:5px solid var(--notif-accent,#ff343c);
    border-radius:10px; background:linear-gradient(110deg,rgba(39,18,19,.78),rgba(17,11,12,.98));
    color:#f4eeee; transition:background .16s,border-color .16s;
}
.notif-row:hover { background:linear-gradient(110deg,rgba(54,22,24,.92),rgba(19,12,13,.98)); border-color:rgba(255,42,50,.26); }
.notif-row.unread { background:linear-gradient(110deg,rgba(49,19,21,.90),rgba(17,11,12,.98)); }
.notif-link { grid-column:1 / 3; min-width:0; display:flex; align-items:center; gap:12px; color:inherit; text-decoration:none; }
.notif-link:hover { color:inherit; }
.notif-link:focus-visible { outline:2px solid #ff343c; outline-offset:3px; border-radius:8px; }
.notif-type-icon {
    width:56px; height:56px; display:grid; place-items:center; border-radius:50%;
    background:rgba(255,255,255,.07); color:var(--notif-accent);
    font-size:2rem; box-shadow:0 0 18px rgba(255,42,50,.12);
}
@supports (background:color-mix(in srgb,red,black)) {
    .notif-type-icon { background:color-mix(in srgb,var(--notif-accent) 24%,#10090a); box-shadow:0 0 18px color-mix(in srgb,var(--notif-accent) 24%,transparent); }
}
.notif-type-user { --notif-accent:#ff3038; }
.notif-type-membership { --notif-accent:#ffb000; }
.notif-type-payment { --notif-accent:#258bff; }
.notif-type-security { --notif-accent:#ff3038; }
.notif-type-content { --notif-accent:#b027ff; }
.notif-type-system { --notif-accent:#28d66f; }
.notif-type-default { --notif-accent:#ff343c; }
.notif-copy { min-width:0; display:flex; flex-direction:column; gap:4px; }
.notif-copy strong { overflow:hidden; color:#f7f3f3; font-size:16px; line-height:1.25; font-weight:750; text-overflow:ellipsis; white-space:nowrap; }
.notif-copy > span { overflow:hidden; color:#cfc5c7; font-size:14px; line-height:1.3; text-overflow:ellipsis; white-space:nowrap; }
.notif-time { color:#e4dcdd; font-size:13px; white-space:nowrap; }
.notif-unread-dot { width:10px; height:10px; border-radius:50%; background:#ff242e; box-shadow:0 0 10px rgba(255,26,26,.35); }
.notif-unread-dot.is-read { opacity:.55; }
.notif-mark-read {
    min-height:40px; display:inline-flex; align-items:center; justify-content:center; gap:7px;
    padding:0 11px; border:1px solid #ff2a32; border-radius:9px; background:transparent;
    color:#ff343c; font:inherit; font-size:13px; font-weight:650; white-space:nowrap; cursor:pointer;
}
.notif-mark-read:hover { background:rgba(255,42,50,.14); box-shadow:0 0 12px rgba(255,26,26,.18); }
.notif-mark-read.is-read, .notif-mark-read:disabled {
    border-color:#777173; background:rgba(120,112,114,.08); color:#b9b1b2; cursor:default; box-shadow:none;
}
.notif-more { position:absolute; right:130px; top:50%; z-index:4; margin:0; opacity:0; transform:translateY(-50%); transition:opacity .15s; }
.notif-row:hover .notif-more, .notif-more:focus-visible { opacity:1; }
.notif-more-menu { top:calc(100% - 8px); right:124px; }
.notif-feed-footer {
    min-height:64px; display:flex; align-items:center; justify-content:space-between; gap:14px;
    padding:12px 6px; color:#e6dfe0; font-size:14px;
}
.notif-pager { display:flex; align-items:center; gap:7px; }
.notif-pager a, .notif-pager span {
    min-width:36px; height:36px; display:grid; place-items:center; padding:0 8px;
    border:1px solid rgba(255,42,50,.26); border-radius:8px; background:#140b0c;
    color:#f4eeee; font-size:14px; font-weight:650; text-decoration:none;
}
.notif-pager a:hover { border-color:#ff343c; color:#fff; }
.notif-pager .is-current { border-color:#ff343c; background:linear-gradient(135deg,#ff343c,#bd0e17); color:#fff; box-shadow:0 0 12px rgba(255,26,26,.25); }
.notif-pager .notif-pager-gap { min-width:20px; border-color:transparent; background:transparent; }
.notif-empty { min-height:220px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:8px; color:#b6aaac; text-align:center; }
.notif-empty > i { color:#ff343c; font-size:2.4rem; }
.notif-empty strong { color:#f4eeee; font-size:17px; }

html[data-theme="light"] .notif-hero-copy h1 { color:#251b1c; }
html[data-theme="light"] .notif-hero-copy p { color:#62585a; }
html[data-theme="light"] .notif-hero-icon { background:linear-gradient(145deg,#fff,#fff0f0); }
html[data-theme="light"] .notif-settings-link, html[data-theme="light"] .notif-clear-all { background:#fff; color:#b41620; }
html[data-theme="light"] .notif-mark-all { color:#b41620; }
html[data-theme="light"] .notif-feed-card { border-color:rgba(194,27,35,.30); background:#fff; }
html[data-theme="light"] .notif-row, html[data-theme="light"] .notif-row.unread { background:#fff; border-color:rgba(70,30,32,.10); border-left-color:var(--notif-accent,#df1620); color:#261b1c; }
html[data-theme="light"] .notif-row:hover { background:#fff7f7; border-color:rgba(194,27,35,.26); }
html[data-theme="light"] .notif-type-icon { background:rgba(194,27,35,.08); }
@supports (background:color-mix(in srgb,red,black)) {
    html[data-theme="light"] .notif-type-icon { background:color-mix(in srgb,var(--notif-accent) 12%,#fff); }
}
html[data-theme="light"] .notif-copy strong { color:#261b1c; }
html[data-theme="light"] .notif-copy > span, html[data-theme="light"] .notif-time { color:#5f5557; }
html[data-theme="light"] .notif-feed-footer { color:#403638; }
html[data-theme="light"] .notif-pager a, html[data-theme="light"] .notif-pager span { background:#fff; color:#342729; }
html[data-theme="light"] .notif-pager .is-current { background:linear-gradient(135deg,#ff343c,#bd0e17); color:#fff; }
html[data-theme="light"] .notif-empty { color:#766668; }
html[data-theme="light"] .notif-empty strong { color:#261b1c; }

/* row accent colours (left border matches the type) */
.notif-row-user, .notif-row-security { --notif-accent:#ff3038; }
.notif-row-membership { --notif-accent:#ffb000; }
.notif-row-payment { --notif-accent:#258bff; }
.notif-row-content { --notif-accent:#b027ff; }
.notif-row-system { --notif-accent:#c026d3; }
.notif-row-default { --notif-accent:#ff343c; }
.notif-unread-dot { justify-self:end; }

/* icon styles from the mockup */
html .notif-type-icon.notif-type-user { background:#d71d27; color:#fff; box-shadow:0 0 18px rgba(255,42,50,.4); }
html .notif-type-icon.notif-type-payment { background:#1668e3; color:#fff; box-shadow:0 0 18px rgba(37,139,255,.4); }
html .notif-type-icon.notif-type-membership,
html .notif-type-icon.notif-type-security { background:transparent; box-shadow:none; }
html .notif-type-icon.notif-type-content { background:linear-gradient(135deg,#8a45ff,#5a2fd8); color:#fff; border-radius:16px; box-shadow:0 0 18px rgba(138,69,255,.4); }
html .notif-type-icon.notif-type-system { background:rgba(34,229,138,.1); color:#22d66f; box-shadow:none; }

::selection { background: rgba(255, 46, 147, 0.45); color: #fff; }

@media (max-width: 768px) {
    .yt-section { flex-direction: column; gap: 16px; padding: 22px 20px; }
    .yt-section-title { width: 100%; }
    .yt-section-items { gap: 22px; }
    .notif-hero { align-items:flex-start; flex-wrap:wrap; padding:10px 0 18px; }
    .notif-hero-icon { width:58px; height:58px; flex-basis:58px; font-size:1.8rem; }
    .notif-hero-copy { gap:12px; }
    .notif-hero-copy h1 { font-size:30px; }
    .notif-hero-copy p { font-size:13px; }
    .notif-hero-actions { width:100%; justify-content:flex-end; }
    .notif-row { grid-template-columns:48px minmax(0,1fr) 42px; gap:10px; padding:9px; }
    .notif-link { grid-column:1 / 3; }
    .notif-type-icon { width:44px; height:44px; font-size:1.55rem; }
    .notif-time { grid-column:2; grid-row:2; }
    .notif-unread-dot { display:none; }
    .notif-mark-read { grid-column:3; grid-row:2; justify-self:end; min-height:30px; padding:0 5px; font-size:11px; }
    .notif-more { position:static; grid-column:3; grid-row:1; justify-self:end; width:30px; height:26px; margin:0; opacity:1; transform:none; }
    .notif-more-menu { top:calc(100% - 8px); right:8px; }
    .notif-feed-footer { align-items:flex-start; flex-direction:column; }
    .notif-pager { align-self:flex-end; max-width:100%; flex-wrap:wrap; }
}

@media (prefers-reduced-motion: reduce) {
    .yt-tab-btn, .yt-track, .yt-track::after, .yt-readall { transition: none !important; }
    .yt-readall:hover { transform: none; }
}
CSS;

if ($useAdminShell) {
    $css .= <<<'ADMIN_CSS'
.admin-content.notif-admin-content { padding:0!important; min-height:calc(100vh - 110px); }
.notif-admin-content .yt-container { width:100%; max-width:none; margin:0; padding:28px 12px 28px; }
.notif-admin-content .notif-hero { min-height:110px; margin-bottom:32px; padding:0 18px 0 20px; }
.notif-admin-content .notif-hero-copy { gap:40px; }
.notif-admin-content .notif-hero-icon {
    width:122px; height:110px; flex-basis:122px; border-radius:20px; font-size:3.5rem;
    background:linear-gradient(145deg,#351012,#1b0809);
}
.notif-admin-content .notif-hero-copy h1 { font-size:50px; line-height:1.08; }
.notif-admin-content .notif-hero-copy p { margin-top:8px; font-size:20px; }
.notif-admin-content .notif-hero-actions { gap:16px; }
.notif-admin-content .notif-settings-link { width:42px; min-height:46px; border-color:rgba(255,42,50,.55); background:transparent; }
.notif-admin-content .notif-mark-all { min-height:46px; padding:0 10px; border-color:rgba(255,42,50,.4); font-size:14px; }
.notif-admin-content .notif-clear-all { min-height:56px; padding:0 22px; border-radius:12px; font-size:18px; }
html:not([data-theme="light"]) .admin-shell .notif-admin-content {
    background:radial-gradient(850px 360px at 100% 0,rgba(255,26,32,.09),transparent 58%),#090909!important;
}
html:not([data-theme="light"]) .admin-shell .notif-admin-content .notif-feed-card {
    padding:0 10px; border-radius:14px; background:#090708!important;
    border-color:rgba(255,42,50,.46)!important; box-shadow:0 14px 36px rgba(0,0,0,.32),0 0 24px -14px rgba(255,26,26,.5)!important;
}
html[data-theme="light"] .admin-shell .notif-admin-content .notif-feed-card {
    padding:0 10px; border-radius:14px; background:#fff!important;
    border-color:rgba(194,27,35,.30)!important; box-shadow:0 8px 26px rgba(45,15,15,.07)!important;
}
.notif-admin-content .notif-feed-list { gap:11px; }
.notif-admin-content .notif-row {
    grid-template-columns:80px minmax(0,1fr) 14px 120px 154px; gap:18px;
    min-height:94px; padding:7px 22px 7px 32px; border-radius:11px;
    border-color:rgba(255,255,255,.09); border-left-width:8px;
    background:linear-gradient(110deg,rgba(35,17,18,.84),rgba(14,10,11,.99));
}
.notif-admin-content .notif-row.unread { background:linear-gradient(110deg,rgba(45,17,19,.94),rgba(14,10,11,.99)); }
.notif-admin-content .notif-link { gap:34px; }
.notif-admin-content .notif-type-icon { width:80px; height:80px; font-size:3rem; }
.notif-admin-content .notif-copy { gap:5px; }
.notif-admin-content .notif-copy strong { font-size:22px; }
.notif-admin-content .notif-copy > span { font-size:18px; line-height:1.35; }
.notif-admin-content .notif-time { font-size:17px; }
.notif-admin-content .notif-unread-dot { width:14px; height:14px; }
.notif-admin-content .notif-mark-read { min-height:52px; padding:0 14px; border-radius:12px; font-size:16px; }
.notif-admin-content .notif-feed-footer { min-height:88px; padding:15px 8px 16px; font-size:19px; }
.notif-admin-content .notif-pager { gap:10px; }
.notif-admin-content .notif-pager a, .notif-admin-content .notif-pager span { min-width:49px; height:49px; font-size:19px; }
.notif-admin-content .notif-pager .notif-pager-gap { min-width:24px; }
html[data-theme="light"] .notif-admin-content .notif-row,
html[data-theme="light"] .notif-admin-content .notif-row.unread { background:#fff; }
@media (max-width:900px) {
    .notif-admin-content .yt-container { padding:22px 12px 24px; }
    .notif-admin-content .notif-hero-copy { gap:20px; }
    .notif-admin-content .notif-hero-icon { width:92px; height:82px; flex-basis:92px; font-size:2.8rem; }
    .notif-admin-content .notif-hero-copy h1 { font-size:40px; }
    .notif-admin-content .notif-row { grid-template-columns:64px minmax(0,1fr) 12px 100px 130px; gap:12px; padding-left:20px; }
    .notif-admin-content .notif-link { gap:18px; }
    .notif-admin-content .notif-type-icon { width:64px; height:64px; font-size:2.5rem; }
    .notif-admin-content .notif-copy strong { font-size:18px; }
    .notif-admin-content .notif-copy > span { font-size:15px; }
    .notif-admin-content .notif-mark-read { min-height:44px; font-size:14px; }
}
@media (max-width:768px) {
    .notif-admin-content .notif-hero { margin-bottom:18px; }
    .notif-admin-content .notif-hero-copy { gap:12px; }
    .notif-admin-content .notif-hero-icon { width:58px; height:58px; flex-basis:58px; font-size:1.8rem; }
    .notif-admin-content .notif-hero-copy h1 { font-size:30px; }
    .notif-admin-content .notif-hero-copy p { font-size:13px; }
    .notif-admin-content .notif-row { grid-template-columns:48px minmax(0,1fr) 42px; gap:10px; padding:9px; }
    .notif-admin-content .notif-link { grid-column:1 / 3; gap:10px; }
    .notif-admin-content .notif-type-icon { width:44px; height:44px; font-size:1.55rem; }
    .notif-admin-content .notif-copy strong { font-size:15px; }
    .notif-admin-content .notif-copy > span { font-size:13px; }
    .notif-admin-content .notif-time { font-size:12px; }
    .notif-admin-content .notif-feed-footer { font-size:14px; }
    .notif-admin-content .notif-pager a, .notif-admin-content .notif-pager span { min-width:34px; height:34px; font-size:14px; }
}
ADMIN_CSS;
}

$js = <<<'JS'
(function () {
    var form = document.getElementById('ytSettingsForm');
    var status = document.getElementById('ytStatus');
    if (!form) return;

    function detectBrowser() {
        var ua = navigator.userAgent;
        if (ua.indexOf('Edg/') !== -1) return 'Microsoft Edge';
        if (ua.indexOf('Brave') !== -1 || (navigator.brave && navigator.brave.isBrave)) return 'Brave';
        if (ua.indexOf('Firefox/') !== -1) return 'Firefox';
        if (ua.indexOf('OPR/') !== -1 || ua.indexOf('Opera/') !== -1) return 'Opera';
        if (ua.indexOf('Chrome/') !== -1) return 'Chrome';
        if (ua.indexOf('Safari/') !== -1) return 'Safari';
        return 'Browser';
    }

    var bLabel = document.getElementById('ytBrowserLabel');
    if (bLabel) bLabel.textContent = detectBrowser();

    var deskToggle = document.getElementById('n_desktop_notifs');
    if (deskToggle && 'Notification' in window) {
        deskToggle.addEventListener('change', function () {
            if (this.checked) {
                if (Notification.permission === 'default') {
                    Notification.requestPermission().then(function (perm) {
                        if (perm === 'granted') {
                            try {
                                new Notification('VibeStream', {
                                    body: 'Notifications in this browser are now enabled.',
                                    icon: 'branding-icon.php'
                                });
                            } catch (e) {}
                        } else if (perm === 'denied') {
                            deskToggle.checked = false;
                            saveSettings();
                            if (status) status.textContent = 'Notifications were blocked in your browser settings.';
                        }
                    });
                } else if (Notification.permission === 'denied') {
                    this.checked = false;
                    saveSettings();
                    alert('Notifications are blocked in your browser settings. Please allow notifications in your browser URL bar.');
                }
            }
        });
    }

    function saveSettings() {
        if (status) status.textContent = 'Saving...';
        fetch(form.getAttribute('data-settings-url') || 'notifications.php', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: new FormData(form),
            credentials: 'same-origin'
        })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (status) {
                status.textContent = d.ok ? 'Saved' : (d.error || 'Could not save.');
                if (d.ok) {
                    setTimeout(function () { if (status.textContent === 'Saved') status.textContent = ''; }, 2000);
                }
            }
        })
        .catch(function () {
            if (status) status.textContent = 'Could not save. Check your connection.';
        });
    }

    form.addEventListener('submit', function (e) { e.preventDefault(); });
    form.addEventListener('change', saveSettings);
})();

(function () {
    var clearButton = document.getElementById('notifClearAll');
    var clearStatus = document.getElementById('notifClearStatus');
    if (clearButton) {
        clearButton.addEventListener('click', function () {
            if (!window.confirm('Clear all notifications? This cannot be undone.')) return;
            clearButton.disabled = true;
            if (clearStatus) clearStatus.textContent = 'Clearing notifications...';
            var body = new URLSearchParams({
                action: 'clear',
                csrf: clearButton.getAttribute('data-csrf') || ''
            });
            fetch(clearButton.getAttribute('data-api') || 'notifications-api.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body
            }).then(function (response) {
                return response.json();
            }).then(function (result) {
                if (!result || !result.success) {
                    throw new Error(result && result.error ? result.error : 'Could not clear notifications.');
                }
                window.location.href = clearButton.getAttribute('data-page-url') || 'notifications.php?tab=feed';
            }).catch(function (error) {
                if (clearStatus) clearStatus.textContent = error.message || 'Could not clear notifications. Try again.';
                clearButton.disabled = false;
            });
        });
    }

    document.addEventListener('click', function (event) {
        var more = event.target.closest && event.target.closest('[data-vs-n-more]');
        if (more) {
            var menu = more.parentNode.querySelector('.vs-n-menu');
            var showMenu = menu && menu.hidden;
            document.querySelectorAll('.vs-n-menu').forEach(function (item) {
                item.hidden = true;
            });
            if (menu) menu.hidden = !showMenu;
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (!event.target.closest || !event.target.closest('.vs-n-menu')) {
            document.querySelectorAll('.vs-n-menu').forEach(function (item) {
                item.hidden = true;
            });
        }

        var link = event.target.closest && event.target.closest('.notif-link');
        var page = document.querySelector('.yt-container[data-admin-shell="1"]');
        if (link && page) {
            var linkedRow = link.closest('.notif-row');
            if (linkedRow && linkedRow.classList.contains('unread')) {
                var linkBody = new URLSearchParams({
                    action: 'read',
                    id: linkedRow.getAttribute('data-id') || '',
                    csrf: linkedRow.getAttribute('data-csrf') || ''
                });
                fetch(linkedRow.getAttribute('data-api') || 'notifications-api.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    keepalive: true,
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: linkBody
                }).catch(function () {});
            }
        }

        var button = event.target.closest && event.target.closest('[data-notif-action]');
        if (!button) return;
        event.preventDefault();
        event.stopImmediatePropagation();

        var row = button.closest('.notif-row');
        var action = button.getAttribute('data-notif-action');
        var status = document.getElementById('notifClearStatus');
        if (!row) {
            if (status) status.textContent = 'Notifications are unavailable. Refresh the page and try again.';
            return;
        }

        button.disabled = true;
        if (status) status.textContent = '';
        var body = new URLSearchParams({
            action: action,
            id: row.getAttribute('data-id') || '',
            csrf: row.getAttribute('data-csrf') || ''
        });
        fetch(row.getAttribute('data-api') || 'notifications-api.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body
        }).then(function (response) {
            return response.json();
        }).then(function (result) {
            if (!result || !result.success) {
                throw new Error(result && result.error ? result.error : 'Could not update this notification.');
            }
            if (action === 'delete') {
                window.location.reload();
                return;
            }
            row.classList.remove('unread');
            var dot = row.querySelector('.notif-unread-dot');
            if (dot) dot.classList.add('is-read');
            button.classList.add('is-read');
            button.innerHTML = '<i class="bi bi-check-lg" aria-hidden="true"></i> Read';
            button.disabled = true;
            document.querySelectorAll('[data-vs-badge]').forEach(function (badge) {
                if (result.unread > 0) {
                    badge.textContent = result.unread > 99 ? '99+' : String(result.unread);
                    badge.hidden = false;
                } else {
                    badge.hidden = true;
                }
            });
        }).catch(function (error) {
            button.disabled = false;
            if (status) status.textContent = error.message || 'Could not update this notification. Try again.';
        });
    }, true);
})();
JS;

if ($useAdminShell) {
    $GLOBALS['vsAdminDocumentBase'] = 'adminpanel/';
    require_once __DIR__ . '/adminpanel/header.php';
    echo '<style>' . $css . '</style>';
} else {
    vs_page_start('Notifications', 'notifications', $css);
}
?>
<?php if ($useAdminShell): ?>
<main class="admin-content p-3 p-lg-4 notif-admin-content">
<?php endif; ?>
<div class="yt-container" data-admin-shell="<?= $useAdminShell ? '1' : '0' ?>">
    <?php if ($activeTab === 'feed'): ?>
        <header class="notif-hero">
            <div class="notif-hero-copy">
                <span class="notif-hero-icon" aria-hidden="true"><i class="bi bi-bell-fill"></i></span>
                <div>
                    <h1>Noti<span>fications</span></h1>
                    <p>View and manage system notifications</p>
                </div>
            </div>
            <div class="notif-hero-actions">
                <?php if (!$useAdminShell): ?>
                    <a class="notif-settings-link" href="<?= $e($notificationPageUrl) ?>?tab=settings" aria-label="Notification settings" title="Notification settings"><i class="bi bi-gear-fill" aria-hidden="true"></i></a>
                <?php endif; ?>
                <?php if ($unreadCount > 0 && !$useAdminShell): ?>
                    <form method="post" action="<?= $e($notificationPageUrl) ?>" class="notif-mark-all-form">
                        <input type="hidden" name="action" value="read_all">
                        <button class="notif-mark-all" type="submit"><i class="bi bi-check2-all" aria-hidden="true"></i> Mark all read</button>
                    </form>
                <?php endif; ?>
                <?php if ($totalNotifications > 0): ?>
                    <button class="notif-clear-all" type="button" id="notifClearAll" data-api="<?= $e($notificationApiUrl) ?>" data-page-url="<?= $e($notificationPageUrl) ?>?tab=feed" data-csrf="<?= $e($_SESSION['csrf'] ?? '') ?>"><i class="bi bi-trash3-fill" aria-hidden="true"></i> Clear All</button>
                <?php endif; ?>
                <span class="notif-clear-status" id="notifClearStatus" role="status" aria-live="polite"></span>
            </div>
        </header>
    <?php else: ?>
        <div class="yt-topbar">
            <h1>Notifications</h1>
            <div class="yt-tabs">
                <a href="<?= $e($notificationPageUrl) ?>?tab=settings" class="yt-tab-btn active">Settings</a>
                <a href="<?= $e($notificationPageUrl) ?>?tab=feed" class="yt-tab-btn">Activity Feed <?= $unreadCount > 0 ? '(' . (int)$unreadCount . ')' : '' ?></a>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($activeTab === 'feed'): ?>
        <div class="notif-feed-card">
            <div class="notif-feed-list" id="notifFeedList">
                <?php if ($notificationLoadError !== ''): ?>
                    <div class="notif-empty" role="alert"><?= $e($notificationLoadError) ?></div>
                <?php elseif (!$items): ?>
                    <div class="notif-empty">
                        <i class="bi bi-bell-slash" aria-hidden="true"></i>
                        <strong>Your notifications live here</strong>
                        <span>Nothing new right now.</span>
                    </div>
                <?php else:
                    $notifMeta = [
                        'video' => ['New Content Uploaded', 'bi-play-fill', 'content'],
                        'short' => ['New Content Uploaded', 'bi-play-fill', 'content'],
                        'content_uploaded' => ['New Content Uploaded', 'bi-play-fill', 'content'],
                        'upload' => ['New Content Uploaded', 'bi-play-fill', 'content'],
                        'subscriber' => ['New User Registered', 'bi-person-plus-fill', 'user'],
                        'new_user' => ['New User Registered', 'bi-person-plus-fill', 'user'],
                        'user_registered' => ['New User Registered', 'bi-person-plus-fill', 'user'],
                        'comment' => ['New Comment', 'bi-chat-left-text-fill', 'user'],
                        'reply' => ['New Reply', 'bi-reply-fill', 'user'],
                        'mention' => ['You Were Mentioned', 'bi-at', 'user'],
                        'like' => ['New Like', 'bi-heart-fill', 'payment'],
                        'comment_like' => ['Comment Liked', 'bi-heart-fill', 'payment'],
                        'heart' => ['Comment Liked', 'bi-heart-fill', 'payment'],
                        'premium' => ['New Membership Purchase', 'bi-crown-fill', 'membership'],
                        'membership_purchase' => ['New Membership Purchase', 'bi-crown-fill', 'membership'],
                        'premium_purchase' => ['New Membership Purchase', 'bi-crown-fill', 'membership'],
                        'payment' => ['Payment Received', 'bi-currency-dollar', 'payment'],
                        'payment_received' => ['Payment Received', 'bi-currency-dollar', 'payment'],
                        'admin_login_failed' => ['Failed Login Attempt', 'bi-exclamation-triangle-fill', 'security'],
                        'failed_login' => ['Failed Login Attempt', 'bi-exclamation-triangle-fill', 'security'],
                        'system' => ['System Update', 'bi-gear-fill', 'system'],
                        'system_update' => ['System Update', 'bi-gear-fill', 'system'],
                        'message' => ['New Message', 'bi-envelope-fill', 'system'],
                    ];
                    foreach ($items as $item):
                        $notifType = strtolower((string)($item['type'] ?? ''));
                        $meta = $notifMeta[$notifType] ?? ['New Notification', 'bi-bell-fill', 'default'];
                        $isRead = (int)($item['is_read'] ?? 0) === 1;
                        $notifMessage = trim((string)($item['message'] ?? ''));
                        $notifLink = trim((string)($item['link'] ?? ''));
                        if ($notifMessage === '') {
                            $notifMessage = trim((string)($item['title'] ?? '')) ?: 'You have a new notification.';
                        }
                        if ($notifLink === '') {
                            $notifLink = 'notifications.php';
                        }
                        $notifTime = vs_notification_time_ago((string)($item['created_at'] ?? ''));
                        $notifTime = preg_replace('/^(\d+) minutes? ago$/', '$1 min ago', $notifTime);
                ?>
                    <article class="vs-n-item notif-row notif-row-<?= $e($meta[2]) ?><?= $isRead ? '' : ' unread' ?>" data-id="<?= (int)$item['id'] ?>" data-type="<?= $e($notifType) ?>" data-api="<?= $e($notificationApiUrl) ?>" data-csrf="<?= $e($_SESSION['csrf'] ?? '') ?>">
                        <a class="vs-n-link notif-link" href="<?= $e($useAdminShell && !preg_match('~^(?:[a-z][a-z0-9+.-]*:|/|\.\./|#)~i', $notifLink) ? '../' . $notifLink : $notifLink) ?>">
                            <span class="notif-type-icon notif-type-<?= $e($meta[2]) ?>" aria-hidden="true"><i class="bi <?= $e($meta[1]) ?>"></i></span>
                            <span class="notif-copy">
                                <strong><?= $e($meta[0]) ?></strong>
                                <span><?= $e($notifMessage) ?></span>
                            </span>
                        </a>
                        <span class="notif-unread-dot<?= $isRead ? ' is-read' : '' ?>" aria-label="<?= $isRead ? 'Read' : 'Unread' ?>"></span>
                        <span class="notif-time"><?= $e($notifTime) ?></span>
                        <?php if ($isRead): ?>
                            <button type="button" class="notif-mark-read is-read" disabled><i class="bi bi-check-lg" aria-hidden="true"></i> Read</button>
                        <?php else: ?>
                            <button type="button" class="notif-mark-read" data-notif-action="read"><i class="bi bi-check-lg" aria-hidden="true"></i> Mark Read</button>
                        <?php endif; ?>
                        <button type="button" class="vs-n-more notif-more" data-vs-n-more aria-label="More options" aria-haspopup="true">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="12" cy="19" r="1.8"/></svg>
                        </button>
                        <div class="vs-n-menu notif-more-menu" hidden><button type="button" data-notif-action="delete">Remove this notification</button></div>
                    </article>
                <?php endforeach; endif; ?>
            </div>
            <?php if ($totalNotifications > 0 && $notificationLoadError === ''):
                $visiblePages = [];
                for ($pageNumber = 1; $pageNumber <= $notificationPages; $pageNumber++) {
                    if ($pageNumber <= 3 || $pageNumber === $notificationPages || abs($pageNumber - $notificationPage) <= 1) {
                        $visiblePages[] = $pageNumber;
                    }
                }
            ?>
                <footer class="notif-feed-footer">
                    <span>Showing <?= number_format(($notificationPage - 1) * $notificationsPerPage + 1) ?> to <?= number_format(min($notificationPage * $notificationsPerPage, $totalNotifications)) ?> of <?= number_format($totalNotifications) ?> notifications</span>
                    <?php if ($notificationPages > 1): ?>
                        <nav class="notif-pager" aria-label="Notification pages">
                            <?php if ($notificationPage > 1): ?><a href="<?= $e($notificationPageUrl) ?>?tab=feed&amp;page=<?= $notificationPage - 1 ?>" aria-label="Previous page"><i class="bi bi-chevron-left"></i></a><?php endif; ?>
                            <?php $previousPage = 0; foreach ($visiblePages as $pageNumber):
                                if ($previousPage && $pageNumber - $previousPage > 1): ?><span class="notif-pager-gap">...</span><?php endif;
                                $previousPage = $pageNumber;
                                if ($pageNumber === $notificationPage): ?><span class="is-current" aria-current="page"><?= $pageNumber ?></span>
                                <?php else: ?><a href="<?= $e($notificationPageUrl) ?>?tab=feed&amp;page=<?= $pageNumber ?>"><?= $pageNumber ?></a><?php endif;
                            endforeach; ?>
                            <?php if ($notificationPage < $notificationPages): ?><a href="<?= $e($notificationPageUrl) ?>?tab=feed&amp;page=<?= $notificationPage + 1 ?>" aria-label="Next page"><i class="bi bi-chevron-right"></i></a><?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </footer>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <!-- Settings Tab -->
        <form id="ytSettingsForm" method="post" action="<?= $e($notificationPageUrl) ?>" data-settings-url="<?= $e($notificationPageUrl) ?>">
            <input type="hidden" name="csrf" value="<?php echo $e($csrf); ?>">

            <!-- Desktop notifications section -->
            <section class="yt-section">
                <div class="yt-section-title">Desktop notifications</div>
                <div class="yt-section-items">
                    <div class="yt-row">
                        <label class="yt-toggle" for="n_desktop_notifs" aria-label="Get notifications in this browser">
                            <input type="checkbox" id="n_desktop_notifs" name="n_desktop_notifs" value="1"<?php echo !empty($prefs['desktop_notifs']) ? ' checked' : ''; ?>>
                            <span class="yt-track"></span>
                        </label>
                        <div class="yt-info">
                            <label class="yt-title" for="n_desktop_notifs">Get notifications in this browser</label>
                            <div class="yt-browser-row">
                                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10" fill="#EA4335"/>
                                    <path d="M12 2a10 10 0 0 1 8.66 5H12a5 5 0 0 0-4.33 2.5L4.72 4.41A9.96 9.96 0 0 1 12 2z" fill="#EA4335"/>
                                    <path d="M22 12a10 10 0 0 1-5 8.66L14.05 15.6A5 5 0 0 0 17 12h-5V7h8.66A9.96 9.96 0 0 1 22 12z" fill="#FBBC05"/>
                                    <path d="M12 22a10 10 0 0 1-8.66-5l2.95-5.1A5 5 0 0 0 12 17v-5l4.33 7.5A9.96 9.96 0 0 1 12 22z" fill="#34A853"/>
                                    <circle cx="12" cy="12" r="5" fill="#ffffff"/>
                                    <circle cx="12" cy="12" r="3.8" fill="#4285F4"/>
                                </svg>
                                <span id="ytBrowserLabel">Chrome</span>
                            </div>
                            <div class="yt-desc">Receive notifications on your computer, even if you're not watching VibeStream</div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Your preferences section -->
            <section class="yt-section">
                <div class="yt-section-title">Your preferences</div>
                <div class="yt-section-items">
                    <?php foreach ($prefRows as [$key, $title, $desc, $isHtml]): ?>
                        <div class="yt-row">
                            <label class="yt-toggle" for="n_<?php echo $e($key); ?>" aria-label="<?php echo $e($title); ?>">
                                <input type="checkbox" id="n_<?php echo $e($key); ?>" name="n_<?php echo $e($key); ?>" value="1"<?php echo !empty($prefs[$key]) ? ' checked' : ''; ?>>
                                <span class="yt-track"></span>
                            </label>
                            <div class="yt-info">
                                <label class="yt-title" for="n_<?php echo $e($key); ?>"><?php echo $e($title); ?></label>
                                <div class="yt-desc"><?php echo $isHtml ? $desc : $e($desc); ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        </form>

        <div class="yt-status-msg" id="ytStatus" role="status" aria-live="polite"></div>
    <?php endif; ?>
</div>
<?php if ($useAdminShell): ?>
</main>
<script src="./assets/js/bootstrap.bundle.min.js"></script>
<script src="./assets/js/main.js"></script>
<script><?= $js ?></script>
</div>
</div>
</body>
</html>
<?php else: ?>
<?php vs_page_end($js); ?>
<?php endif; ?>