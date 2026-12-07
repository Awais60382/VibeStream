<?php
/*
 * VibeStream admin panel - My tasks (every admin).
 * Restyled to match the neon-red dashboard mockup.
 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (!isset($_SESSION['AdminSession'])) { header('Location: ../login.php'); exit; }

ob_start();
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/checkin-lib.php';

$me = vs_checkin_admin_name();
if (!$me) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Location: ../login.php'); exit;
}

$payCur = defined('VS_PAY_CURRENCY') ? VS_PAY_CURRENCY : 'PKR';
$esc = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

/* ── collect tasks ── */
$open   = [];
$closed = [];
foreach (array_reverse(vs_task_all(), true) as $t) {
    if (($t['admin'] ?? '') !== $me) continue;
    if (($t['status'] ?? '') === 'open')           { $open[]   = $t; }
    elseif (count($closed) < 50)                   { $closed[] = $t; }
}
$open = array_reverse($open);   // oldest first

$rec = vs_checkin_all()[$me] ?? null;
$eff = $rec ? vs_checkin_effective($rec) : 'Offline';

/* ── derive due_date / priority / overdue for open tasks ── */
$now = time();
$allTasks = [];
foreach ($open as $t) {
    $due      = $t['due_date'] ?? ($t['due'] ?? '');
    $priority = $t['priority'] ?? 'Medium';
    $dueTs    = $due ? strtotime($due) : 0;
    $overdue  = $dueTs && $dueTs < $now;
    $overdueSince = '';
    if ($overdue) {
        $diff = $now - $dueTs;
        $days = (int)($diff / 86400);
        $overdueSince = $days === 0 ? 'Today' : ($days === 1 ? '1 day ago' : $days . ' days ago');
    }
    $allTasks[] = array_merge($t, [
        '_due'          => $due,
        '_due_ts'       => $dueTs,
        '_priority'     => $priority,
        '_overdue'      => $overdue,
        '_overdue_since'=> $overdueSince,
        '_status_key'   => 'pending',
    ]);
}
foreach ($closed as $t) {
    $done = ($t['status'] ?? '') === 'done';
    $allTasks[] = array_merge($t, [
        '_due'          => $t['due_date'] ?? ($t['due'] ?? ''),
        '_due_ts'       => 0,
        '_priority'     => $t['priority'] ?? 'Medium',
        '_overdue'      => false,
        '_overdue_since'=> '',
        '_status_key'   => $done ? 'completed' : 'cancelled',
    ]);
}

/* ── counts ── */
$total     = count($allTasks);
$pending   = count(array_filter($allTasks, fn($t) => $t['_status_key'] === 'pending'));
$completed = count(array_filter($allTasks, fn($t) => $t['_status_key'] === 'completed'));
$overdue   = count(array_filter($allTasks, fn($t) => $t['_overdue']));

/* ── filter & sort (via GET) ── */
$filter = $_GET['filter'] ?? 'all';
$sort   = $_GET['sort']   ?? 'newest';
$page   = max(1, (int)($_GET['page'] ?? 1));
$perPage = 5;

$filtered = match($filter) {
    'pending'   => array_filter($allTasks, fn($t) => $t['_status_key'] === 'pending'),
    'completed' => array_filter($allTasks, fn($t) => $t['_status_key'] === 'completed'),
    'overdue'   => array_filter($allTasks, fn($t) => $t['_overdue']),
    default     => $allTasks,
};
$filtered = array_values($filtered);

usort($filtered, function($a, $b) use ($sort) {
    return match($sort) {
        'oldest'   => strcmp((string)($a['assigned_at'] ?? ''), (string)($b['assigned_at'] ?? '')),
        'priority' => strcmp($b['_priority'] ?? '', $a['_priority'] ?? ''),
        default    => strcmp((string)($b['assigned_at'] ?? ''), (string)($a['assigned_at'] ?? '')),
    };
});

$totalFiltered = count($filtered);
$totalPages    = max(1, (int)ceil($totalFiltered / $perPage));
$page          = min($page, $totalPages);
$paginated     = array_slice($filtered, ($page - 1) * $perPage, $perPage);

