<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/admin-permissions.php';
vs_admin_enforce_route();

if (!isset($_SESSION['AdminSession']) && (!isset($_SESSION['role']) || strcasecmp($_SESSION['role'], 'Admin') !== 0)) {
    echo "<script>alert('Access Denied: Administrator privileges required.'); window.location.href='../login.php';</script>";
    exit;
}

include_once "../connection.php";
include_once "ui_helpers.php";
require_once __DIR__ . '/owner-guard.php';
require_once __DIR__ . '/../avatar.php';
(static function (): void {
    $dirs = [__DIR__ . '/..', __DIR__];
    foreach ($dirs as $d) {
        $f = $d . '/report-helpers.php';
        if (is_file($f)) { require_once $f; return; }
    }
    foreach ($dirs as $d) {                      // tolerate names like 123_report-helpers.php
        $hits = glob($d . '/*report-helpers.php') ?: [];
        if ($hits) { require_once $hits[0]; return; }
    }
    http_response_code(500);
    exit('report-helpers.php was not found. Put it in ' . htmlspecialchars(realpath(__DIR__ . '/..') ?: __DIR__ . '/..') . ' (the main VibeStream folder).');
})();

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['admin_csrf'];
$me   = trim((string)($_SESSION['AdminSession'] ?? 'Admin'));

$status = (string)($_GET['status'] ?? 'open');
if (!in_array($status, ['open', 'reviewed', 'all'], true)) {
    $status = 'open';
}
$type = (string)($_GET['type'] ?? 'all');
if (!in_array($type, ['all', 'video', 'short'], true)) {
    $type = 'all';
}
$sort = (string)($_GET['sort'] ?? 'newest');
if (!in_array($sort, ['newest', 'oldest', 'most_reported'], true)) {
    $sort = 'newest';
}

$reasons = vs_report_reasons() + ['child' => 'Child safety', 'other' => 'Something else'];   // older reports keep their old wording
$reasonFilter = is_string($_GET['reason'] ?? null) ? (string)$_GET['reason'] : 'all';
if ($reasonFilter !== 'all' && !array_key_exists($reasonFilter, $reasons)) {
    $reasonFilter = 'all';
}
$validDate = static function ($value): string {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return '';
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : '';
};
$fromDate = $validDate($_GET['from'] ?? null);
$toDate = $validDate($_GET['to'] ?? null);
$queryText = is_string($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '';
$queryText = mb_substr($queryText, 0, 100, 'UTF-8');
$filterError = '';
if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    $filterError = 'Start date must be on or before end date.';
    $fromDate = $toDate = '';
}
$repLetter = static function (string $n): string {
    $c = mb_strtoupper(mb_substr(trim($n) !== '' ? trim($n) : 'U', 0, 1));
    return 'data:image/svg+xml;charset=UTF-8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#c4101a"/><text x="32" y="43" font-family="Arial,sans-serif" font-size="30" font-weight="700" fill="#fff" text-anchor="middle">' . htmlspecialchars($c, ENT_QUOTES | ENT_XML1) . '</text></svg>');
};
$fatal   = '';
$groups  = [];
$admins  = [];
$notesByContent = [];
$adminLoadError = '';
$typeCounts = ['all' => 0, 'video' => 0, 'short' => 0];

$msgs = [
    'dismissed' => 'Report dismissed. The video stays online.',
    'removed'   => 'Video removed and its reports closed.',
    'bulk_resolved' => 'Selected open reports were resolved. Report history is kept.',
    'bulk_noop' => 'None of the selected items had open reports to resolve.',
    'cleared_all' => 'All open reports were resolved. The content stays online and report history is kept.',
    'clear_noop' => 'There were no open reports to clear.',
    'assigned'  => 'Report assignment updated.',
    'noted'     => 'Internal note added.',
    'note_empty' => 'Enter a note before saving.',
    'invalid_assignee' => 'Choose an admin from the assignment list.',
    'expired'   => 'Session expired. Try again.',
    'failed'    => 'Something went wrong. Please try again.',
];

