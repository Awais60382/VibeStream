<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/admin-permissions.php';
vs_admin_enforce_route();
if (empty($_SESSION['AdminSession'])) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/ui_helpers.php';
require_once __DIR__ . '/owner-guard.php';
require_once __DIR__ . '/admin-alert-store.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('The failed sign-in history is unavailable.');
}

try {
    $isOwner = vs_is_owner($pdo);
} catch (Throwable $error) {
    error_log('Failed admin login owner check failed: ' . $error->getMessage());
    http_response_code(500);
    exit('Owner access could not be verified.');
}
if (!$isOwner) {
    http_response_code(403);
    exit('This page is available to the site owner only.');
}

/* ---------- CSRF + Clear Logs (POST) ---------- */
if (empty($_SESSION['fal_csrf'])) {
    $_SESSION['fal_csrf'] = bin2hex(random_bytes(32));
}
$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_logs') {
    $token = (string)($_POST['csrf'] ?? '');
    if (hash_equals($_SESSION['fal_csrf'], $token)) {
        try {
            vs_admin_alerts_ensure($pdo);
            $pdo->exec("DELETE FROM admin_alerts WHERE kind = 'admin_login_failed'");
            $_SESSION['fal_flash'] = 'Failed login logs were cleared.';
        } catch (Throwable $error) {
            error_log('Failed admin login clear failed: ' . $error->getMessage());
            $_SESSION['fal_flash'] = 'Logs could not be cleared. Please try again.';
        }
    } else {
        $_SESSION['fal_flash'] = 'Security token expired. Please try again.';
    }
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}
if (!empty($_SESSION['fal_flash'])) {
    $flash = (string)$_SESSION['fal_flash'];
    unset($_SESSION['fal_flash']);
}

/* ---------- Filters ---------- */
$range = (string)($_GET['range'] ?? '7d');
if (!in_array($range, ['1d', '7d', '30d', 'all'], true)) {
    $range = '7d';
}
$rangeSql = [
    '1d' => ' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)',
    '7d' => ' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)',
    '30d' => ' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)',
    'all' => '',
][$range] ?? ' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
$search = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$errorMessage = '';
$rows = [];
$total = 0;
$pages = 1;
$allCount = 0;
$dayCount = 0;
$weekCount = 0;
$flaggedIps = 0;

$parseAttempt = static function (array $row): array {
    $message = (string)($row['message'] ?? '');
    $title = (string)($row['title'] ?? '');
    $text = trim($message !== '' ? $message : $title);

    $account = 'Unknown account';
    $ip = 'Unknown';

    if (preg_match('/(?:attempt for|sign-in for|login for|account)\s+(.+?)\s+(?:failed|from)\s+(?:from\s+)?(?:IP\s+)?([^\s\.]+)?/i', $text, $matches)) {
        $account = trim($matches[1]) ?: 'Unknown account';
    } elseif (preg_match('/A sign-in attempt for (.+?) failed/i', $text, $matches)) {
        $account = trim($matches[1]) ?: 'Unknown account';
    }

    if (preg_match('/\b(?:IP(?: address)?\s*[:=]?\s*|from\s+)([0-9a-f:.]+)\b/i', $text, $matches)) {
        $ip = trim($matches[1]) ?: 'Unknown';
    } elseif (preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\b|\b(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}\b/i', $text, $matches)) {
        $ip = trim($matches[0]) ?: 'Unknown';
    }

    return [$account, $ip];
};

