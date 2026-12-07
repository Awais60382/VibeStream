<?php
/* JSON results for the admin top search bar: users, videos and shorts. Read-only. */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['AdminSession'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'results' => []]);
    exit;
}

require_once __DIR__ . '/admin-permissions.php';
$role = vs_admin_access_role(vs_admin_access_user_id());
require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/ui_helpers.php';

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$results = [];

if (mb_strlen($q) >= 2 && isset($pdo) && $pdo instanceof PDO) {
    // "!" is the escape character, so % and _ typed by the admin are searched literally
    $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';

    /* --- Users --- */
    if (vs_admin_route_allowed('Users.php', $role)) {
        try {
            $c = vs_cols($pdo, 'users');
            if ($c) {
                $id    = vs_pick($c, ['id', 'user_id']);
                $user  = vs_pick($c, ['username', 'user_name', 'login', 'uname']);
                $name  = vs_pick($c, ['name', 'full_name', 'fullname', 'display_name', 'first_name']);
                $email = vs_pick($c, ['email', 'email_address', 'mail']);
                $where = [];
                $args  = [];
                foreach (array_values(array_filter([$user, $name, $email])) as $i => $col) {
                    $where[] = vs_q($col) . " LIKE :q$i ESCAPE '!'";
                    $args[":q$i"] = $like;
                }
                if ($where) {
                    $sel = [
                        $id ? vs_q($id) . ' AS i' : "'' AS i",
                        $user ? vs_q($user) . ' AS u' : "'' AS u",
                        $name ? vs_q($name) . ' AS n' : "'' AS n",
                        $email ? vs_q($email) . ' AS e' : "'' AS e",
                    ];
                    $st = $pdo->prepare('SELECT ' . implode(', ', $sel) . ' FROM ' . vs_q('users') . ' WHERE ' . implode(' OR ', $where) . ' LIMIT 5');
                    $st->execute($args);
                    $canEdit = vs_admin_route_allowed('user_profile.php', $role);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $title = trim((string)$r['n']) ?: (trim((string)$r['u']) ?: (string)$r['e']);
                        $results[] = [
                            'group' => 'Users',
                            'title' => $title,
                            'sub'   => (string)$r['e'] !== '' ? (string)$r['e'] : '@' . $r['u'],
                            'url'   => ($canEdit && (string)$r['i'] !== '')
                                ? 'user_profile.php?id=' . rawurlencode((string)$r['i'])
                                : 'Users.php?q=' . rawurlencode($title),
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Admin search (users): ' . $e->getMessage());
        }
    }

    /* --- Videos and shorts --- */
    $found = ['Videos' => [], 'Shorts' => []];
    foreach (['videos', 'shorts'] as $table) {
        try {
            $c = vs_cols($pdo, $table);
            if (!$c) { continue; }
            $id    = vs_pick($c, ['id', 'video_id', 'short_id']);
            $title = vs_pick($c, ['title', 'name']);
            $who   = vs_pick($c, ['username', 'user_name', 'uploader', 'uploaded_by', 'author', 'channel_name']);
            $type  = vs_pick($c, ['type', 'video_type']);
            if (!$id || !$title) { continue; }
            $st = $pdo->prepare('SELECT ' . vs_q($id) . ' AS i, ' . vs_q($title) . ' AS t, '
                . ($who ? vs_q($who) : "''") . ' AS w, ' . ($type ? vs_q($type) : "''") . ' AS k'
                . ' FROM ' . vs_q($table) . ' WHERE ' . vs_q($title) . " LIKE :q ESCAPE '!' LIMIT 10");
            $st->execute([':q' => $like]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $isShort = $table === 'shorts' || stripos((string)$r['k'], 'short') === 0;
                $group = $isShort ? 'Shorts' : 'Videos';
                if (!vs_admin_route_allowed($isShort ? 'shorts.php' : 'videos.php', $role) || count($found[$group]) >= 5) { continue; }
                $found[$group][] = [
                    'group' => $group,
                    'title' => (string)$r['t'],
                    'sub'   => (string)$r['w'] !== '' ? 'by ' . $r['w'] : '',
                    'url'   => '../' . ($isShort ? 'shorts' : 'watch') . '.php?id=' . rawurlencode((string)$r['i']),
                ];
            }
        } catch (Throwable $e) {
            error_log('Admin search (' . $table . '): ' . $e->getMessage());
        }
    }
    $results = array_merge($results, $found['Videos'], $found['Shorts']);
}

echo json_encode(['ok' => true, 'results' => $results], JSON_INVALID_UTF8_SUBSTITUTE);