$pdo = vs_report_pdo();
$isOwner = $pdo instanceof PDO && vs_is_owner($pdo);
if (!$pdo) {
    $fatal = 'No database connection found. Check that ../connection.php creates $pdo.';
} else {
    try {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        vs_reports_ensure_table($pdo);
        vs_report_notes_ensure_table($pdo);

        $userColumns = vsr_cols($pdo, 'users');
        $userNameColumn = $userColumns ? vsr_pick($userColumns, ['username', 'user_name', 'login', 'uname']) : null;
        $userRoleColumn = $userColumns ? vsr_pick($userColumns, ['role', 'user_role', 'usertype', 'user_type', 'account_type']) : null;
        if ($userNameColumn && $userRoleColumn) {
            $adminQuery = $pdo->prepare(
                'SELECT DISTINCT ' . vsr_q($userNameColumn) . ' AS username FROM `users`
                 WHERE LOWER(TRIM(' . vsr_q($userRoleColumn) . ')) = :role
                   AND ' . vsr_q($userNameColumn) . ' IS NOT NULL
                   AND TRIM(' . vsr_q($userNameColumn) . ') <> \'\'
                 ORDER BY username'
            );
            $adminQuery->execute([':role' => 'admin']);
            foreach ($adminQuery->fetchAll(PDO::FETCH_COLUMN) as $adminName) {
                $adminName = trim((string)$adminName);
                if ($adminName !== '') {
                    $admins[mb_strtolower($adminName, 'UTF-8')] = $adminName;
                }
            }
            $admins[mb_strtolower($me, 'UTF-8')] = $me;
            $admins = array_values($admins);
        } else {
            $admins[mb_strtolower($me, 'UTF-8')] = $me;
            $admins = array_values($admins);
            $adminLoadError = 'The admin list could not be loaded, so assignment is limited to your account.';
            error_log('Reported content assignment list could not find the users role and username columns.');
        }

        // ---- actions ----
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $code   = 'failed';
            $action = (string)($_POST['action'] ?? '');
            $tbl    = (string)($_POST['table'] ?? '');
            $cid    = trim((string)($_POST['id'] ?? ''));
            $now    = date('Y-m-d H:i:s');
            $reportExists = true;
            if (hash_equals($csrf, (string)($_POST['csrf'] ?? ''))
                && in_array($tbl, ['videos', 'shorts'], true)
                && $cid !== ''
                && in_array($action, ['assign', 'add_note'], true)) {
                $check = $pdo->prepare(
                    'SELECT 1 FROM `content_reports` WHERE `content_table` = :table AND `content_id` = :id LIMIT 1'
                );
                $check->execute([':table' => $tbl, ':id' => $cid]);
                $reportExists = $check->fetchColumn() !== false;
            }

            if (in_array($action, ['assign', 'add_note', 'remove'], true) && !$isOwner) {
                http_response_code(403);
                exit('Only the site owner can access report details.');
            } elseif (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
                $code = 'expired';
            } elseif ($action === 'bulk_resolve') {
                $selected = $_POST['selected'] ?? [];
                $targets = [];
                if (!is_array($selected) || count($selected) > 100) {
                    $code = 'failed';
                } else {
                    foreach ($selected as $encodedTarget) {
                        if (!is_string($encodedTarget)) {
                            $targets = [];
                            break;
                        }
                        $target = json_decode($encodedTarget, true);
                        if (!is_array($target) || count($target) !== 2
                            || !isset($target[0], $target[1])
                            || !is_string($target[0]) || !is_string($target[1])
                            || !in_array($target[0], ['videos', 'shorts'], true)
                            || trim($target[1]) === '' || strlen($target[1]) > 128) {
                            $targets = [];
                            break;
                        }
                        $key = $target[0] . "\0" . $target[1];
                        $targets[$key] = [$target[0], $target[1]];
                    }
                    if (!$targets) {
                        $code = 'failed';
                    } else {
                        $pdo->beginTransaction();
                        $bulkUpdate = $pdo->prepare(
                            "UPDATE `content_reports` SET `status` = 'dismissed', `reviewed_by` = :b, `reviewed_at` = :a
                             WHERE `content_table` = :t AND `content_id` = :i AND `status` = 'open'"
                        );
                        $resolvedCount = 0;
                        foreach ($targets as [$targetTable, $targetId]) {
                            $bulkUpdate->execute([':b' => $me, ':a' => $now, ':t' => $targetTable, ':i' => $targetId]);
                            $resolvedCount += $bulkUpdate->rowCount();
                        }
                        $pdo->commit();
                        $code = $resolvedCount > 0 ? 'bulk_resolved' : 'bulk_noop';
                    }
                }
            } elseif ($action === 'clear_all') {
                $clearAll = $pdo->prepare(
                    "UPDATE `content_reports` SET `status` = 'dismissed', `reviewed_by` = :b, `reviewed_at` = :a
                     WHERE `status` = 'open'"
                );
                $clearAll->execute([':b' => $me, ':a' => $now]);
                $code = $clearAll->rowCount() > 0 ? 'cleared_all' : 'clear_noop';
            } elseif (!in_array($tbl, ['videos', 'shorts'], true) || $cid === '') {
                $code = 'failed';
            } elseif (!$reportExists) {
                $code = 'failed';
            } elseif ($action === 'assign') {
                $assigneeValue = $_POST['assigned_to'] ?? '';
                $assignee = is_string($assigneeValue) ? trim($assigneeValue) : '';
                $allowedAdmins = array_map(static function (string $name): string {
                    return mb_strtolower($name, 'UTF-8');
                }, $admins);
                if (!is_string($assigneeValue) || ($assignee !== '' && !in_array(mb_strtolower($assignee, 'UTF-8'), $allowedAdmins, true))) {
                    $code = 'invalid_assignee';
                } else {
                    $up = $pdo->prepare(
                        'UPDATE `content_reports` SET `assigned_to` = :assignee
                         WHERE `content_table` = :table AND `content_id` = :id AND `status` = \'open\''
                    );
                    $up->execute([
                        ':assignee' => $assignee !== '' ? $assignee : null,
                        ':table' => $tbl,
                        ':id' => $cid,
                    ]);
                    $code = 'assigned';
                }
            } elseif ($action === 'add_note') {
                $noteValue = $_POST['note'] ?? '';
                $note = is_string($noteValue) ? trim($noteValue) : '';
                if ($note === '') {
                    $code = 'note_empty';
                } elseif (!is_string($noteValue) || mb_strlen($note, 'UTF-8') > 2000) {
                    $code = 'failed';
                } else {
                    $insert = $pdo->prepare(
                        'INSERT INTO `content_report_notes` (`content_table`, `content_id`, `admin`, `note`, `created_at`)
                         VALUES (:table, :id, :admin, :note, :created)'
                    );
                    $insert->execute([
                        ':table' => $tbl,
                        ':id' => $cid,
                        ':admin' => $me,
                        ':note' => $note,
                        ':created' => $now,
                    ]);
                    $code = 'noted';
                }
            } elseif ($action === 'dismiss') {
                $up = $pdo->prepare(
                    "UPDATE `content_reports` SET `status` = 'dismissed', `reviewed_by` = :b, `reviewed_at` = :a
                     WHERE `content_table` = :t AND `content_id` = :i AND `status` = 'open'"
                );
                $up->execute([':b' => $me, ':a' => $now, ':t' => $tbl, ':i' => $cid]);
                $code = 'dismissed';
            } elseif ($action === 'remove') {
                $c   = vs_cols($pdo, $tbl);
                $idC = $c ? vs_pick($c, ['id', 'video_id']) : null;
                if ($idC) {
                    $pdo->beginTransaction();
                    $del = $pdo->prepare('DELETE FROM ' . vs_q($tbl) . ' WHERE ' . vs_q($idC) . ' = :i LIMIT 1');
                    $del->execute([':i' => $cid]);
                    $up = $pdo->prepare(
                        "UPDATE `content_reports` SET `status` = 'removed', `reviewed_by` = :b, `reviewed_at` = :a
                         WHERE `content_table` = :t AND `content_id` = :i AND `status` = 'open'"
                    );
                    $up->execute([':b' => $me, ':a' => $now, ':t' => $tbl, ':i' => $cid]);
                    $pdo->commit();
                    $code = 'removed';
                }
            }
            header('Location: reported.php?' . http_build_query([
                'status' => $status, 'type' => $type, 'sort' => $sort, 'reason' => $reasonFilter,
                'from' => $fromDate, 'to' => $toDate, 'q' => $queryText, 'msg' => $code,
            ]));
            exit;
        }

        // ---- numbers for the tabs ----
        $typeCountWhere = [];
        $typeCountParams = [];
        if ($status === 'open') {
            $typeCountWhere[] = "`status` = 'open'";
        } elseif ($status === 'reviewed') {
            $typeCountWhere[] = "`status` <> 'open'";
        }
        if ($reasonFilter !== 'all') {
            $typeCountWhere[] = '`reason` = :reason';
            $typeCountParams[':reason'] = $reasonFilter;
        }
        if ($fromDate !== '') {
            $typeCountWhere[] = '`created_at` >= :from_date';
            $typeCountParams[':from_date'] = $fromDate . ' 00:00:00';
        }
        if ($toDate !== '') {
            $typeCountWhere[] = '`created_at` <= :to_date';
            $typeCountParams[':to_date'] = $toDate . ' 23:59:59';
        }
        $typeCountSqlWhere = $typeCountWhere ? ' WHERE ' . implode(' AND ', $typeCountWhere) : '';
        $typeCountQuery = $pdo->prepare(
            'SELECT `content_type`, COUNT(*) AS `total` FROM (
                SELECT `content_table`, `content_id`, MAX(`content_type`) AS `content_type`
                FROM `content_reports`' . $typeCountSqlWhere . '
                GROUP BY `content_table`, `content_id`
             ) AS `report_groups` GROUP BY `content_type`'
        );
        $typeCountQuery->execute($typeCountParams);
        foreach ($typeCountQuery->fetchAll(PDO::FETCH_ASSOC) as $typeCountRow) {
            $contentType = (string)$typeCountRow['content_type'];
            if (isset($typeCounts[$contentType])) {
                $typeCounts[$contentType] = (int)$typeCountRow['total'];
                $typeCounts['all'] += (int)$typeCountRow['total'];
            }
        }

        // ---- the list ----
        $where  = [];
        $params = [];
        if ($status === 'open') {
            $where[] = "`status` = 'open'";
        } elseif ($status === 'reviewed') {
            $where[] = "`status` <> 'open'";
        }
        if ($type !== 'all') {
            $where[] = '`content_type` = :ty';
            $params[':ty'] = $type;
        }
        if ($reasonFilter !== 'all') {
            $where[] = '`reason` = :reason';
            $params[':reason'] = $reasonFilter;
        }
        if ($fromDate !== '') {
            $where[] = '`created_at` >= :from_date';
            $params[':from_date'] = $fromDate . ' 00:00:00';
        }
        if ($toDate !== '') {
            $where[] = '`created_at` <= :to_date';
            $params[':to_date'] = $toDate . ' 23:59:59';
        }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $st = $pdo->prepare(
            'SELECT `id`, `content_table`, `content_id`, `content_type`, `reason`, `details`, `reporter`, `status`, `created_at`, `assigned_to`
             FROM `content_reports`' . $w . ' ORDER BY `created_at` DESC LIMIT 3000'
        );
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $r['content_table'] . '|' . $r['content_id'];
            if (!isset($groups[$k])) {
                $groups[$k] = [
                    'table' => $r['content_table'], 'id' => $r['content_id'], 'type' => $r['content_type'],
                    'reports' => [], 'open' => 0, 'last' => $r['created_at'], 'oldest' => $r['created_at'], 'reasons' => [], 'status' => $r['status'],
                    'assigned_to' => trim((string)($r['assigned_to'] ?? '')),
                ];
            }
            $groups[$k]['reports'][] = $r;
            $groups[$k]['oldest'] = $r['created_at'];
            if ($groups[$k]['assigned_to'] === '' && trim((string)($r['assigned_to'] ?? '')) !== '') {
                $groups[$k]['assigned_to'] = trim((string)$r['assigned_to']);
            }
            if ($r['status'] === 'open') {
                $groups[$k]['open']++;
            }
            $groups[$k]['reasons'][$r['reason']] = ($groups[$k]['reasons'][$r['reason']] ?? 0) + 1;
        }
        uasort($groups, static function (array $a, array $b) use ($sort): int {
            if ($sort === 'oldest') {
                return [$a['last'], count($a['reports'])] <=> [$b['last'], count($b['reports'])];
            }
            if ($sort === 'most_reported') {
                return [count($b['reports']), $b['last']] <=> [count($a['reports']), $a['last']];
            }
            return [$b['last'], count($b['reports'])] <=> [$a['last'], count($a['reports'])];
        });
        $groups = array_slice($groups, 0, 100, true);
        foreach ($groups as $k => $g) {
            $groups[$k]['info'] = vs_reports_lookup($pdo, $g['table'], $g['id']);
        }
        if ($queryText !== '') {
            $needle = mb_strtolower($queryText, 'UTF-8');
            $groups = array_filter($groups, static function (array $group) use ($needle, $reasons): bool {
                $info = $group['info'];
                $parts = [$group['id'], $info ? $info['title'] : 'Removed or not found', $info ? $info['who'] : ''];
                foreach ($group['reports'] as $report) {
                    $parts[] = $report['reporter'];
                    $parts[] = $reasons[$report['reason']] ?? $report['reason'];
                    $parts[] = $report['details'];
                }
                return mb_strpos(mb_strtolower(implode(' ', array_map('strval', $parts)), 'UTF-8'), $needle, 0, 'UTF-8') !== false;
            });
        }
        if ($groups) {
            $contentConditions = [];
            $noteParams = [];
            foreach (array_values($groups) as $index => $group) {
                $contentConditions[] = "(`content_table` = :table$index AND `content_id` = :id$index)";
                $noteParams[":table$index"] = $group['table'];
                $noteParams[":id$index"] = $group['id'];
            }
            $noteQuery = $pdo->prepare(
                'SELECT `content_table`, `content_id`, `admin`, `note`, `created_at`
                 FROM `content_report_notes` WHERE ' . implode(' OR ', $contentConditions)
                 . ' ORDER BY `created_at` DESC, `id` DESC LIMIT 2000'
            );
            $noteQuery->execute($noteParams);
            foreach ($noteQuery->fetchAll(PDO::FETCH_ASSOC) as $note) {
                $key = $note['content_table'] . '|' . $note['content_id'];
                $notesByContent[$key][] = $note;
            }
            foreach ($notesByContent as &$itemNotes) {
                $itemNotes = array_reverse($itemNotes);
            }
            unset($itemNotes);
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('reported.php failed: ' . $e->getMessage());
        $fatal = 'Could not load the reports. Please try again.';
    }
}

$hasOpenGroups = (bool)array_filter($groups, static function (array $group): bool {
    return $group['open'] > 0;
});
$flash = $msgs[$_GET['msg'] ?? ''] ?? '';
$qs = static fn(array $over): string => 'reported.php?' . http_build_query(array_merge([
    'status' => $status, 'type' => $type, 'sort' => $sort, 'reason' => $reasonFilter,
    'from' => $fromDate, 'to' => $toDate, 'q' => $queryText,
], $over));