$lt = static function ($at) use ($esc): string {
    $iso = '';
    try { if ((string)$at !== '') { $iso = (new DateTimeImmutable((string)$at))->format('c'); } } catch (Exception $ex) {}
    return '<time class="mt-time" datetime="' . $esc($iso) . '">' . $esc($at) . '</time>';
};

$priorityClass = fn($p) => match(strtolower((string)$p)) {
    'high'   => 'mt-pri-high',
    'low'    => 'mt-pri-low',
    default  => 'mt-pri-med',
};

function mt_url(array $extra = []): string {
    $params = array_merge(['filter' => $_GET['filter'] ?? 'all', 'sort' => $_GET['sort'] ?? 'newest', 'page' => $_GET['page'] ?? 1], $extra);
    return '?' . http_build_query($params);
}
?>
<style>
/* ═══════════════════════════════════════════
   MY TASKS  –  neon red dashboard style
═══════════════════════════════════════════ */
:root {
  --mt-red:    #e8192c;
  --mt-red2:   #b30d1d;
  --mt-bg:     #0a0a0b;
  --mt-card:   #111113;
  --mt-card2:  #161618;
  --mt-line:   rgba(232,25,44,.25);
  --mt-line2:  rgba(255,255,255,.07);
  --mt-text:   #f0f0f4;
  --mt-muted:  #888899;
  --mt-glow:   rgba(232,25,44,.35);
  --mt-row-hl: rgba(232,25,44,.06);
}

/* page wrapper */
.mt-page { color:var(--mt-text); background:var(--mt-bg); min-height:100vh; padding:28px 32px 60px; }

/* ── hero ── */
.mt-hero { display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap; margin-bottom:28px; }
.mt-hero-left { display:flex; align-items:center; gap:18px; }
.mt-hero-ico { width:72px; height:72px; border-radius:18px; display:grid; place-items:center; font-size:2rem; color:#fff;
  background:linear-gradient(145deg,var(--mt-red),var(--mt-red2));
  box-shadow:0 0 28px var(--mt-glow), inset 0 1px 0 rgba(255,255,255,.18); flex:0 0 auto; }
.mt-hero h1 { margin:0; font-size:2rem; font-weight:800; }
.mt-hero h1 span { color:var(--mt-red); }
.mt-hero p  { margin:4px 0 0; font-size:.9rem; color:var(--mt-muted); }
.mt-add-btn { display:inline-flex; align-items:center; gap:8px; padding:11px 22px; border-radius:12px; font-size:.9rem; font-weight:700; color:#fff; text-decoration:none;
  background:linear-gradient(135deg,var(--mt-red),var(--mt-red2)); border:1px solid rgba(255,80,80,.4);
  box-shadow:0 6px 20px var(--mt-glow); transition:.15s; }