try {
    vs_admin_alerts_ensure($pdo);
    $searchSql = '';
    $args = [];
    if ($search !== '') {
        $searchSql = ' AND (message LIKE :message_search OR title LIKE :title_search)';
        $args[':message_search'] = '%' . $search . '%';
        $args[':title_search'] = '%' . $search . '%';
    }

    $count = $pdo->prepare(
        "SELECT COUNT(*) FROM admin_alerts WHERE kind = 'admin_login_failed'{$rangeSql}{$searchSql}"
    );
    $count->execute($args);
    $total = (int)$count->fetchColumn();

    $allCount = (int)$pdo->query("SELECT COUNT(*) FROM admin_alerts WHERE kind = 'admin_login_failed'")->fetchColumn();
    $dayCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM admin_alerts WHERE kind = 'admin_login_failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)"
    )->fetchColumn();
    $weekCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM admin_alerts WHERE kind = 'admin_login_failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"
    )->fetchColumn();

    // "Flagged IPs": IPs with 3+ failures in the selected range (no block list exists in this table).
    $uniqueList = $pdo->query(
        "SELECT title, message, created_at FROM admin_alerts WHERE kind = 'admin_login_failed'{$rangeSql}"
    )->fetchAll(PDO::FETCH_ASSOC);
    $ipHits = [];
    foreach ($uniqueList as $uniqueRow) {
        [, $uniqueIp] = $parseAttempt($uniqueRow);
        if ($uniqueIp !== '' && $uniqueIp !== 'Unknown') {
            $key = mb_strtolower($uniqueIp);
            $ipHits[$key] = ($ipHits[$key] ?? 0) + 1;
        }
    }
    $flaggedIps = count(array_filter($ipHits, static fn($n) => $n >= 3));

    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;
    $list = $pdo->prepare(
        "SELECT id, title, message, created_at
         FROM admin_alerts
         WHERE kind = 'admin_login_failed'{$rangeSql}{$searchSql}
         ORDER BY created_at DESC, id DESC
         LIMIT {$perPage} OFFSET {$offset}"
    );
    $list->execute($args);
    $rows = $list->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $error) {
    error_log('Failed admin login history could not be loaded: ' . $error->getMessage());
    $errorMessage = 'Failed sign-in history could not be loaded. Please try again later.';
}

$queryString = static function (array $replace = []) use ($range, $search): string {
    $params = array_merge(['range' => $range, 'q' => $search], $replace);
    return '?' . http_build_query(array_filter($params, static fn($value) => $value !== ''));
};
$formatDate = static function (string $date): string {
    $timestamp = strtotime($date);
    return $timestamp ? date('M j, Y – g:i A', $timestamp) : 'Time unavailable';
};