if (!function_exists('vsr_placeholder')) {
    function vsr_placeholder(bool $short): string
    {
        return 'data:image/svg+xml;charset=UTF-8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="100%" height="100%" fill="#1a0c0d"/><path d="M39 33l24 15-24 15z" fill="#ff343c"/></svg>');
    }
}
/* ---- same thumbnail helpers the Videos / Shorts lists use (guarded so both pages can coexist) ---- */
if (!function_exists('vs_cp_thumb')) {
    function vs_cp_thumb(array $row, bool $short): ?string
    {
        $yt = '';
        foreach (['video_url', 'video_path', 'video_file', 'video', 'url', 'file_path', 'filepath', 'file', 'filename', 'source', 'src', 'link', 'media_url', 'youtube_url', 'youtube_id', 'yt_id', 'video_link', 'embed_url', 'embed', 'id'] as $c) {
            $v = trim((string)($row[$c] ?? ''));
            if ($v === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_-]{11}$/', $v)) {
                $yt = $v;
                break;
            }
            if (preg_match('#(?:youtube\.com/(?:watch\?.*?v=|embed/|shorts/|live/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $v, $m)) {
                $yt = $m[1];
                break;
            }
        }
        if ($yt !== '') {
            return 'https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg';
        }
        foreach (['thumbnail_url', 'thumbnail', 'thumb_url', 'thumb', 'image_url', 'image_path', 'image', 'img', 'poster_url', 'poster', 'cover_image', 'cover', 'preview_image', 'preview'] as $c) {
            $v = trim((string)($row[$c] ?? ''));
            if ($v === '') {
                continue;
            }
            if (preg_match('#^(https?:)?//|^(data|blob):#i', $v)) {
                return $v;
            }
            $root = realpath(__DIR__ . '/..');
            if ($root === false) {
                continue;
            }
            $v = str_replace('\\', '/', $v);
            if (preg_match('/^[A-Za-z]:\//', $v)) {
                $realPath = realpath($v);
                if ($realPath === false || stripos($realPath, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($realPath)) {
                    continue;
                }
                $v = str_replace('\\', '/', substr($realPath, strlen($root) + 1));
            } else {
                $v = preg_replace('#^(?:\.\.?/)+#', '', $v);
                $v = ltrim($v, '/');
                $realPath = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $v));
                if ($realPath === false || stripos($realPath, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($realPath)) {
                    continue;
                }
                $v = str_replace('\\', '/', substr($realPath, strlen($root) + 1));
            }
            return '../' . implode('/', array_map('rawurlencode', explode('/', $v)));
        }
        return null;
    }
}
if (!function_exists('vs_cp_video_source')) {
    function vs_cp_video_source(array $row): string
    {
        $columns = ['video_url', 'video_path', 'video_file', 'video', 'url', 'file_path', 'filepath', 'file', 'filename', 'source', 'src', 'link', 'media_url', 'youtube_url', 'youtube_id', 'yt_id', 'video_link', 'embed_url', 'embed', 'id'];
        $root = realpath(__DIR__ . '/..');
        if ($root === false) {
            return '';
        }
        foreach ($columns as $column) {
            $value = trim((string)($row[$column] ?? ''));
            if ($value === '' || preg_match('/^[A-Za-z0-9_-]{11}$/', $value) || preg_match('#(?:youtube\.com|youtu\.be)#i', $value)) {
                continue;
            }
            if (preg_match('#^https?://#i', $value)) {
                $path = (string)(parse_url($value, PHP_URL_PATH) ?? '');
                if (preg_match('/\.(mp4|webm|ogg|ogv|m4v|mov)$/i', $path)) {
                    return $value;
                }
                continue;
            }
            $relative = ltrim(str_replace('\\', '/', $value), '/');
            if (preg_match('/^[A-Za-z]:\//', str_replace('\\', '/', $value))) {
                $absolutePath = realpath($value);
                if ($absolutePath === false || stripos($absolutePath, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($absolutePath)) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($absolutePath, strlen($root) + 1));
            } else {
                $relative = preg_replace('#^(?:\.\.?/)+#', '', $relative);
            }
            if ($relative === '' || preg_match('#(^|/)\.\.?(/|$)#', $relative)) {
                continue;
            }
            foreach ([$relative, 'uploads/' . $relative, 'videos/' . $relative, 'uploads/videos/' . $relative, 'media/' . $relative] as $candidate) {
                if (!preg_match('/\.(mp4|webm|ogg|ogv|m4v|mov)$/i', $candidate)) {
                    continue;
                }
                $file = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $candidate));
                if ($file === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
                    continue;
                }
                return '../' . implode('/', array_map('rawurlencode', explode('/', $candidate)));
            }
        }
        return '';
    }
}
if (!function_exists('vs_cp_generated_thumb')) {
    function vs_cp_generated_thumb(array $row): string
    {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($row['id'] ?? ''));
        if ($id === '') {
            return '';
        }
        $root = realpath(__DIR__ . '/..');
        if ($root === false) {
            return '';
        }
        $thumbDir = $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'thumbnails';
        $thumbPath = $thumbDir . DIRECTORY_SEPARATOR . $id . '.jpg';
        $thumbUrl = '../uploads/thumbnails/' . rawurlencode($id) . '.jpg';
        if (is_file($thumbPath) && filesize($thumbPath) > 0) {
            return $thumbUrl;
        }
        $source = vs_cp_video_source($row);
        if ($source === '') {
            return '';
        }
        $sourcePath = preg_replace('#^../#', '', $source);
        $sourcePath = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourcePath);
        if (!is_file($sourcePath)) {
            return '';
        }
        $ffmpeg = trim((string)getenv('FFMPEG_BINARY'));
        if ($ffmpeg === '' || !is_file($ffmpeg)) {
            $candidates = [
                'C:\\Users\\USER\\AppData\\Local\\Microsoft\\WinGet\\Packages\\Gyan.FFmpeg_Microsoft.Winget.Source_8wekyb3d8bbwe\\ffmpeg-9.0.2-full_build\\bin\\ffmpeg.exe',
                'C:\\ffmpeg\\bin\\ffmpeg.exe',
                'C:\\xampppp\\ffmpeg.exe',
            ];
            $ffmpeg = '';
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    $ffmpeg = $candidate;
                    break;
                }
            }
        }
        if ($ffmpeg === '' || !is_file($ffmpeg)) {
            return '';
        }
        if (!is_dir($thumbDir) && !mkdir($thumbDir, 0777, true)) {
            return '';
        }
        $cmd = escapeshellarg($ffmpeg)
            . ' -y -ss 00:00:01 -i ' . escapeshellarg($sourcePath)
            . ' -frames:v 1 -q:v 2 ' . escapeshellarg($thumbPath)
            . ' 2>NUL';
        exec($cmd, $output, $exitCode);
        return $exitCode === 0 && is_file($thumbPath) && filesize($thumbPath) > 0 ? $thumbUrl : '';
    }
}
if (!function_exists('vsr_thumb')) {
    /**
     * Picture for a reported video or short. Returns ['type' => 'img'|'video', 'src' => url].
     * Reads the row from `videos` (where videos AND shorts live), then: saved thumbnail, generated thumbnail,
     * the video file shown as a still frame, a YouTube picture, and finally a red play placeholder.
     */
    function vsr_thumb(?PDO $pdo, string $table, string $id, bool $short): array
    {
        $row = [];
        if ($pdo) {
            foreach (array_unique([$table, 'videos']) as $t) {
                if (!preg_match('/^[A-Za-z0-9_]+$/', $t)) { continue; }
                foreach (['id', 'video_id'] as $idCol) {
                    try {
                        $st = $pdo->prepare('SELECT * FROM `' . $t . '` WHERE `' . $idCol . '` = ? LIMIT 1');
                        $st->execute([$id]);
                        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
                    } catch (Throwable $e) {
                        $row = [];
                    }
                    if ($row) { break 2; }
                }
            }
        }
        if (!$row) {
            return ['type' => 'img', 'src' => vsr_placeholder($short), 'why' => 'Row ' . $id . ' was not found in: ' . implode(', ', array_unique([$table, 'videos']))];
        }
        if (!isset($row['id'])) { $row['id'] = $id; }
        // 1. saved thumbnail or YouTube link (the plain id is not treated as a YouTube id yet)
        $noId = $row;
        unset($noId['id']);
        $thumb = vs_cp_thumb($noId, $short);
        if ($thumb !== null && !preg_match('#(default|placeholder|no[-_]?thumb|no[-_]?image|loading|blank)#i', basename((string)parse_url($thumb, PHP_URL_PATH)))) {
            return ['type' => 'img', 'src' => $thumb];
        }
        // 2. thumbnail made from the video (same folder the lists use)
        $generated = vs_cp_generated_thumb($row);
        if ($generated !== '') {
            return ['type' => 'img', 'src' => $generated];
        }
        // 3. the video file itself, shown as a still frame
        $source = vs_cp_video_source($row);
        if ($source !== '') {
            return ['type' => 'video', 'src' => $source];
        }
        // 4. the id itself is a YouTube id
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
            return ['type' => 'img', 'src' => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg'];
        }
        return ['type' => 'img', 'src' => vsr_placeholder($short), 'why' => 'No thumbnail or video file found. Columns in this row: ' . implode(', ', array_keys($row))];
    }
}
if (!function_exists('vsr_reason_class')) {
    function vsr_reason_class(string $key): string
    {
        $k = strtolower($key);
        if (strpos($k, 'spam') !== false) { return 'r-red'; }
        if (strpos($k, 'inappropriate') !== false || strpos($k, 'sexual') !== false || strpos($k, 'nudity') !== false) { return 'r-amber'; }
        if (strpos($k, 'harass') !== false || strpos($k, 'hate') !== false || strpos($k, 'abuse') !== false) { return 'r-violet'; }
        if (strpos($k, 'fake') !== false || strpos($k, 'mislead') !== false || strpos($k, 'scam') !== false) { return 'r-green'; }
        if (strpos($k, 'copyright') !== false) { return 'r-cyan'; }
        return 'r-pink';
    }
}
$repWhen = static function (string $t): array {
    $ts = strtotime($t);
    return $ts ? [date('M j, Y', $ts), date('g:i A', $ts)] : ['-', ''];
};
$repAge = static function (string $t, int $reportCount): array {
    $ts = strtotime($t);
    $hours = $ts ? max(0, (int)floor((time() - $ts) / 3600)) : 0;
    if ($reportCount >= 5 || $hours >= 72) { $level = 'critical'; $label = 'Critical'; }
    elseif ($reportCount >= 3 || $hours >= 24) { $level = 'high'; $label = 'High'; }
    else { $level = 'normal'; $label = 'Normal'; }
    $ageLabel = 'Oldest: ' . ($hours >= 24 ? floor($hours / 24) . 'd' : ($hours > 0 ? $hours . 'h' : 'New'));
    return [$hours, $ageLabel, $level, $label];
};

if (($_GET['export'] ?? '') === 'csv' && $fatal === '') {
    $csvSafe = static function ($value): string {
        $value = (string)$value;
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'" . $value : $value;
    };
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="reported-content-' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    if ($output === false) {
        http_response_code(500);
        exit('Could not create the CSV export.');
    }
    fputcsv($output, ['Type', 'Content ID', 'Title', 'Uploader', 'Report count', 'Open reports', 'Reasons', 'Reporters', 'Oldest report', 'Latest report', 'Age hours', 'Urgency', 'Assigned to', 'Status']);
    foreach ($groups as $group) {
        $info = $group['info'];
        [$ageHours, , , $urgency] = $repAge((string)$group['oldest'], count($group['reports']));
        $reporters = array_values(array_unique(array_map(static function (array $report): string {
            return (string)$report['reporter'];
        }, $group['reports'])));
        $reasonsInGroup = array_map(static function ($key) use ($reasons): string {
            return (string)($reasons[$key] ?? $key);
        }, array_keys($group['reasons']));
        $csvRow = [
            $group['type'] === 'short' ? 'Short' : 'Video',
            $group['id'],
            $info ? $info['title'] : 'Removed or not found',
            $info ? $info['who'] : '',
            count($group['reports']),
            $group['open'],
            implode('; ', $reasonsInGroup),
            implode('; ', $reporters),
            $group['oldest'],
            $group['last'],
            $ageHours,
            $urgency,
            $group['assigned_to'],
            $group['open'] > 0 ? 'Open' : ucfirst((string)$group['status']),
        ];
        fputcsv($output, array_map($csvSafe, $csvRow));
    }
    fclose($output);
    exit;
}