.mt-add-btn:hover { filter:brightness(1.12); color:#fff; }

/* ── stat cards ── */
.mt-stats { display:grid; grid-template-columns:repeat(4,1fr); gap:14px; margin-bottom:24px; }
.mt-stat { display:flex; align-items:center; gap:14px; padding:16px 20px; border-radius:16px;
  background:var(--mt-card); border:1px solid var(--mt-line2); transition:.15s; }
.mt-stat:hover { border-color:var(--mt-line); box-shadow:0 0 20px rgba(232,25,44,.12); }
.mt-stat-ico { width:48px; height:48px; border-radius:50%; display:grid; place-items:center; font-size:1.4rem; flex:0 0 auto; }
.mt-stat-ico.red    { background:rgba(232,25,44,.14);  color:var(--mt-red);  box-shadow:0 0 16px rgba(232,25,44,.3); }
.mt-stat-ico.orange { background:rgba(245,158,11,.14); color:#f59e0b; box-shadow:0 0 16px rgba(245,158,11,.3); }
.mt-stat-ico.green  { background:rgba(34,197,94,.14);  color:#22c55e; box-shadow:0 0 16px rgba(34,197,94,.3); }
.mt-stat-ico.cal    { background:rgba(232,25,44,.14);  color:var(--mt-red);  box-shadow:0 0 16px rgba(232,25,44,.3); }
.mt-stat-label { font-size:.82rem; color:var(--mt-muted); margin-bottom:2px; }
.mt-stat-val   { font-size:1.7rem; font-weight:800; line-height:1; }

/* ── filter tabs + sort ── */
.mt-toolbar { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:18px; }
.mt-tabs { display:flex; gap:8px; flex-wrap:wrap; }
.mt-tab { padding:8px 18px; border-radius:999px; border:1px solid var(--mt-line2); background:transparent;
  color:var(--mt-muted); font-size:.875rem; font-weight:600; cursor:pointer; text-decoration:none; transition:.15s; }
.mt-tab:hover  { border-color:var(--mt-line); color:var(--mt-text); }
.mt-tab.active { background:var(--mt-red); border-color:var(--mt-red); color:#fff; box-shadow:0 4px 16px var(--mt-glow); }
.mt-sort { display:flex; align-items:center; gap:8px; }
.mt-sort select { background:var(--mt-card); border:1px solid var(--mt-line2); color:var(--mt-text);
  padding:8px 32px 8px 12px; border-radius:10px; font-size:.875rem; font-weight:600; outline:0; cursor:pointer;
  appearance:none; background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%23888899' stroke-width='1.5' fill='none' stroke-linecap='round'/%3E%3C/svg%3E");
  background-repeat:no-repeat; background-position:right 10px center; }
.mt-sort select:focus { border-color:var(--mt-red); }

/* ── table ── */
.mt-table-wrap { background:var(--mt-card); border:1px solid var(--mt-line2); border-radius:16px; overflow:hidden; margin-bottom:16px; }
.mt-table { width:100%; border-collapse:collapse; }
.mt-table thead th { padding:14px 16px; text-align:left; font-size:.8rem; font-weight:700; color:var(--mt-muted);
  text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--mt-line2); background:var(--mt-card2); white-space:nowrap; }
.mt-table thead th.overdue-hd { color:var(--mt-red); }
.mt-table thead th.overdue-hd i { margin-right:5px; }
.mt-table tbody tr { border-top:1px solid var(--mt-line2); transition:.12s; }
.mt-table tbody tr:first-child { border-top:0; }
.mt-table tbody tr:hover { background:var(--mt-row-hl); }
.mt-table tbody tr.is-overdue { background:rgba(232,25,44,.04); }
.mt-table tbody tr.is-overdue td:first-child { border-left:2px solid var(--mt-red); }
.mt-table td { padding:14px 16px; vertical-align:middle; font-size:.88rem; }
.mt-table .col-cb   { width:40px; }
.mt-table .col-task { min-width:200px; }
.mt-table .col-due  { width:140px; white-space:nowrap; }
.mt-table .col-st   { width:110px; }
.mt-table .col-ov   { width:160px; }
.mt-table .col-act  { width:90px; text-align:center; }

/* checkbox */
.mt-cb { width:18px; height:18px; border-radius:5px; border:1.5px solid var(--mt-line2); background:transparent;
  cursor:pointer; accent-color:var(--mt-red); }

/* task title */
.mt-task-title { font-weight:700; font-size:.93rem; color:var(--mt-text); margin-bottom:2px; }
.mt-task-sub   { font-size:.78rem; color:var(--mt-muted); overflow-wrap:anywhere; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }

/* priority badges */
.mt-pri { display:inline-flex; align-items:center; justify-content:center; padding:4px 14px;
  border-radius:999px; font-size:.78rem; font-weight:700; }
.mt-pri-high { background:rgba(232,25,44,.18);  color:#ff6b7a; border:1px solid rgba(232,25,44,.4); }
.mt-pri-med  { background:rgba(96,165,250,.16); color:#60a5fa; border:1px solid rgba(96,165,250,.35); }
.mt-pri-low  { background:rgba(34,197,94,.14);  color:#4ade80; border:1px solid rgba(34,197,94,.35); }
.mt-pri-done { background:rgba(34,197,94,.14);  color:#4ade80; border:1px solid rgba(34,197,94,.35); }
.mt-pri-cancel { background:rgba(107,114,128,.14); color:#9ca3af; border:1px solid rgba(107,114,128,.3); }

/* overdue cell */
.mt-ov-cell { display:inline-flex; align-items:center; gap:6px; color:var(--mt-red); font-size:.82rem; font-weight:700; }
.mt-ov-dash { color:var(--mt-muted); }

/* view button */
.mt-view-btn { display:inline-flex; align-items:center; justify-content:center; padding:6px 16px;
  border-radius:999px; border:1px solid rgba(232,25,44,.5); color:var(--mt-red);
  font-size:.8rem; font-weight:700; text-decoration:none; transition:.15s; white-space:nowrap; }
.mt-view-btn:hover { background:var(--mt-red); color:#fff; box-shadow:0 0 14px var(--mt-glow); }

/* reward */
.mt-reward-cell { font-size:.78rem; color:#fbbf24; font-weight:700; margin-top:3px; }

/* due date */
.mt-due-cell { display:flex; align-items:center; gap:6px; color:var(--mt-muted); font-size:.85rem; }
.mt-due-cell i { font-size:.8rem; }

/* ── pagination ── */
.mt-footer { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:0 2px; }
.mt-showing { font-size:.85rem; color:var(--mt-muted); }
.mt-pages { display:flex; gap:6px; align-items:center; }
.mt-pg { display:inline-flex; align-items:center; justify-content:center; width:36px; height:36px;
  border-radius:8px; border:1px solid var(--mt-line2); background:var(--mt-card); color:var(--mt-muted);
  font-size:.88rem; font-weight:700; text-decoration:none; transition:.15s; }
.mt-pg:hover  { border-color:var(--mt-line); color:var(--mt-text); }
.mt-pg.active { background:var(--mt-red); border-color:var(--mt-red); color:#fff; box-shadow:0 0 14px var(--mt-glow); }
.mt-pg.disabled { opacity:.35; pointer-events:none; }

/* ── empty state ── */
.mt-empty-row td { padding:48px 24px; text-align:center; color:var(--mt-muted); font-size:.95rem; }
.mt-empty-row i { display:block; font-size:2.4rem; margin-bottom:10px; color:#22c55e; }

/* ── responsive ── */
@media(max-width:900px) {
  .mt-stats { grid-template-columns:repeat(2,1fr); }
  .mt-page  { padding:16px 14px 60px; }
  .mt-table .col-ov, .mt-table th:nth-child(5), .mt-table td:nth-child(5) { display:none; }
}
@media(max-width:600px) {
  .mt-stats { grid-template-columns:repeat(2,1fr); }
  .mt-hero h1 { font-size:1.5rem; }
  .mt-table .col-due, .mt-table th:nth-child(3), .mt-table td:nth-child(3) { display:none; }
}
</style>

<main class="admin-content mt-page">

  <!-- HERO -->
  <div class="mt-hero">
    <div class="mt-hero-left">
      <div class="mt-hero-ico"><i class="bi bi-clipboard-check-fill"></i></div>
      <div>
        <h1>My <span>Tasks</span></h1>
        <p>Manage and track your tasks here</p>
      </div>
    </div>
    <a class="mt-add-btn" href="assign-task.php"><i class="bi bi-plus-lg"></i>Add Task</a>
  </div>

  <!-- STAT CARDS -->
  <div class="mt-stats">
    <div class="mt-stat">
      <div class="mt-stat-ico red"><i class="bi bi-check-circle-fill"></i></div>
      <div>
        <div class="mt-stat-label">Total Tasks</div>
        <div class="mt-stat-val"><?php echo $total; ?></div>
      </div>
    </div>
    <div class="mt-stat">
      <div class="mt-stat-ico orange"><i class="bi bi-clock-fill"></i></div>
      <div>
        <div class="mt-stat-label">Pending</div>
        <div class="mt-stat-val"><?php echo $pending; ?></div>
      </div>
    </div>
    <div class="mt-stat">
      <div class="mt-stat-ico green"><i class="bi bi-check2-circle"></i></div>
      <div>
        <div class="mt-stat-label">Completed</div>
        <div class="mt-stat-val"><?php echo $completed; ?></div>
      </div>
    </div>
    <div class="mt-stat">
      <div class="mt-stat-ico cal"><i class="bi bi-calendar-x-fill"></i></div>
      <div>
        <div class="mt-stat-label">Overdue</div>
        <div class="mt-stat-val"><?php echo $overdue; ?></div>
      </div>
    </div>
  </div>

  <!-- TOOLBAR -->
  <div class="mt-toolbar">
    <div class="mt-tabs">
      <a class="mt-tab <?php echo $filter === 'all'       ? 'active' : ''; ?>" href="<?php echo $esc(mt_url(['filter'=>'all','page'=>1])); ?>">All Tasks (<?php echo $total; ?>)</a>
      <a class="mt-tab <?php echo $filter === 'pending'   ? 'active' : ''; ?>" href="<?php echo $esc(mt_url(['filter'=>'pending','page'=>1])); ?>">Pending (<?php echo $pending; ?>)</a>
      <a class="mt-tab <?php echo $filter === 'completed' ? 'active' : ''; ?>" href="<?php echo $esc(mt_url(['filter'=>'completed','page'=>1])); ?>">Completed (<?php echo $completed; ?>)</a>
      <a class="mt-tab <?php echo $filter === 'overdue'   ? 'active' : ''; ?>" href="<?php echo $esc(mt_url(['filter'=>'overdue','page'=>1])); ?>">Overdue (<?php echo $overdue; ?>)</a>
    </div>
    <div class="mt-sort">
      <form method="get" id="mt-sort-form" style="display:contents">
        <input type="hidden" name="filter" value="<?php echo $esc($filter); ?>">
        <input type="hidden" name="page"   value="1">
        <select name="sort" onchange="this.form.submit()">
          <option value="newest"   <?php echo $sort === 'newest'   ? 'selected' : ''; ?>>Sort by: Newest First</option>
          <option value="oldest"   <?php echo $sort === 'oldest'   ? 'selected' : ''; ?>>Sort by: Oldest First</option>
          <option value="priority" <?php echo $sort === 'priority' ? 'selected' : ''; ?>>Sort by: Priority</option>
        </select>
      </form>
    </div>
  </div>

  <!-- TABLE -->
  <div class="mt-table-wrap">
    <table class="mt-table">
      <thead>
        <tr>
          <th class="col-cb"><input type="checkbox" class="mt-cb" id="mt-check-all" title="Select all"></th>
          <th class="col-task">Task</th>
          <th class="col-due"><i class="bi bi-calendar3" aria-hidden="true"></i> Due Date</th>
          <th class="col-st">Status</th>
          <th class="col-ov overdue-hd"><i class="bi bi-exclamation-triangle-fill"></i>Overdue Since</th>
          <th class="col-act">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$paginated): ?>
          <tr class="mt-empty-row">
            <td colspan="6">
              <i class="bi bi-check2-circle" aria-hidden="true"></i>
              <?php echo $filter === 'all' ? 'No tasks assigned yet.' : 'No tasks match this filter.'; ?>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($paginated as $t):
            $isOverdue  = $t['_overdue'];
            $statusKey  = $t['_status_key'];
            $priClass   = $priorityClass($t['_priority']);
            $dueFormatted = '';
            if ($t['_due']) {
              try { $dueFormatted = (new DateTimeImmutable($t['_due']))->format('M d, Y'); } catch (Exception $e) { $dueFormatted = $esc($t['_due']); }
            }
            $statusBadge = match($statusKey) {
              'completed' => '<span class="mt-pri mt-pri-done">Done</span>',
              'cancelled' => '<span class="mt-pri mt-pri-cancel">Cancelled</span>',
              default     => '<span class="mt-pri ' . $esc($priClass) . '">' . $esc($t['_priority']) . '</span>',
            };
          ?>
          <tr class="<?php echo $isOverdue ? 'is-overdue' : ''; ?>">
            <td class="col-cb"><input type="checkbox" class="mt-cb mt-row-cb"></td>
            <td class="col-task">
              <div class="mt-task-title"><?php echo $esc($t['title'] ?? ''); ?></div>
              <?php if (!empty($t['details'])): ?>
                <div class="mt-task-sub"><?php echo $esc($t['details']); ?></div>
              <?php endif; ?>
              <?php if (!empty($t['reward']) && $statusKey === 'completed'): ?>
                <div class="mt-reward-cell"><i class="bi bi-cash-coin"></i> +<?php echo $esc($payCur . ' ' . number_format((float)$t['reward'], 2)); ?> pay</div>
              <?php endif; ?>
            </td>
            <td class="col-due">
              <?php if ($dueFormatted): ?>
                <span class="mt-due-cell"><i class="bi bi-calendar3"></i><?php echo $esc($dueFormatted); ?></span>
              <?php else: ?>
                <span class="mt-ov-dash">—</span>
              <?php endif; ?>
            </td>
            <td class="col-st"><?php echo $statusBadge; ?></td>
            <td class="col-ov">
              <?php if ($isOverdue && $t['_overdue_since']): ?>
                <span class="mt-ov-cell"><i class="bi bi-clock-fill"></i><?php echo $esc($t['_overdue_since']); ?></span>
              <?php else: ?>
                <span class="mt-ov-dash">—</span>
              <?php endif; ?>
            </td>
            <td class="col-act">
              <a class="mt-view-btn" href="assign-task.php?task_id=<?php echo $esc($t['id'] ?? ''); ?>">View</a>
            </td>
          </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <!-- FOOTER / PAGINATION -->
  <div class="mt-footer">
    <?php
      $from = $totalFiltered ? ($page - 1) * $perPage + 1 : 0;
      $to   = min($page * $perPage, $totalFiltered);
    ?>
    <div class="mt-showing">Showing <?php echo $from; ?> to <?php echo $to; ?> of <?php echo $totalFiltered; ?> task<?php echo $totalFiltered === 1 ? '' : 's'; ?></div>
    <div class="mt-pages">
      <!-- prev -->
      <a class="mt-pg <?php echo $page <= 1 ? 'disabled' : ''; ?>" href="<?php echo $esc(mt_url(['page' => $page - 1])); ?>" aria-label="Previous">
        <i class="bi bi-chevron-left"></i>
      </a>
      <!-- numbered pages -->
      <?php
        $pStart = max(1, $page - 2);
        $pEnd   = min($totalPages, $page + 2);
        for ($p = $pStart; $p <= $pEnd; $p++):
      ?>
        <a class="mt-pg <?php echo $p === $page ? 'active' : ''; ?>" href="<?php echo $esc(mt_url(['page' => $p])); ?>"><?php echo $p; ?></a>
      <?php endfor; ?>
      <!-- next -->
      <a class="mt-pg <?php echo $page >= $totalPages ? 'disabled' : ''; ?>" href="<?php echo $esc(mt_url(['page' => $page + 1])); ?>" aria-label="Next">
        <i class="bi bi-chevron-right"></i>
      </a>
    </div>
  </div>

</main>

<footer class="admin-footer">
  <div class="container-fluid px-3 px-lg-4">
    <span>VibeStream Admin Panel</span>
  </div>
</footer>
</div></div>

<script src="./assets/js/bootstrap.bundle.min.js"></script>
<script src="./assets/js/main.js"></script>
<script>
(function () {
  /* local time display */
  function pad(v) { return String(v).padStart(2, '0'); }
  document.querySelectorAll('time.mt-time').forEach(function (el) {
    var d = new Date(el.getAttribute('datetime'));
    if (isNaN(d.getTime())) { return; }
    el.textContent = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
      + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
  });

  /* select-all checkbox */
  var checkAll = document.getElementById('mt-check-all');
  if (checkAll) {
    checkAll.addEventListener('change', function () {
      document.querySelectorAll('.mt-row-cb').forEach(function (cb) { cb.checked = checkAll.checked; });
    });
  }
})();
</script>
</body>
</html>