include __DIR__ . '/header.php';
?>
<style>
  .fal-page,.fal-dialog{--red:#ff1f2d;--red-d:#b50d16;--red-rgb:255,31,45;--c-card:#0e0608;--c-text:#fff;--c-muted:#c9a3a6;--c-line:rgba(255,31,45,.55);--c-row:rgba(255,255,255,.07)}
  .fal-page{max-width:1500px;margin:0 auto;color:var(--c-text)}
  html[data-theme="light"] .fal-page,html[data-bs-theme="light"] .fal-page,html[data-theme="light"] .fal-dialog,html[data-bs-theme="light"] .fal-dialog{--c-card:#fff;--c-text:#1a0507;--c-muted:#7a4a4e;--c-line:rgba(214,20,32,.45);--c-row:rgba(0,0,0,.08)}
  .fal-page *{box-sizing:border-box}

  /* Hero */
  .fal-hero{position:relative;overflow:hidden;display:flex;align-items:center;gap:22px;padding:22px 26px;border-radius:18px;border:1px solid var(--c-line);background:radial-gradient(circle at 92% 40%,rgba(var(--red-rgb),.38),transparent 38%),linear-gradient(115deg,rgba(var(--red-rgb),.22),rgba(10,4,6,.96) 55%)}
  html[data-theme="light"] .fal-hero,html[data-bs-theme="light"] .fal-hero{background:linear-gradient(115deg,rgba(var(--red-rgb),.14),#fff 60%)}
  .fal-shield{flex:0 0 84px;width:84px;height:96px;display:grid;place-items:center;font-size:3.4rem;color:var(--red);filter:drop-shadow(0 0 16px rgba(var(--red-rgb),.8))}
  .fal-hero h1{margin:0;font-size:clamp(26px,3vw,42px);font-weight:800;letter-spacing:-.02em;color:var(--c-text)}
  .fal-hero p{margin:6px 0 0;color:var(--c-text);opacity:.85;font-size:17px}
  .fal-art{position:absolute;right:0;top:0;bottom:0;width:380px;pointer-events:none}
  .fal-hood{position:absolute;right:150px;bottom:-34px;height:190px;width:auto;filter:drop-shadow(0 0 22px rgba(var(--red-rgb),.55))}
  .fal-hood .eye{fill:var(--red);filter:drop-shadow(0 0 4px #ff1f2d)}
  .fal-tri{position:absolute;right:34px;top:50%;width:112px;height:auto;transform:translateY(-50%);filter:drop-shadow(0 0 12px rgba(var(--red-rgb),.95))}

  /* Stats */
  .fal-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin:18px 0}
  .fal-stat{display:flex;align-items:center;gap:16px;padding:16px 18px;border-radius:16px;border:1px solid rgba(var(--red-rgb),.28);background:linear-gradient(135deg,rgba(var(--red-rgb),.1),var(--c-card) 70%)}
  .fal-stat:first-child{border-color:var(--c-line);box-shadow:0 0 22px -10px rgba(var(--red-rgb),.9)}
  .fal-stat-icon{flex:0 0 62px;width:62px;height:62px;display:grid;place-items:center;border-radius:50%;background:radial-gradient(circle,rgba(var(--red-rgb),.22),rgba(var(--red-rgb),.06));color:var(--red);font-size:1.9rem}
  .fal-stat span.l{display:block;color:var(--c-text);font-size:.98rem}
  .fal-stat strong{display:block;margin-top:2px;font-size:2.3rem;line-height:1.05;font-weight:800;color:var(--c-text)}

  /* Panel */
  .fal-panel{border:1px solid var(--c-line);border-radius:18px;background:var(--c-card);box-shadow:0 0 28px -14px rgba(var(--red-rgb),.9);padding:18px 22px}
  .fal-bar{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px}
  .fal-bar h2{display:flex;align-items:center;gap:14px;margin:0 auto 0 0;font-size:1.35rem;font-weight:700;color:var(--c-text)}
  .fal-bar h2 i{color:var(--red);font-size:1.8rem}
  .fal-bar form{display:flex;align-items:center;gap:10px;margin:0;flex-wrap:wrap}
  .fal-ctl{position:relative;display:inline-flex;align-items:center;gap:10px;height:44px;padding:0 16px;border-radius:10px;border:1px solid var(--c-line);background:transparent;color:var(--c-text);font-size:15px;cursor:pointer}
  .fal-ctl:hover{background:rgba(var(--red-rgb),.12)}
  .fal-ctl:focus-within{box-shadow:0 0 0 2px var(--red)}
  .fal-ctl select{appearance:none;-webkit-appearance:none;background:transparent;border:0;outline:0;color:inherit;font-weight:600;font-size:15px;cursor:pointer;padding-right:22px}
  .fal-ctl select option{color:#111;background:#fff}
  .fal-ctl.sel::after{content:'';position:absolute;right:14px;top:50%;width:7px;height:7px;border-right:2px solid currentColor;border-bottom:2px solid currentColor;transform:translateY(-70%) rotate(45deg);pointer-events:none}
  .fal-ctl input[type=search]{background:transparent;border:0;outline:0;color:var(--c-text);width:190px;font-size:15px}
  .fal-ctl input::placeholder{color:var(--c-muted)}
  button.fal-ctl{font-family:inherit}

  /* Table */
  .fal-table-wrap{overflow-x:auto;border-radius:12px}
  .fal-table{width:100%;min-width:760px;border-collapse:collapse}
  .fal-table th{padding:16px;text-align:left;font-size:16px;font-weight:700;color:#fff;background:linear-gradient(90deg,#7a0b12,#4a070b);border-right:1px solid rgba(255,255,255,.12)}
  .fal-table th:last-child{border-right:0}
  .fal-table td{padding:12px 16px;vertical-align:middle;border-bottom:1px solid var(--c-row);font-size:16px}
  .fal-table tbody tr:nth-child(even){background:rgba(255,255,255,.03)}
  .fal-table tbody tr:hover{background:rgba(var(--red-rgb),.1)}
  .fal-table tbody tr:last-child td{border-bottom:0}
  .fal-table .fal-num{width:60px}
  .fal-table .fal-c{text-align:center}
  .fal-ip{font-variant-numeric:tabular-nums}
  .fal-user{overflow-wrap:anywhere}
  .fal-badge{display:inline-block;min-width:80px;padding:6px 16px;border-radius:999px;background:linear-gradient(135deg,#ff2a32,#c4101a);color:#fff;font-weight:600;font-size:15px;text-align:center;box-shadow:0 0 12px rgba(var(--red-rgb),.5)}
  .fal-view{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-width:110px;padding:7px 14px;border-radius:8px;border:1px solid var(--red);background:transparent;color:var(--red);font-weight:600;font-size:15px;cursor:pointer;transition:background .18s,box-shadow .18s}
  .fal-view:hover{background:rgba(var(--red-rgb),.18);box-shadow:0 0 14px rgba(var(--red-rgb),.55)}
  .fal-empty{padding:46px 18px;text-align:center}
  .fal-empty i{display:block;margin-bottom:10px;color:var(--red);font-size:2rem}
  .fal-empty span{display:block;margin-top:5px;color:var(--c-muted);font-size:.9rem}

  .fal-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding-top:18px;color:var(--c-text);font-size:16px}
  .fal-pager{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
  .fal-pager a,.fal-pager span{display:grid;place-items:center;min-width:42px;height:42px;padding:0 8px;border-radius:8px;border:1px solid var(--c-line);background:transparent;color:var(--c-text);font-weight:600;text-decoration:none}
  .fal-pager a:hover{background:rgba(var(--red-rgb),.18);color:var(--c-text);text-decoration:none}
  .fal-pager .is-current{background:var(--red);border-color:var(--red);color:#fff;box-shadow:0 0 14px rgba(var(--red-rgb),.7)}
  .fal-pager .is-disabled{opacity:.4}
  .fal-pager .fal-gap{border:0;min-width:20px}
  .fal-alert{margin:0 0 16px;padding:14px 18px;border-radius:14px;border:1px solid rgba(255,176,32,.5);background:rgba(255,176,32,.1);color:var(--c-text)}
  .fal-alert.ok{border-color:rgba(34,229,138,.5);background:rgba(34,229,138,.1)}

  /* Dialog */
  .fal-dialog{position:fixed;inset:0;margin:auto;height:fit-content;max-height:90vh;overflow:auto;width:min(520px,92vw);padding:22px;border:1px solid var(--c-line);border-radius:18px;background:var(--c-card);color:var(--c-text);box-shadow:0 0 40px -8px rgba(var(--red-rgb),.7)}
  .fal-dialog::backdrop{background:rgba(10,0,2,.75)}
  .fal-dialog-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px}
  .fal-dialog-head h2{margin:0;padding:0;background:none;color:var(--c-text);font-size:1.2rem;font-weight:700}
  .fal-dialog button.fal-close{padding:7px 14px;border-radius:10px;border:1px solid var(--c-line);background:transparent;color:var(--c-text);cursor:pointer}
  .fal-dl{display:grid;gap:10px;margin:0}
  .fal-dl div{padding:10px 12px;border-radius:10px;background:rgba(var(--red-rgb),.1)}
  .fal-dl dt{color:var(--c-muted);font-size:.75rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase}
  .fal-dl dd{margin:3px 0 0;overflow-wrap:anywhere}

  @media(max-width:1100px){.fal-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.fal-art{display:none}}
  @media(max-width:700px){
    .fal-hero{padding:16px}.fal-shield{flex-basis:56px;width:56px;font-size:2.4rem}
    .fal-stats{grid-template-columns:1fr}
    .fal-panel{padding:14px}.fal-bar form{width:100%}.fal-ctl{flex:1}.fal-ctl input[type=search]{width:100%}
  }
</style>

<?php
$rangeLabels = ['1d' => 'Last 24 Hours', '7d' => 'Last 7 Days', '30d' => 'Last 30 Days', 'all' => 'All time'];
$pageWindow = [];
for ($p = 1; $p <= $pages; $p++) {
    if ($p === 1 || $p === $pages || abs($p - $page) <= 1 || ($page <= 3 && $p <= 3) || ($page >= $pages - 2 && $p >= $pages - 2)) {
        $pageWindow[] = $p;
    }
}
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-content">
  <div class="container-fluid px-3 px-lg-4 py-4 fal-page">
    <section class="fal-hero">
      <span class="fal-shield" aria-hidden="true"><i class="bi bi-shield-lock-fill"></i></span>
      <div>
        <h1>Failed Admin Logins</h1>
        <p>Track and monitor unauthorized login attempts</p>
      </div>
      <div class="fal-art" aria-hidden="true">
        <svg class="fal-hood" viewBox="0 0 200 200"><path d="M100 8C60 8 34 44 32 90c-2 30-12 62-28 110h192c-16-48-26-80-28-110C166 44 140 8 100 8Z" fill="#0b0405" stroke="rgba(255,31,45,.55)" stroke-width="2"/><ellipse cx="100" cy="96" rx="38" ry="50" fill="#000"/><ellipse class="eye" cx="86" cy="94" rx="7" ry="3"/><ellipse class="eye" cx="114" cy="94" rx="7" ry="3"/></svg>
        <svg class="fal-tri" viewBox="0 0 120 108"><path d="M60 10 112 98H8Z" fill="rgba(255,31,45,.08)" stroke="#ff1f2d" stroke-width="10" stroke-linejoin="round"/><rect x="55.5" y="38" width="9" height="30" rx="4.5" fill="#ff1f2d"/><circle cx="60" cy="81" r="5.5" fill="#ff1f2d"/></svg>
      </div>
    </section>

    <section class="fal-stats" aria-label="Failed sign-in summary">
      <article class="fal-stat"><span class="fal-stat-icon"><i class="bi bi-shield-fill-x" aria-hidden="true"></i></span><div><span class="l">Total Failed Logins</span><strong><?= number_format($allCount) ?></strong></div></article>
      <article class="fal-stat"><span class="fal-stat-icon"><i class="bi bi-calendar3" aria-hidden="true"></i></span><div><span class="l">Last 24 Hours</span><strong><?= number_format($dayCount) ?></strong></div></article>
      <article class="fal-stat"><span class="fal-stat-icon"><i class="bi bi-clock" aria-hidden="true"></i></span><div><span class="l">Last 7 Days</span><strong><?= number_format($weekCount) ?></strong></div></article>
      <article class="fal-stat"><span class="fal-stat-icon"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i></span><div><span class="l">Flagged IPs</span><strong><?= number_format($flaggedIps) ?></strong></div></article>
    </section>

    <?php if ($flash !== ''): ?>
      <div class="fal-alert ok" role="status"><?= $e($flash) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage !== ''): ?>
      <div class="fal-alert" role="alert"><?= $e($errorMessage) ?></div>
    <?php endif; ?>

    <section class="fal-panel" aria-label="Failed login attempts">
      <div class="fal-bar">
        <h2><i class="bi bi-list-ul" aria-hidden="true"></i>Failed Login Attempts</h2>
        <form method="get">
          <label class="fal-ctl"><i class="bi bi-search" aria-hidden="true"></i>
            <input type="search" name="q" value="<?= $e($search) ?>" placeholder="Search..." aria-label="Search failed sign-ins">
          </label>
          <label class="fal-ctl sel">
            <select name="range" aria-label="Time range" onchange="this.form.submit()">
              <?php foreach ($rangeLabels as $value => $label): ?><option value="<?= $e($value) ?>"<?= $range === $value ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
            </select>
          </label>
        </form>
        <form method="post" onsubmit="return confirm('Delete all failed admin login logs? This cannot be undone.');">
          <input type="hidden" name="action" value="clear_logs">
          <input type="hidden" name="csrf" value="<?= $e($_SESSION['fal_csrf']) ?>">
          <button class="fal-ctl" type="submit"><i class="bi bi-trash3" aria-hidden="true"></i>Clear Logs</button>
        </form>
      </div>

      <?php if (!$rows && $errorMessage === ''): ?>
        <div class="fal-empty"><i class="bi bi-shield-check" aria-hidden="true"></i><strong>No failed admin sign-ins found</strong><span>Try a wider time range, or check back if a sign-in fails.</span></div>
      <?php elseif ($rows): ?>
        <div class="fal-table-wrap">
          <table class="fal-table">
            <thead><tr><th class="fal-num" scope="col">#</th><th scope="col">Username</th><th scope="col">IP Address</th><th scope="col">Attempt Time</th><th class="fal-c" scope="col">Status</th><th class="fal-c" scope="col">Action</th></tr></thead>
            <tbody>
              <?php foreach ($rows as $i => $row):
                [$account, $ip] = $parseAttempt($row);
                $messageText = trim((string)($row['message'] ?? '')) !== '' ? trim((string)$row['message']) : trim((string)($row['title'] ?? ''));
                $timeText = $formatDate((string)$row['created_at']);
                $timestamp = strtotime((string)$row['created_at']);
              ?>
                <tr>
                  <td class="fal-num"><?= number_format(($page - 1) * $perPage + $i + 1) ?></td>
                  <td class="fal-user"><?= $e($account) ?></td>
                  <td class="fal-ip"><?= $e($ip) ?></td>
                  <td><time datetime="<?= $e(date(DATE_ATOM, $timestamp ?: time())) ?>"><?= $e($timeText) ?></time></td>
                  <td class="fal-c"><span class="fal-badge">Failed</span></td>
                  <td class="fal-c"><button type="button" class="fal-view" data-account="<?= $e($account) ?>" data-ip="<?= $e($ip) ?>" data-time="<?= $e($timeText) ?>" data-message="<?= $e($messageText) ?>"><i class="bi bi-eye" aria-hidden="true"></i>Details</button></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="fal-footer">
          <span>Showing <?= number_format(($page - 1) * $perPage + 1) ?> to <?= number_format(min($page * $perPage, $total)) ?> of <?= number_format($total) ?> attempt<?= $total === 1 ? '' : 's' ?></span>
          <?php if ($pages > 1): ?>
            <nav class="fal-pager" aria-label="Failed sign-in pages">
              <?php $previous = 0; foreach ($pageWindow as $p):
                if ($previous && $p - $previous > 1): ?><span class="fal-gap" aria-hidden="true">…</span><?php endif;
                $previous = $p;
                if ($p === $page): ?><span class="is-current" aria-current="page"><?= $p ?></span>
                <?php else: ?><a href="<?= $e($queryString(['page' => $p])) ?>"><?= $p ?></a><?php endif;
              endforeach; ?>
              <?php if ($page < $pages): ?><a href="<?= $e($queryString(['page' => $page + 1])) ?>" aria-label="Next page"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
              <?php else: ?><span class="is-disabled" aria-disabled="true"><i class="bi bi-chevron-right" aria-hidden="true"></i></span><?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>
</main>

<dialog class="fal-dialog" id="falDialog" aria-labelledby="falDialogTitle">
  <div class="fal-dialog-head"><h2 id="falDialogTitle">Login attempt details</h2><button type="button" class="fal-close" id="falClose">Close</button></div>
  <dl class="fal-dl" id="falDetails"></dl>
</dialog>

<footer class="admin-footer">
  <div class="container-fluid px-3 px-lg-4"><span>VibeStream Admin Panel</span></div>
</footer>
</div>
</div>
<script src="./assets/js/bootstrap.bundle.min.js"></script>
<script src="./assets/js/main.js"></script>
<script>
(function () {
  'use strict';
  var dialog = document.getElementById('falDialog'), list = document.getElementById('falDetails'), close = document.getElementById('falClose');
  if (!dialog || !list) return;
  document.addEventListener('click', function (event) {
    var button = event.target.closest('.fal-view');
    if (!button) return;
    var d = button.dataset, fields = [['Username', d.account], ['IP address', d.ip], ['Attempt time', d.time], ['Message', d.message]];
    list.replaceChildren();
    fields.forEach(function (f) {
      var box = document.createElement('div'), dt = document.createElement('dt'), dd = document.createElement('dd');
      dt.textContent = f[0]; dd.textContent = f[1] || '—'; box.append(dt, dd); list.appendChild(box);
    });
    if (dialog.showModal) dialog.showModal(); else dialog.setAttribute('open', '');
  });
  close.addEventListener('click', function () { if (dialog.close) dialog.close(); else dialog.removeAttribute('open'); });
  dialog.addEventListener('click', function (event) { if (event.target === dialog && dialog.close) dialog.close(); });
})();
</script>
</body>
</html>