include "header.php";
vs_print_styles();
$statusUrls = ['open' => 'Open reports', 'reviewed' => 'Reviewed', 'all' => 'All statuses'];
$typeUrls = ['all' => 'All Reports', 'video' => 'Videos', 'short' => 'Shorts'];
?>
<style>
  .rp-page{--rp-muted:#b9a9ac;--rp-line:rgba(255,42,50,.42);position:relative;color:#f5eff0;background:radial-gradient(760px 280px at 94% -4%,rgba(255,30,42,.24),transparent 70%),radial-gradient(520px 260px at 0% 100%,rgba(255,30,42,.10),transparent 70%)}
  .rp-page *{box-sizing:border-box}

  /* hero */
  .rp-hero{display:flex;align-items:center;gap:24px;flex-wrap:wrap}
  .rp-hero-ico{width:124px;height:114px;flex:none;display:grid;place-items:center;border-radius:22px;border:1px solid rgba(255,42,50,.45);background:linear-gradient(145deg,#8b111a,#260a0d);box-shadow:0 0 28px rgba(255,25,38,.3),inset 0 0 22px rgba(255,40,50,.18)}
  .rp-hero-ico svg{width:78px;height:78px;filter:drop-shadow(0 0 12px rgba(255,30,42,.7))}
  .rp-hero h1{margin:0;font-size:clamp(2.2rem,4.4vw,3.6rem);font-weight:800;line-height:1;color:#fff}
  .rp-hero h1 span{color:#ff2934;text-shadow:0 0 18px rgba(255,41,52,.55)}
  .rp-hero p{margin:10px 0 0;color:#e8dfe0;font-size:1.15rem}
  .rp-clear-form{margin:0 0 0 auto}
  .rp-clear{display:inline-flex;cursor:pointer;font-size:1rem;align-items:center;gap:12px;padding:14px 24px;border:1px solid #ff2633;border-radius:14px;background:linear-gradient(145deg,#1a090b,#0c0809);color:#fff;font-weight:600;text-decoration:none;white-space:nowrap;box-shadow:0 0 20px rgba(255,38,51,.3),inset 0 0 14px rgba(255,38,51,.12)}
  .rp-clear i{color:#ff4650;font-size:1.3rem}
  .rp-clear:hover{color:#fff;background:rgba(255,35,45,.16)}

  /* tabs + sort */
  .rp-bar{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-top:26px}
  .rp-tabs{display:flex;gap:14px;flex-wrap:wrap}
  .rp-tab{display:inline-flex;align-items:center;height:54px;padding:0 34px;border:1px solid rgba(255,255,255,.14);border-radius:999px;background:linear-gradient(145deg,#1b0d10,#0b0809);color:#fff;font-size:1.02rem;font-weight:600;text-decoration:none;white-space:nowrap}
  .rp-tab:hover{border-color:#ff2633;color:#fff;box-shadow:0 0 16px rgba(255,38,51,.3)}
  .rp-tab.active{border-color:#ff3a46;background:linear-gradient(135deg,#ff1f2d,#c4101a);box-shadow:0 0 22px rgba(255,31,45,.55),inset 0 1px 0 rgba(255,255,255,.25)}
  .rp-sort{position:relative;width:250px;height:54px;border:1px solid rgba(255,255,255,.14);border-radius:14px;background:linear-gradient(145deg,#1b0d10,#0b0809)}
  .rp-sort select{width:100%;height:100%;padding:0 44px 0 20px;border:0;border-radius:14px;background:transparent;color:#fff;font-size:1rem;font-weight:600;appearance:none;-webkit-appearance:none;cursor:pointer;color-scheme:dark;outline:none}
  .rp-sort:after{content:"";position:absolute;right:20px;top:50%;width:9px;height:9px;border-right:2px solid #fff;border-bottom:2px solid #fff;transform:translateY(-70%) rotate(45deg);pointer-events:none}
  .rp-sort select option,.rp-sel select option{background:#10090a;color:#f5eff0}
  .rp-sort:focus-within{border-color:#ff2633}

  /* secondary filters */
  .rp-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-top:14px}
  .rp-sel,.rp-search,.rp-date-filter{position:relative;height:44px;border:1px solid rgba(255,42,50,.28);border-radius:10px;background:linear-gradient(145deg,#17090b,#0c0809)}
  .rp-sel{width:170px;flex:none}
  .rp-search{flex:1;min-width:200px}
  .rp-sel i,.rp-search i{position:absolute;left:13px;top:50%;transform:translateY(-50%);font-size:1rem;color:#ff4650;pointer-events:none}
  .rp-sel select,.rp-search input{width:100%;height:42px;padding:8px 32px 8px 38px;border:0;border-radius:10px;background:transparent;color:#f5eff0;font-size:.88rem;font-weight:600;appearance:none;-webkit-appearance:none;outline:none;color-scheme:dark}
  .rp-search input{padding-right:12px;font-weight:500}
  .rp-search input::placeholder{color:var(--rp-muted)}
  .rp-sel:after{content:"";position:absolute;right:13px;top:50%;width:7px;height:7px;border-right:2px solid var(--rp-muted);border-bottom:2px solid var(--rp-muted);transform:translateY(-70%) rotate(45deg);pointer-events:none}
  .rp-sel:focus-within,.rp-search:focus-within,.rp-date-filter:focus-within{border-color:#ff2633;box-shadow:0 0 0 1px rgba(255,38,51,.4)}
  .rp-date-filter{display:flex;flex-direction:column;justify-content:center;width:140px;padding:3px 10px}
  .rp-date-filter span{color:#ff737b;font-size:.62rem;font-weight:700;line-height:1}
  .rp-date-filter input{width:100%;height:22px;border:0;background:transparent;color:#f5eff0;font-size:.8rem;color-scheme:dark;outline:none}
  .rp-toolbar-button{text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px;height:44px;padding:0 15px;border:1px solid #ff2633;border-radius:10px;background:linear-gradient(135deg,#ed1c2a,#a80c15);color:#fff;font-size:.84rem;font-weight:800;white-space:nowrap;cursor:pointer}
  .rp-toolbar-button:hover:not(:disabled){filter:brightness(1.12);color:#fff}
  .rp-toolbar-button:disabled{opacity:.5;cursor:not-allowed}
  .rp-toolbar-button.rp-csv{background:#16090b;color:#ff737b}

  /* table card */
  .rp-card{margin-top:16px;border-radius:16px;border:1px solid rgba(255,42,50,.5);background:linear-gradient(155deg,#150a0c,#0a0708);box-shadow:0 0 30px -8px rgba(255,30,42,.4),inset 0 0 30px -18px rgba(255,30,42,.5);overflow:hidden}
  .rp-scroll{overflow-x:auto}
  .rp-table{width:100%;min-width:1180px;border-collapse:collapse;table-layout:fixed}
  .rp-table th{padding:18px 10px;background:linear-gradient(90deg,#4a0c12,#1d090c);border-bottom:1px solid rgba(255,42,50,.4);color:#fff;font-size:.95rem;font-weight:600;text-align:left;white-space:nowrap}
  .rp-table th.t-act{text-align:right;padding-right:22px}
  .rp-table td{padding:14px 10px;vertical-align:middle;border-bottom:1px solid rgba(255,255,255,.07);color:#f1eaeb;overflow:hidden}
  .rp-group:last-of-type>tr:last-child td{border-bottom:0}
  .rp-group:hover>tr.rp-main>td{background:rgba(255,35,45,.06)}
  .rp-check-cell{text-align:center!important;padding-left:14px!important}
  .rp-check-cell input{appearance:none;-webkit-appearance:none;position:relative;width:24px;height:24px;margin:0;border:2px solid rgba(255,255,255,.75);border-radius:5px;background:transparent;vertical-align:middle;cursor:pointer}
  .rp-check-cell input:checked{background:#e11d2a;border-color:#e11d2a}
  .rp-check-cell input:checked:after{content:"";position:absolute;left:6px;top:1px;width:6px;height:12px;border:solid #fff;border-width:0 2px 2px 0;transform:rotate(45deg)}
  .rp-check-cell input:indeterminate{background:#e11d2a;border-color:#e11d2a}
  .rp-check-cell input:indeterminate:after{content:"";position:absolute;left:4px;top:9px;width:12px;height:2px;background:#fff}

  .rp-type{display:inline-flex;align-items:center;gap:8px;padding:5px 14px 5px 6px;border-radius:9px;background:#1c1012;color:#fff;font-size:.95rem;font-weight:500;white-space:nowrap}
  .rp-type i{display:grid;place-items:center;width:32px;height:24px;border-radius:6px;font-size:1rem;color:#fff}
  .rp-type.video i{background:#e11d2a}
  .rp-type.short i{background:#f59e0b}

  .rp-content-cell{display:flex;align-items:center;gap:12px;min-width:0}
  .rp-thumb{display:block;width:66px;height:66px;flex:none;border-radius:8px;overflow:hidden;background:#2a2d3a;border:1px solid rgba(255,255,255,.1)}
  .rp-thumb img,.rp-thumb video{width:100%;height:100%;object-fit:cover;display:block}
  .rp-thumb video{pointer-events:none}
  .rp-content-copy{min-width:0}
  .rp-title{display:block;color:#fff;font-size:1.02rem;font-weight:700;line-height:1.25;text-decoration:none;overflow-wrap:anywhere}
  a.rp-title:hover{color:#ff6872}
  .rp-sub{margin-top:2px;color:#cfc3c5;font-size:.88rem;overflow-wrap:anywhere}

  .rp-reason-cell{display:flex;align-items:center;gap:10px}
  .rp-rdot{display:grid;place-items:center;width:26px;height:26px;flex:none;border-radius:50%;background:#e11d2a;color:#fff;font-size:.85rem;box-shadow:0 0 10px rgba(225,29,42,.6)}
  .rp-rtext{font-size:.92rem;line-height:1.3;overflow-wrap:anywhere}
  .rp-rmore{display:block;margin-top:2px;color:var(--rp-muted);font-size:.74rem}

  .rp-by{display:flex;align-items:center;gap:10px;min-width:0}
  .rp-by img{width:52px;height:52px;border-radius:50%;object-fit:cover;flex:none;border:1px solid rgba(255,255,255,.18)}
  .rp-by span{min-width:0;font-size:.92rem;overflow-wrap:anywhere}
  .rp-by small{color:var(--rp-muted);margin-left:4px}

  .rp-date{display:flex;gap:9px;align-items:center;font-size:.9rem;line-height:1.3}
  .rp-date i{color:#d9cfd1;font-size:1.15rem}
  .rp-date small{display:block;color:#cfc3c5}
  .rp-age{display:block;margin-top:4px;color:var(--rp-muted);font-size:.7rem}

  .rp-status-stack{display:flex;flex-direction:column;align-items:flex-start;gap:6px}
  .rp-status{display:inline-flex;align-items:center;justify-content:center;min-width:108px;padding:9px 16px;border:1px solid;border-radius:999px;font-size:.95rem;font-weight:600;white-space:nowrap}
  .rp-status.pending{color:#ffc247;border-color:rgba(245,158,11,.6);background:linear-gradient(145deg,#4a2e06,#2a1a04)}
  .rp-status.review{color:#e6efff;border-color:#2f6bff;background:linear-gradient(145deg,#14388f,#0b1f57);box-shadow:0 0 14px rgba(47,107,255,.35)}
  .rp-status.done{color:#fff;border-color:rgba(16,185,129,.7);background:linear-gradient(145deg,#0f7a44,#095a31)}
  .rp-status.removed{color:#fff;border-color:#ff3a46;background:linear-gradient(135deg,#e0151f,#a30d15);box-shadow:0 0 14px rgba(255,31,45,.4)}
  .rp-urgency{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border:1px solid;border-radius:999px;font-size:.68rem;font-weight:800;white-space:nowrap}
  .rp-urgency.normal{color:#aaa1a3;border-color:rgba(180,165,168,.25)}
  .rp-urgency.high{color:#ffc24c;border-color:rgba(245,158,11,.4)}
  .rp-urgency.critical{color:#ff747c;border-color:rgba(255,42,50,.48)}

  .rp-acts{display:flex;align-items:center;justify-content:flex-end;gap:10px}
  .rp-table td:last-child{overflow:visible}
  .rp-acts form{margin:0}
  .rp-act-stack{display:flex;flex-direction:column;gap:7px}
  .rp-act{display:inline-flex;align-items:center;justify-content:center;width:88px;height:34px;border:1px solid #e11d2a;border-radius:8px;background:linear-gradient(145deg,#1d0c0f,#0f0809);color:#ff4650;font-size:.92rem;font-weight:600;text-decoration:none;cursor:pointer;padding:0;box-shadow:inset 0 0 10px rgba(225,29,42,.15)}
  .rp-act:hover{background:rgba(225,29,42,.22);color:#ff6872}
  .rp-icon{display:grid;place-items:center;width:34px;height:34px;flex:none;border:1px solid rgba(255,42,50,.4);border-radius:8px;background:#17090b;color:#ff6972;cursor:pointer;padding:0}
  .rp-icon:hover{border-color:#ff2633;color:#fff}

  /* bulk bar */
  .rp-bulkbar{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;border-bottom:1px solid rgba(255,42,50,.22);background:rgba(255,35,45,.04)}
  .rp-bulkbar span{color:var(--rp-muted);font-size:.8rem}
  .rp-bulkbar form{margin:0}

  /* details panel */
  .rp-detail td{background:rgba(255,35,45,.05);padding:18px 22px}
  .rp-detail-grid{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1fr) minmax(0,1fr);gap:22px}
  .rp-detail h3{margin:0 0 10px;color:#fff;font-size:.95rem;font-weight:700}
  .rp-detail .muted,.rp-one .muted{color:var(--rp-muted)}
  .rp-one{display:flex;align-items:flex-start;gap:10px;margin-bottom:10px;font-size:.88rem}
  .rp-one img{width:32px;height:32px;border-radius:50%;object-fit:cover;flex:none}
  .rp-detail select,.rp-detail textarea{width:100%;padding:9px 12px;border:1px solid rgba(255,42,50,.3);border-radius:10px;background:#10090a;color:#f5eff0}
  .rp-mini{display:inline-block;margin-top:8px;padding:7px 16px;border:1px solid rgba(255,42,50,.35);border-radius:10px;background:#17090b;color:#f5eff0;font-size:.85rem;font-weight:600;cursor:pointer}
  .rp-mini:hover{border-color:#ff2633}
  .rp-mini.rp-remove{border-color:#b5202a;color:#ff777e}
  .rp-reason{display:inline-block;padding:3px 10px;border:1px solid;border-radius:999px;font-size:.78rem;font-weight:600}
  .r-red{color:#ff6b7a;border-color:#ff4d6d;background:rgba(255,77,109,.14)}
  .r-amber{color:#ffb44a;border-color:#f59e0b;background:rgba(245,158,11,.16)}
  .r-violet{color:#b79bff;border-color:#8a5cff;background:rgba(138,92,255,.16)}
  .r-green{color:#34d399;border-color:#10b981;background:rgba(16,185,129,.14)}
  .r-cyan{color:#38d5f5;border-color:#22d3ee;background:rgba(34,211,238,.12)}
  .r-pink{color:#f472b6;border-color:#ec4899;background:rgba(236,72,153,.13)}
  .report-notes{margin:8px 0}
  .report-note{padding:8px 10px;margin:6px 0;border-radius:8px;background:rgba(255,255,255,.06);white-space:pre-wrap;overflow-wrap:anywhere;font-size:.86rem}
  .report-note-meta{margin-bottom:3px;color:var(--rp-muted);font-size:.75rem}

  /* footer / pager */
  .rp-foot{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:16px 20px;border-top:1px solid rgba(255,42,50,.3)}
  .rp-foot span{color:#fff;font-size:.98rem}
  .rp-pager{display:flex;gap:8px;flex-wrap:wrap}
  .rp-pager button{display:grid;place-items:center;min-width:42px;height:42px;padding:0 12px;border:1px solid rgba(255,255,255,.2);border-radius:9px;background:#120b0c;color:#fff;font-weight:700;cursor:pointer}
  .rp-pager button:hover:not(:disabled){border-color:#ff2633}
  .rp-pager button.on{border-color:#ef1d29;background:linear-gradient(135deg,#ff1f2d,#c4101a);box-shadow:0 0 16px rgba(255,31,45,.5)}
  .rp-pager button:disabled{opacity:.4;cursor:default}

  .rp-empty{padding:40px 16px;text-align:center;color:var(--rp-muted)}
  .rp-alert{margin-top:14px;padding:12px 16px;border:1px solid rgba(255,42,50,.35);border-radius:12px;background:rgba(255,35,45,.08);color:#f5eff0}

  @media (max-width:1199.98px){.rp-detail-grid{grid-template-columns:minmax(0,1fr)}}
  @media (max-width:700px){.rp-hero-ico{width:84px;height:78px}.rp-hero-ico svg{width:52px;height:52px}.rp-clear-form{margin-left:0}.rp-tab{height:46px;padding:0 20px}.rp-sort{width:100%}.rp-sel{width:calc(50% - 5px)}.rp-date-filter{width:calc(50% - 5px)}.rp-search{flex-basis:100%}.rp-toolbar-button{flex:1}.rp-bulkbar{align-items:flex-start;flex-direction:column}}
</style>
<style>
  /* Follows the admin light / dark theme. ID selectors keep the shared header rules from washing it out. */
  #rpRoot{
    --rp-card:linear-gradient(155deg,#150a0c,#0a0708);--rp-line:rgba(255,42,50,.5);--rp-row:rgba(255,255,255,.07);
    --rp-text:#f5eff0;--rp-title:#fff;--rp-text2:#cfc3c5;--rp-muted:#b9a9ac;
    --rp-field:linear-gradient(145deg,#17090b,#0c0809);--rp-fline:rgba(255,42,50,.3);--rp-opt:#10090a;
    --rp-th:linear-gradient(90deg,#4a0c12,#1d090c);--rp-thtext:#fff;--rp-hover:rgba(255,35,45,.06);
    --rp-pill:linear-gradient(145deg,#1b0d10,#0b0809);--rp-pline:rgba(255,255,255,.14);--rp-chip:#1c1012;
    --rp-btn2:#16090b;--rp-btn2t:#ff737b;--rp-hero:linear-gradient(100deg,rgba(60,8,14,.75),transparent 78%);
    --rp-act:linear-gradient(145deg,#1d0c0f,#0f0809);--rp-actt:#ff4650;--rp-chk:rgba(255,255,255,.75);
    --rp-detail:rgba(255,35,45,.05);--rp-note:rgba(255,255,255,.06);
    --rp-pb:linear-gradient(145deg,#4a2e06,#2a1a04);--rp-pt:#ffc247;--rp-pl:rgba(245,158,11,.6);
    --rp-rb:linear-gradient(145deg,#14388f,#0b1f57);--rp-rt:#e6efff;--rp-rl:#2f6bff;
    --rp-db:linear-gradient(145deg,#0f7a44,#095a31);--rp-dt:#fff;--rp-dl:rgba(16,185,129,.7);
    --rp-hi:#ffc24c;--rp-cr:#ff747c;
    background:transparent!important;color:var(--rp-text)!important;color-scheme:dark}
  html[data-theme="light"] #rpRoot{
    --rp-card:linear-gradient(155deg,#ffffff,#fffafa);--rp-line:rgba(205,24,32,.30);--rp-row:rgba(205,24,32,.14);
    --rp-text:#241717;--rp-title:#241717;--rp-text2:#5b4747;--rp-muted:#766565;
    --rp-field:#ffffff;--rp-fline:rgba(205,24,32,.28);--rp-opt:#ffffff;
    --rp-th:linear-gradient(90deg,#ffe6e8,#fff4f4);--rp-thtext:#3b1a1c;--rp-hover:rgba(205,24,32,.05);
    --rp-pill:#ffffff;--rp-pline:rgba(205,24,32,.25);--rp-chip:#fdeced;
    --rp-btn2:#ffffff;--rp-btn2t:#b50d16;--rp-hero:linear-gradient(100deg,#fff0f0,transparent 80%);
    --rp-act:#ffffff;--rp-actt:#d11a24;--rp-chk:rgba(90,45,45,.55);
    --rp-detail:rgba(205,24,32,.04);--rp-note:rgba(0,0,0,.04);
    --rp-pb:#fff3d6;--rp-pt:#8a4f00;--rp-pl:#f59e0b;
    --rp-rb:#e4edff;--rp-rt:#11358f;--rp-rl:#2f6bff;
    --rp-db:#e0f6ea;--rp-dt:#0a6a3a;--rp-dl:#10b981;
    --rp-hi:#a35f00;--rp-cr:#c4101a;
    color-scheme:light}
  #rpRoot ::-webkit-calendar-picker-indicator{filter:invert(1)}
  html[data-theme="light"] #rpRoot ::-webkit-calendar-picker-indicator{filter:none}

  #rpRoot .rp-hero{background:var(--rp-hero)!important;border:0!important;border-bottom:1px solid var(--rp-line)!important;border-radius:0!important;box-shadow:none!important}
  #rpRoot .rp-hero h1{color:var(--rp-title)!important}
  #rpRoot .rp-hero h1 span{color:#ff2934!important}
  #rpRoot .rp-hero p{color:var(--rp-text2)!important}
  #rpRoot .rp-hero-ico{background:linear-gradient(145deg,#8b111a,#260a0d)!important;border:1px solid rgba(255,42,50,.45)!important}
  #rpRoot .rp-clear{background:var(--rp-field)!important;color:var(--rp-text)!important;border:1px solid #ff2633!important}
  #rpRoot .rp-clear i{color:#ff4650!important}

  #rpRoot .rp-tab{background:var(--rp-pill)!important;color:var(--rp-text)!important;border:1px solid var(--rp-pline)!important}
  #rpRoot .rp-tab.active{background:linear-gradient(135deg,#ff1f2d,#c4101a)!important;border-color:#ff3a46!important;color:#fff!important}
  #rpRoot .rp-sort,#rpRoot .rp-sel,#rpRoot .rp-search,#rpRoot .rp-date-filter{background:var(--rp-field)!important;border:1px solid var(--rp-fline)!important;color:var(--rp-text)!important}
  #rpRoot .rp-sort select,#rpRoot .rp-sel select,#rpRoot .rp-search input,#rpRoot .rp-date-filter input{background:transparent!important;color:var(--rp-text)!important;border:0!important;box-shadow:none!important}
  #rpRoot .rp-sort select option,#rpRoot .rp-sel select option{background:var(--rp-opt)!important;color:var(--rp-text)!important}
  #rpRoot .rp-sort:after{border-color:var(--rp-text)!important}
  #rpRoot .rp-search input::placeholder{color:var(--rp-muted)!important}
  #rpRoot .rp-date-filter span{color:#ff4650!important}
  #rpRoot .rp-toolbar-button{background:linear-gradient(135deg,#ed1c2a,#a80c15)!important;color:#fff!important;border:1px solid #ff2633!important}
  #rpRoot .rp-toolbar-button.rp-csv{background:var(--rp-btn2)!important;color:var(--rp-btn2t)!important}

  #rpRoot .rp-card{background:var(--rp-card)!important;border:1px solid var(--rp-line)!important;color:var(--rp-text)!important}
  #rpRoot .rp-bulkbar{background:var(--rp-detail)!important;border-bottom:1px solid var(--rp-row)!important}
  #rpRoot .rp-bulkbar span{color:var(--rp-muted)!important}
  #rpRoot .rp-table{background:transparent!important;color:var(--rp-text)!important}
  #rpRoot .rp-table th{background:var(--rp-th)!important;color:var(--rp-thtext)!important;border-bottom:1px solid var(--rp-line)!important}
  #rpRoot .rp-table td{background:transparent!important;color:var(--rp-text)!important;border-bottom:1px solid var(--rp-row)!important}
  #rpRoot .rp-group:hover>tr.rp-main>td{background:var(--rp-hover)!important}
  #rpRoot .rp-check-cell input{border-color:var(--rp-chk)!important;background:transparent!important}
  #rpRoot .rp-check-cell input:checked,#rpRoot .rp-check-cell input:indeterminate{background:#e11d2a!important;border-color:#e11d2a!important}

  #rpRoot .rp-title,#rpRoot .rp-by span,#rpRoot .rp-rtext{color:var(--rp-title)!important}
  #rpRoot a.rp-title:hover{color:#ff4650!important}
  #rpRoot small,#rpRoot .rp-sub,#rpRoot .rp-date small{color:var(--rp-text2)!important}
  #rpRoot .rp-age,#rpRoot .rp-rmore,#rpRoot .rp-by small,#rpRoot .muted{color:var(--rp-muted)!important}
  #rpRoot .rp-date i{color:var(--rp-muted)!important}
  #rpRoot .rp-thumb{background:var(--rp-chip)!important;border:1px solid var(--rp-row)!important}
  #rpRoot .rp-type{background:var(--rp-chip)!important;color:var(--rp-title)!important}

  #rpRoot .rp-status.pending{background:var(--rp-pb)!important;color:var(--rp-pt)!important;border-color:var(--rp-pl)!important}
  #rpRoot .rp-status.review{background:var(--rp-rb)!important;color:var(--rp-rt)!important;border-color:var(--rp-rl)!important}
  #rpRoot .rp-status.done{background:var(--rp-db)!important;color:var(--rp-dt)!important;border-color:var(--rp-dl)!important}
  #rpRoot .rp-status.removed{color:#fff!important}
  #rpRoot .rp-urgency.normal{color:var(--rp-muted)!important;border-color:var(--rp-row)!important}
  #rpRoot .rp-urgency.high{color:var(--rp-hi)!important}
  #rpRoot .rp-urgency.critical{color:var(--rp-cr)!important}

  #rpRoot .rp-act{background:var(--rp-act)!important;color:var(--rp-actt)!important;border:1px solid #e11d2a!important}
  #rpRoot .rp-act:hover{background:rgba(225,29,42,.18)!important}
  #rpRoot .rp-icon{background:var(--rp-act)!important;color:var(--rp-actt)!important;border:1px solid var(--rp-line)!important}

  #rpRoot .rp-detail td{background:var(--rp-detail)!important}
  #rpRoot .rp-detail h3{color:var(--rp-title)!important}
  #rpRoot .rp-detail select,#rpRoot .rp-detail textarea{background:var(--rp-field)!important;color:var(--rp-text)!important;border:1px solid var(--rp-fline)!important}
  #rpRoot .rp-mini{background:var(--rp-btn2)!important;color:var(--rp-text)!important;border:1px solid var(--rp-fline)!important}
  #rpRoot .rp-mini.rp-remove{color:#d11a24!important;border-color:#b5202a!important}
  #rpRoot .report-note{background:var(--rp-note)!important;color:var(--rp-text)!important}
  #rpRoot .report-note-meta{color:var(--rp-muted)!important}

  #rpRoot .rp-foot{background:transparent!important;border-top:1px solid var(--rp-line)!important}
  #rpRoot .rp-foot span{color:var(--rp-text2)!important}
  #rpRoot .rp-pager button{background:var(--rp-field)!important;color:var(--rp-text)!important;border:1px solid var(--rp-pline)!important}
  #rpRoot .rp-pager button.on{background:linear-gradient(135deg,#ff1f2d,#c4101a)!important;color:#fff!important;border-color:#ef1d29!important}
  #rpRoot .rp-alert{background:rgba(255,35,45,.08)!important;color:var(--rp-text)!important;border:1px solid var(--rp-line)!important}
  #rpRoot .rp-empty{color:var(--rp-muted)!important}
</style>
      <main class="dashboard-content">
        <div class="container-fluid px-3 px-lg-4 py-4 rp-page" id="rpRoot">
          <section class="rp-hero" aria-label="Reported content">
            <span class="rp-hero-ico"><svg viewBox="0 0 100 100" aria-hidden="true"><defs><linearGradient id="rpTri" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ff3640"/><stop offset="1" stop-color="#d0121c"/></linearGradient></defs><path d="M50 8 L94 88 Q96 94 88 94 H12 Q4 94 6 88 Z" fill="url(#rpTri)" stroke="#ff737a" stroke-width="2" stroke-linejoin="round"/><rect x="45" y="34" width="10" height="30" rx="5" fill="#fff"/><circle cx="50" cy="76" r="6" fill="#fff"/></svg></span>
            <div>
              <h1>Repor<span>ted</span></h1>
              <p>View and manage reported videos and Shorts</p>
            </div>
            <form class="rp-clear-form" method="post" action="<?php echo vs_e($qs([])); ?>" onsubmit="return confirm('Resolve ALL open reports? The content stays online and report history is kept.');">
              <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>"><input type="hidden" name="action" value="clear_all">
              <button type="submit" class="rp-clear"><i class="bi bi-trash3-fill" aria-hidden="true"></i> Clear All Reports</button>
            </form>
          </section>

          <?php if ($flash !== ''): ?><div class="rp-alert" role="status"><?php echo vs_e($flash); ?></div><?php endif; ?>
          <?php if ($adminLoadError !== ''): ?><div class="rp-alert" role="status"><?php echo vs_e($adminLoadError); ?></div><?php endif; ?>
          <?php if ($filterError !== ''): ?><div class="rp-alert" role="alert"><?php echo vs_e($filterError); ?></div><?php endif; ?>

          <?php if ($fatal !== ''): ?>
            <div class="rp-alert"><?php echo vs_e($fatal); ?></div>
          <?php else: ?>

          <section class="rp-bar" aria-label="Report types and sorting">
            <nav class="rp-tabs" aria-label="Report types">
              <?php foreach ($typeUrls as $typeKey => $typeLabel):
                  $typeCount = $typeCounts[$typeKey] ?? 0;
              ?>
                <a class="rp-tab<?php echo $type === $typeKey ? ' active' : ''; ?>" href="<?php echo vs_e($qs(['type' => $typeKey])); ?>"><?php echo vs_e($typeLabel); ?> (<?php echo number_format($typeCount); ?>)</a>
              <?php endforeach; ?>
            </nav>
            <div class="rp-sort">
              <select aria-label="Sort reports" name="sort" form="rpFilters" data-vs-no-search onchange="this.form.submit()">
                <option value="newest"<?php echo $sort === 'newest' ? ' selected' : ''; ?>>Sort by: Newest First</option>
                <option value="oldest"<?php echo $sort === 'oldest' ? ' selected' : ''; ?>>Sort by: Oldest First</option>
                <option value="most_reported"<?php echo $sort === 'most_reported' ? ' selected' : ''; ?>>Sort by: Most Reported</option>
              </select>
            </div>
          </section>

          <form class="rp-toolbar" id="rpFilters" method="get" action="reported.php" aria-label="Report filters">
            <input type="hidden" name="type" value="<?php echo vs_e($type); ?>">
            <div class="rp-sel"><i class="bi bi-funnel-fill" aria-hidden="true"></i>
              <select aria-label="Status" name="status" data-vs-no-search onchange="this.form.submit()">
                <?php foreach ($statusUrls as $sk => $sl): ?><option value="<?php echo vs_e($sk); ?>"<?php echo $status === $sk ? ' selected' : ''; ?>><?php echo vs_e($sl); ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="rp-sel"><i class="bi bi-flag-fill" aria-hidden="true"></i>
              <select aria-label="Filter by reason" name="reason" data-vs-no-search onchange="this.form.submit()">
                <option value="all"<?php echo $reasonFilter === 'all' ? ' selected' : ''; ?>>All reasons</option>
                <?php foreach ($reasons as $reasonKey => $reasonLabel): ?><option value="<?php echo vs_e($reasonKey); ?>"<?php echo $reasonFilter === $reasonKey ? ' selected' : ''; ?>><?php echo vs_e($reasonLabel); ?></option><?php endforeach; ?>
              </select>
            </div>
            <label class="rp-date-filter"><span>From</span><input type="date" name="from" value="<?php echo vs_e($fromDate); ?>" aria-label="From date" onchange="this.form.submit()"></label>
            <label class="rp-date-filter"><span>To</span><input type="date" name="to" value="<?php echo vs_e($toDate); ?>" aria-label="To date" onchange="this.form.submit()"></label>
            <div class="rp-search"><i class="bi bi-search" aria-hidden="true"></i><input type="search" name="q" id="rpSearch" value="<?php echo vs_e($queryText); ?>" placeholder="Search reports..." aria-label="Search reports"></div>
            <button type="submit" class="rp-toolbar-button"><i class="bi bi-search" aria-hidden="true"></i> Apply</button>
            <button type="submit" name="export" value="csv" class="rp-toolbar-button rp-csv"><i class="bi bi-download" aria-hidden="true"></i> Export CSV</button>
            <a class="rp-toolbar-button rp-csv" href="reported.php?status=open&amp;type=all&amp;sort=newest"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Reset filters</a>
          </form>

          <section class="rp-card" aria-label="Reported videos and shorts">
            <?php if (!$groups): ?>
              <p class="rp-empty mb-0">Nothing here. No <?php echo $status === 'open' ? 'open ' : ''; ?>reports<?php echo $type !== 'all' ? ' for ' . ($type === 'short' ? 'shorts' : 'videos') : ''; ?>.</p>
            <?php else: ?>
            <?php if ($hasOpenGroups): ?>
            <div class="rp-bulkbar">
              <form id="bulkResolveForm" method="post" action="<?php echo vs_e($qs([])); ?>" onsubmit="return confirm('Resolve reports for the selected content? The content stays online and report history is kept.');">
                <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
                <input type="hidden" name="action" value="bulk_resolve">
                <button type="submit" id="bulkResolveButton" class="rp-toolbar-button" disabled><i class="bi bi-check2-all" aria-hidden="true"></i> Resolve selected <span id="bulkResolveCount">(0)</span></button>
              </form>
              <span>Select open reports below; resolved reports remain in history.</span>
            </div>
            <?php endif; ?>
            <div class="rp-scroll">
            <table class="rp-table">
              <colgroup><col style="width:4%"><col style="width:9%"><col style="width:21%"><col style="width:14%"><col style="width:13%"><col style="width:12%"><col style="width:12%"><col style="width:15%"></colgroup>
              <thead>
                <tr><th class="rp-check-cell"><?php if ($hasOpenGroups): ?><input type="checkbox" id="rpSelectAll" aria-label="Select all open reports"><?php endif; ?></th><th>Type</th><th>Reported Content</th><th>Reason</th><th>Reported By</th><th>Date</th><th>Status</th><th class="t-act">Actions</th></tr>
              </thead>
              <?php foreach ($groups as $g):
                  $info = $g['info'];
                  $isOpen = $g['open'] > 0;
                  $isShort = $g['type'] === 'short';
                  $gid = substr(hash('sha256', $g['table'] . '|' . $g['id']), 0, 12);
                  $first = $g['reports'][0];
                  $firstBy = (string)$first['reporter'];
                  $moreBy = count($g['reports']) - 1;
                  [$d1, $d2] = $repWhen((string)$g['last']);
                  $title = $info ? (string)$info['title'] : 'Removed or not found';
                  $who = $info && $info['who'] !== '' ? (string)$info['who'] : '';
                  $siteUrl = '../' . ($isShort ? 'shorts' : 'watch') . '.php?id=' . urlencode((string)$g['id']);
                  if ($isOpen && $g['assigned_to'] !== '') { $stClass = 'review'; $stLabel = 'Under Review'; }
                  elseif ($isOpen) { $stClass = 'pending'; $stLabel = 'Pending'; }
                  elseif ((string)$g['status'] === 'removed') { $stClass = 'removed'; $stLabel = 'Removed'; }
                  else { $stClass = 'done'; $stLabel = (string)$g['status'] === 'dismissed' ? 'Resolved' : ucfirst((string)$g['status']); }
                  $itemNotes = $notesByContent[$g['table'] . '|' . $g['id']] ?? [];
                  [$ageHours, $ageLabel, $urgencyLevel, $urgencyLabel] = $repAge((string)$g['oldest'], count($g['reports']));
                  $reasonKeys = array_keys($g['reasons']);
                  $firstReasonKey = (string)$reasonKeys[0];
                  $firstReason = (string)($reasons[$firstReasonKey] ?? $firstReasonKey);
                  $moreReasons = count($reasonKeys) - 1;
                  $searchParts = [$title, $who, $g['id']];
                  foreach ($g['reports'] as $searchReport) {
                      $searchParts[] = $searchReport['reporter'];
                      $searchParts[] = $reasons[$searchReport['reason']] ?? $searchReport['reason'];
                      $searchParts[] = $searchReport['details'];
                  }
                  $searchData = mb_strtolower(implode(' ', array_map('strval', $searchParts)), 'UTF-8');
              ?>
              <tbody class="rp-group" data-search="<?php echo vs_e($searchData); ?>">
                <tr class="rp-main">
                  <td class="rp-check-cell"><?php if ($isOpen): ?><input class="rp-select" type="checkbox" form="bulkResolveForm" name="selected[]" value="<?php echo vs_e(json_encode([$g['table'], (string)$g['id']], JSON_UNESCAPED_SLASHES)); ?>" aria-label="Select reports for <?php echo vs_e($title); ?>"><?php endif; ?></td>
                  <td><span class="rp-type <?php echo $isShort ? 'short' : 'video'; ?>"><i class="bi <?php echo $isShort ? 'bi-lightning-charge-fill' : 'bi-play-fill'; ?>" aria-hidden="true"></i><?php echo $isShort ? 'Short' : 'Video'; ?></span></td>
                  <td>
                    <div class="rp-content-cell">
                      <?php $thumb = vsr_thumb($pdo, (string)$g['table'], (string)$g['id'], $isShort); ?>
                      <a class="rp-thumb"<?php echo !empty($thumb['why']) ? ' title="' . vs_e($thumb['why']) . '"' : ''; ?><?php echo $info ? ' href="' . vs_e($siteUrl) . '" target="_blank" rel="noopener"' : ''; ?>><?php if ($thumb['type'] === 'video'): ?><video src="<?php echo vs_e($thumb['src']); ?>#t=0.6" muted playsinline preload="metadata" onerror="var i=document.createElement('img');i.alt='';i.src='<?php echo vs_e(vsr_placeholder($isShort)); ?>';this.replaceWith(i);"></video><?php else: ?><img src="<?php echo vs_e($thumb['src']); ?>" alt="" loading="lazy" onerror="this.onerror=null;this.src='<?php echo vs_e(vsr_placeholder($isShort)); ?>';"><?php endif; ?></a>
                      <div class="rp-content-copy">
                        <?php if ($info): ?><a class="rp-title" href="<?php echo vs_e($siteUrl); ?>" target="_blank" rel="noopener"><?php echo vs_e($title); ?></a><?php else: ?><span class="rp-title">Removed or not found</span><?php endif; ?>
                        <div class="rp-sub"><?php echo $who !== '' ? 'by ' . vs_e($who) : 'ID ' . vs_e($g['id']); ?></div>
                      </div>
                    </div>
                  </td>
                  <td>
                    <div class="rp-reason-cell">
                      <span class="rp-rdot"><i class="bi bi-exclamation-lg" aria-hidden="true"></i></span>
                      <div class="rp-rtext"><?php echo vs_e($firstReason); ?><?php if ($moreReasons > 0): ?><span class="rp-rmore">+<?php echo $moreReasons; ?> more</span><?php endif; ?></div>
                    </div>
                  </td>
                  <td>
                    <div class="rp-by">
                      <img src="<?php echo vs_e(avatar_url($firstBy)); ?>" alt="" onerror="this.onerror=null;this.src='<?php echo vs_e($repLetter($firstBy)); ?>';">
                      <span><?php echo vs_e($firstBy); ?><?php if ($moreBy > 0): ?><small>+<?php echo $moreBy; ?></small><?php endif; ?></span>
                    </div>
                  </td>
                  <td><div class="rp-date"><i class="bi bi-calendar3" aria-hidden="true"></i><div><?php echo vs_e($d1); ?><small><?php echo vs_e($d2); ?></small></div></div><small class="rp-age"><?php echo vs_e($ageLabel); ?></small></td>
                  <td><div class="rp-status-stack"><span class="rp-status <?php echo $stClass; ?>"><?php echo vs_e($stLabel); ?></span><span class="rp-urgency <?php echo vs_e($urgencyLevel); ?>"><?php echo vs_e($urgencyLabel); ?></span></div></td>
                  <td>
                    <div class="rp-acts">
                      <?php if ($isOwner): ?><button type="button" class="rp-icon" data-detail="rpd-<?php echo vs_e($gid); ?>" title="Reports, assign and notes" aria-label="Reports, assign and notes" aria-expanded="false"><i class="bi bi-sliders" aria-hidden="true"></i></button><?php endif; ?>
                      <div class="rp-act-stack">
                        <?php if ($info): ?><a class="rp-act" href="<?php echo vs_e($siteUrl); ?>" target="_blank" rel="noopener" title="View on the site">View</a><?php endif; ?>
                        <?php if ($isOpen): ?>
                        <form method="post" action="<?php echo vs_e($qs([])); ?>">
                          <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>"><input type="hidden" name="action" value="dismiss">
                          <input type="hidden" name="table" value="<?php echo vs_e($g['table']); ?>"><input type="hidden" name="id" value="<?php echo vs_e($g['id']); ?>">
                          <button type="submit" class="rp-act" title="Resolve reports (the content stays online)" aria-label="Resolve">Resolve</button>
                        </form>
                        <?php endif; ?>
                      </div>
                    </div>
                  </td>
                </tr>
                <?php if ($isOwner): ?><tr class="rp-detail" id="rpd-<?php echo vs_e($gid); ?>" hidden>
                  <td colspan="8">
                    <div class="rp-detail-grid">
                      <div>
                        <h3><?php echo count($g['reports']); ?> report<?php echo count($g['reports']) === 1 ? '' : 's'; ?> on this <?php echo $isShort ? 'short' : 'video'; ?> <span class="muted">&middot; ID <?php echo vs_e($g['id']); ?></span></h3>
                        <?php foreach ($g['reports'] as $r): $rn = (string)$r['reporter']; $rOpen = $r['status'] === 'open'; ?>
                          <div class="rp-one">
                            <img src="<?php echo vs_e(avatar_url($rn)); ?>" alt="" onerror="this.onerror=null;this.src='<?php echo vs_e($repLetter($rn)); ?>';">
                            <div>
                              <strong><?php echo vs_e($rn); ?></strong> <span class="muted">&middot; <?php echo vs_e(vs_ago($r['created_at'])); ?><?php echo $rOpen ? '' : ', ' . vs_e($r['status']); ?></span><br>
                              <span class="rp-reason <?php echo vsr_reason_class((string)$r['reason']); ?>"><?php echo vs_e($reasons[$r['reason']] ?? $r['reason']); ?></span>
                              <?php if ($r['details'] !== ''): ?><div class="muted mt-1">&ldquo;<?php echo vs_e($r['details']); ?>&rdquo;</div><?php endif; ?>
                            </div>
                          </div>
                        <?php endforeach; ?>
                      </div>
                      <div>
                        <h3>Assigned to</h3>
                        <?php if ($isOpen): ?>
                          <form method="post" action="<?php echo vs_e($qs([])); ?>">
                            <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>"><input type="hidden" name="action" value="assign">
                            <input type="hidden" name="table" value="<?php echo vs_e($g['table']); ?>"><input type="hidden" name="id" value="<?php echo vs_e($g['id']); ?>">
                            <select name="assigned_to" id="assignee-<?php echo vs_e($gid); ?>" aria-label="Assign to an admin">
                              <option value="">Unassigned</option>
                              <?php foreach ($admins as $adminName): ?>
                                <option value="<?php echo vs_e($adminName); ?>"<?php echo strcasecmp($g['assigned_to'], $adminName) === 0 ? ' selected' : ''; ?>><?php echo vs_e($adminName); ?></option>
                              <?php endforeach; ?>
                            </select>
                            <button type="submit" class="rp-mini">Assign</button>
                          </form>
                        <?php elseif ($g['assigned_to'] !== ''): ?>
                          <p class="muted mb-0">Assigned to <?php echo vs_e($g['assigned_to']); ?></p>
                        <?php else: ?>
                          <p class="muted mb-0">Not assigned.</p>
                        <?php endif; ?>
                        <?php if ($isOpen && $info): ?>
                          <form method="post" action="<?php echo vs_e($qs([])); ?>" class="mt-3" onsubmit="return confirm('Remove this <?php echo $isShort ? 'short' : 'video'; ?> from the site? This cannot be undone.');">
                            <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>"><input type="hidden" name="action" value="remove">
                            <input type="hidden" name="table" value="<?php echo vs_e($g['table']); ?>"><input type="hidden" name="id" value="<?php echo vs_e($g['id']); ?>">
                            <button type="submit" class="rp-mini rp-remove"><i class="bi bi-trash-fill" aria-hidden="true"></i> Remove content</button>
                          </form>
                        <?php endif; ?>
                      </div>
                      <div>
                        <h3>Internal notes<?php echo $itemNotes ? ' (' . count($itemNotes) . ')' : ''; ?></h3>
                        <?php if ($itemNotes): ?>
                          <div class="report-notes">
                            <?php foreach ($itemNotes as $note): ?>
                              <div class="report-note"><div class="report-note-meta"><?php echo vs_e($note['admin']); ?> &middot; <?php echo vs_e(vs_ago($note['created_at'])); ?></div><?php echo vs_e($note['note']); ?></div>
                            <?php endforeach; ?>
                          </div>
                        <?php else: ?>
                          <p class="muted">No internal notes yet.</p>
                        <?php endif; ?>
                        <form method="post" action="<?php echo vs_e($qs([])); ?>">
                          <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>"><input type="hidden" name="action" value="add_note">
                          <input type="hidden" name="table" value="<?php echo vs_e($g['table']); ?>"><input type="hidden" name="id" value="<?php echo vs_e($g['id']); ?>">
                          <textarea id="note-<?php echo vs_e($gid); ?>" name="note" rows="2" maxlength="2000" placeholder="Visible only to admins" aria-label="Add internal note"></textarea>
                          <button type="submit" class="rp-mini">Save note</button>
                        </form>
                      </div>
                    </div>
                  </td>
                </tr><?php endif; ?>
              </tbody>
              <?php endforeach; ?>
            </table>
            </div>
            <p class="rp-empty" id="rpNone" hidden>No reports match your search.</p>
            <div class="rp-foot"><span id="rpInfo"></span><div class="rp-pager" id="rpPager"></div></div>
            <?php endif; ?>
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
    var groups = Array.prototype.slice.call(document.querySelectorAll('tbody.rp-group'));
    if (!groups.length) { return; }
    var info = document.getElementById('rpInfo'), pager = document.getElementById('rpPager'), none = document.getElementById('rpNone');
    var search = document.getElementById('rpSearch'), per = 5, page = 1;
    var selectAll = document.getElementById('rpSelectAll');
    var bulkButton = document.getElementById('bulkResolveButton');
    var bulkCount = document.getElementById('bulkResolveCount');
    function updateSelection() {
      var selected = 0, visible = [];
      groups.forEach(function (g) {
        var checkbox = g.querySelector('.rp-select');
        if (!checkbox) { return; }
        if (checkbox.checked) { selected++; }
        if (!g.hidden) { visible.push(checkbox); }
      });
      if (bulkButton) { bulkButton.disabled = selected === 0; }
      if (bulkCount) { bulkCount.textContent = '(' + selected + ')'; }
      if (selectAll) {
        var checkedVisible = visible.filter(function (checkbox) { return checkbox.checked; }).length;
        selectAll.checked = visible.length > 0 && checkedVisible === visible.length;
        selectAll.indeterminate = checkedVisible > 0 && checkedVisible < visible.length;
      }
    }
    function addButton(html, target, on, off, label) {
      var b = document.createElement('button');
      b.type = 'button';
      b.innerHTML = html;
      if (label) { b.setAttribute('aria-label', label); }
      if (on) { b.className = 'on'; }
      if (off) { b.disabled = true; }
      b.addEventListener('click', function () { page = target; render(); });
      pager.appendChild(b);
    }
    function render() {
      var term = (search.value || '').toLowerCase().trim();
      var match = groups.filter(function (g) { return g.dataset.search.indexOf(term) > -1; });
      var pages = Math.max(1, Math.ceil(match.length / per));
      if (page > pages) { page = pages; }
      var from = (page - 1) * per, shown = 0;
      groups.forEach(function (g) { g.hidden = true; });
      match.forEach(function (g, i) { if (i >= from && i < from + per) { g.hidden = false; shown++; } });
      updateSelection();
      none.hidden = match.length !== 0;
      info.textContent = match.length ? 'Showing ' + (from + 1) + ' to ' + (from + shown) + ' of ' + match.length + ' reports' : '';
      pager.innerHTML = '';
      if (match.length) {
        var start = Math.max(1, Math.min(page - 2, pages - 4)), end = Math.min(pages, start + 4);
        for (var p = start; p <= end; p++) { addButton(String(p), p, p === page, false, 'Page ' + p); }
        addButton('<i class="bi bi-chevron-left" aria-hidden="true"></i>', page - 1, false, page === 1, 'Previous page');
        addButton('<i class="bi bi-chevron-right" aria-hidden="true"></i>', page + 1, false, page === pages, 'Next page');
      }
    }
    search.addEventListener('input', function () {
      page = 1;
      groups.forEach(function (g) {
        var checkbox = g.querySelector('.rp-select');
        if (checkbox) { checkbox.checked = false; }
      });
      render();
    });
    if (selectAll) {
      selectAll.addEventListener('change', function () {
        groups.forEach(function (g) {
          var checkbox = g.querySelector('.rp-select');
          if (checkbox && !g.hidden) { checkbox.checked = selectAll.checked; }
        });
        updateSelection();
      });
    }
    document.addEventListener('change', function (e) {
      if (e.target && e.target.classList && e.target.classList.contains('rp-select')) { updateSelection(); }
    });
    document.addEventListener('click', function (e) {
      var b = e.target.closest ? e.target.closest('[data-detail]') : null;
      if (!b) { return; }
      var row = document.getElementById(b.getAttribute('data-detail'));
      if (!row) { return; }
      row.hidden = !row.hidden;
      b.setAttribute('aria-expanded', row.hidden ? 'false' : 'true');
    });
    render();
  })();
  </script>
</body>

</html>