<?php
/**
 * Makes "Sign out other devices" (Manage Profile page) work.
 *
 * Add ONE line to admin-bootstrap.php, after session_start() and after $pdo is created:
 *
 *     require_once __DIR__ . '/session-guard.php';
 *
 * Set $vsLoginUrl before that line if your admin login page is not login.php.
 */
if (session_status() === PHP_SESSION_ACTIVE && isset($pdo) && $pdo instanceof PDO && !defined('VS_SESSION_GUARD_DONE')) {
    define('VS_SESSION_GUARD_DONE', true);

    // every session gets a start stamp the first time it is seen
    if (!isset($_SESSION['vs_login_at'])) {
        $_SESSION['vs_login_at'] = time();
    }

    $vsWhereCol = null;
    $vsWhereVal = null;
    $vsCols = (function_exists('vs_cols') && function_exists('vs_pick')) ? vs_cols($pdo, 'users') : null;
    if (!empty($_SESSION['AdminID'])) {
        $vsWhereCol = ($vsCols ? vs_pick($vsCols, ['id', 'user_id']) : null) ?: 'id';
        $vsWhereVal = $_SESSION['AdminID'];
    } elseif (!empty($_SESSION['username'])) {
        $vsWhereCol = ($vsCols ? vs_pick($vsCols, ['username', 'user_name', 'login', 'uname']) : null) ?: 'username';
        $vsWhereVal = $_SESSION['username'];
    }

    if ($vsWhereCol !== null) {
        try {
            $vsSt = $pdo->prepare('SELECT `session_reset_at` FROM `users` WHERE `' . str_replace('`', '', $vsWhereCol) . '` = ? LIMIT 1');
            $vsSt->execute([$vsWhereVal]);
            $vsReset = (int)$vsSt->fetchColumn();
            if ($vsReset > 0 && (int)$_SESSION['vs_login_at'] < $vsReset) {
                $_SESSION = [];
                session_destroy();
                header('Location: ' . ($vsLoginUrl ?? 'login.php'));
                exit;
            }
        } catch (Throwable $e) {
            // the column does not exist until the first "Sign out other devices": nothing to do
        }
    }
}
