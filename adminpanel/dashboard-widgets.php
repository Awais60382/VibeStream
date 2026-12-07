<?php
/* Included by index.php at the end of the left column: storage meter, busy-hours heatmap, customize mode. */
$vswHeat = [];
for ($d = 1; $d <= 7; $d++) { $vswHeat[$d] = array_fill(0, 24, 0); }
$vswTotal = 0;
if (isset($pdo) && $pdo instanceof PDO) {
    $vswSources = [
        'users'          => ['created_at', 'joined_at', 'registered_at', 'date_joined', 'created_on', 'reg_date'],
        'videos'         => ['created_at', 'uploaded_at', 'upload_date', 'date_added', 'created_on', 'added_at', 'published_at'],
        'shorts'         => ['created_at', 'uploaded_at', 'upload_date', 'date_added', 'created_on', 'added_at', 'published_at'],
        'comments'       => ['created_at', 'commented_at', 'date_added', 'created_on', 'date', 'timestamp'],
        'video_comments' => ['created_at', 'commented_at', 'date_added', 'created_on', 'date', 'timestamp'],
        'short_comments' => ['created_at', 'commented_at', 'date_added', 'created_on', 'date', 'timestamp'],
    ];
    foreach ($vswSources as $vswTable => $vswCandidates) {
        try {
            $vswCols = vs_cols($pdo, $vswTable);
            $vswDate = $vswCols ? vs_pick($vswCols, $vswCandidates) : null;
            if (!$vswDate) { continue; }
            $vswSt = $pdo->prepare('SELECT ' . vs_q($vswDate) . ' FROM ' . vs_q($vswTable) . ' WHERE ' . vs_q($vswDate) . ' >= :s LIMIT 50000');
            $vswSt->execute([':s' => date('Y-m-d H:i:s', strtotime('-30 days'))]);
            foreach ($vswSt->fetchAll(PDO::FETCH_COLUMN) as $vswValue) {
                // a date without a time would all land on midnight, so skip it
                if (strlen((string)$vswValue) <= 10 || !($vswTs = strtotime((string)$vswValue))) { continue; }
                $vswHeat[(int)date('N', $vswTs)][(int)date('G', $vswTs)]++;
                $vswTotal++;
            }
        } catch (Throwable $e) {
            // optional panel
        }
    }
}
$vswMax = 1;
foreach ($vswHeat as $vswRow) { $vswMax = max($vswMax, max($vswRow)); }
$vswDays = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$vswGb = static function ($bytes): string { return number_format($bytes / 1073741824, 1) . ' GB'; };
$vswDisk = $health['disk'] ?? null;
?>
<style>
  #vsdPage .vsw-card{padding:16px;margin-top:14px}
  #vsdPage .vsw-bar{height:14px;border-radius:999px;background:rgba(128,128,128,.18);overflow:hidden;margin:10px 0 8px}
  #vsdPage .vsw-bar i{display:block;height:100%;border-radius:999px;background:#22b86a}
  #vsdPage .vsw-bar i.warn{background:#f59e0b}
  #vsdPage .vsw-bar i.bad{background:#dc2626}
  #vsdPage .vsw-scroll{overflow-x:auto}
  #vsdPage .vsw-heat{border-collapse:separate;border-spacing:2px;table-layout:fixed;width:100%;min-width:520px;font-size:.68rem;color:var(--nx-muted)}
  #vsdPage .vsw-heat td{height:16px;border-radius:3px;background:rgba(128,128,128,.12)}
  #vsdPage .vsw-heat th{font-weight:600;text-align:left;white-space:nowrap;overflow:visible}
  #vsdPage .vsw-heat tr>th:first-child{width:34px}
  #vsdPage .vsw-panel{padding:14px 16px;margin-top:12px}
  #vsdPage .vsw-panel[hidden],#vsdPage .vsw-hidden{display:none!important}
  #vsdPage .vsw-row{display:flex;align-items:center;gap:8px;padding:4px 0}
  #vsdPage .vsw-row label{flex:1;margin:0}
  #vsdPage .vsw-row button{width:30px;padding:2px 0}
  #vsdPage.vsw-editing [data-vsw]{outline:2px dashed rgba(255,42,50,.55);outline-offset:3px;cursor:move}
</style>

<section class="vsd-card vsw-card" data-vsw="storage" data-vsw-name="Storage" aria-label="Storage">
  <div class="vsd-head"><span class="vsd-hico plain"><i class="bi bi-hdd-fill" aria-hidden="true"></i></span><h2>Storage</h2></div>
  <?php if ($vswDisk): $vswPct = (float)$vswDisk['pct']; ?>
    <div class="vsw-bar" role="progressbar" aria-valuenow="<?php echo $vswPct; ?>" aria-valuemin="0" aria-valuemax="100">
      <i class="<?php echo $vswPct >= 95 ? 'bad' : ($vswPct >= 85 ? 'warn' : ''); ?>" style="width:<?php echo max(0, min(100, $vswPct)); ?>%"></i>
    </div>
    <p class="vsd-sub"><?php echo $vswPct; ?>% used &middot; <?php echo $vswGb($vswDisk['free']); ?> free of <?php echo $vswGb($vswDisk['total']); ?> (the whole drive this site is on)</p>
  <?php else: ?>
    <div class="vsd-empty">Storage information is not available on this server.</div>
  <?php endif; ?>
</section>

<section class="vsd-card vsw-card" data-vsw="heat" data-vsw-name="Busy hours" aria-label="Busy hours">
  <div class="vsd-head">
    <span class="vsd-hico plain"><i class="bi bi-grid-3x3-gap-fill" aria-hidden="true"></i></span>
    <div><h2>Busy Hours</h2><p class="vsd-sub">Signups, uploads and comments in the last 30 days, by day and hour</p></div>
  </div>
  <?php if (!$vswTotal): ?>
    <div class="vsd-empty">No timed activity in the last 30 days.</div>
  <?php else: ?>
    <div class="vsw-scroll">
      <table class="vsw-heat">
        <tr><th></th><?php for ($h = 0; $h < 24; $h++): ?><th><?php echo $h % 3 === 0 ? $h : ''; ?></th><?php endfor; ?></tr>
        <?php foreach ($vswDays as $d => $label): ?>
          <tr>
            <th scope="row"><?php echo $label; ?></th>
            <?php foreach ($vswHeat[$d] as $h => $n): ?>
              <td title="<?php echo $label . ' ' . sprintf('%02d:00', $h) . ' - ' . $n; ?>"<?php echo $n ? ' style="background:rgba(223,23,31,' . number_format(0.2 + 0.8 * $n / $vswMax, 2, '.', '') . ')"' : ''; ?>></td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      </table>
    </div>
  <?php endif; ?>
</section>

<script>
/* ---------- Customize: show, hide and reorder panels (saved in this browser) ---------- */
document.addEventListener('DOMContentLoaded', function () {
  var page = document.getElementById('vsdPage');
  var bar = page && page.querySelector('.vsd-hello-right');
  if (!bar) { return; }

  var known = [
    ['.vsd-stats', 'stats', 'Stat cards'],
    ['.vsd-admin-alerts', 'alerts', 'Admin alerts'],
    ['.vsd-mid', 'growth', 'Platform growth'],
    ['.vsd-lower', 'lower', 'Online, top content and people'],
    ['[aria-label="Live activity feed"]', 'feed', 'Live activity feed'],
    ['[aria-label="Recent activity"]', 'recent', 'Recent activity'],
    ['[aria-label="System status"]', 'status', 'System status']
  ];
  known.forEach(function (k) {
    var el = page.querySelector(k[0]);
    if (el) { el.setAttribute('data-vsw', k[1]); el.setAttribute('data-vsw-name', k[2]); }
  });

  function all() { return Array.prototype.slice.call(page.querySelectorAll('[data-vsw]')); }
  var original = all().map(function (el) { return { el: el, parent: el.parentNode, next: el.nextSibling }; });
  var state = { order: [], hidden: {} };
  try {
    var saved = JSON.parse(localStorage.getItem('vsDashLayout') || 'null');
    if (saved && saved.order && saved.hidden) { state = saved; }
  } catch (e) {}

  function save() {
    state.order = all().map(function (el) { return el.getAttribute('data-vsw'); });
    try { localStorage.setItem('vsDashLayout', JSON.stringify(state)); } catch (e) {}
  }
  function apply() {
    state.order.forEach(function (id) {
      var el = page.querySelector('[data-vsw="' + id + '"]');
      if (el) { el.parentNode.appendChild(el); }
    });
    all().forEach(function (el) { el.classList.toggle('vsw-hidden', !!state.hidden[el.getAttribute('data-vsw')]); });
  }
  function siblings(el) { return all().filter(function (o) { return o.parentNode === el.parentNode; }); }

  var button = document.createElement('button');
  button.type = 'button';
  button.className = 'vsd-btn';
  button.textContent = 'Customize';
  bar.appendChild(button);

  var panel = document.createElement('div');
  panel.className = 'vsd-card vsw-panel';
  panel.hidden = true;
  var hello = page.querySelector('.vsd-hello');
  hello.parentNode.insertBefore(panel, hello.nextSibling);

  function make(tag, text, cls) {
    var el = document.createElement(tag);
    if (text) { el.textContent = text; }
    if (cls) { el.className = cls; }
    return el;
  }
  function drawPanel() {
    panel.textContent = '';
    panel.appendChild(make('p', 'Untick to hide a panel. Use the arrows, or drag a panel, to move it within its column.', 'vsd-sub'));
    all().forEach(function (el) {
      var id = el.getAttribute('data-vsw');
      var row = make('div', '', 'vsw-row');
      var label = make('label');
      var box = make('input');
      box.type = 'checkbox';
      box.checked = !state.hidden[id];
      box.addEventListener('change', function () { state.hidden[id] = !box.checked; save(); apply(); });
      label.appendChild(box);
      label.appendChild(document.createTextNode(' ' + el.getAttribute('data-vsw-name')));
      row.appendChild(label);
      [[-1, '↑', 'Move up'], [1, '↓', 'Move down']].forEach(function (move) {
        var b = make('button', move[1], 'vsd-btn');
        b.type = 'button';
        b.setAttribute('aria-label', move[2] + ': ' + el.getAttribute('data-vsw-name'));
        var list = siblings(el), other = list[list.indexOf(el) + move[0]];
        b.disabled = !other;
        b.addEventListener('click', function () {
          el.parentNode.insertBefore(el, move[0] < 0 ? other : other.nextSibling);
          save();
          drawPanel();
        });
        row.appendChild(b);
      });
      panel.appendChild(row);
    });
    var reset = make('button', 'Reset layout', 'vsd-btn');
    reset.type = 'button';
    reset.addEventListener('click', function () {
      try { localStorage.removeItem('vsDashLayout'); } catch (e) {}
      state = { order: [], hidden: {} };
      for (var i = original.length - 1; i >= 0; i--) {
        var o = original[i];
        o.parent.insertBefore(o.el, o.next && o.next.parentNode === o.parent ? o.next : null);
      }
      apply();
      drawPanel();
    });
    panel.appendChild(reset);
  }

  button.addEventListener('click', function () {
    panel.hidden = !panel.hidden;
    var on = !panel.hidden;
    button.textContent = on ? 'Done' : 'Customize';
    page.classList.toggle('vsw-editing', on);
    all().forEach(function (el) { el.draggable = on; });
    if (on) { drawPanel(); }
  });

  var dragged = null;
  page.addEventListener('dragstart', function (e) {
    var el = e.target.closest ? e.target.closest('[data-vsw]') : null;
    if (!el || panel.hidden) { return; }
    dragged = el;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', el.getAttribute('data-vsw'));
  });
  page.addEventListener('dragover', function (e) {
    if (!dragged) { return; }
    var over = e.target.closest('[data-vsw]');
    if (over && over !== dragged && over.parentNode === dragged.parentNode) { e.preventDefault(); }
  });
  page.addEventListener('drop', function (e) {
    if (!dragged) { return; }
    var over = e.target.closest('[data-vsw]');
    if (over && over !== dragged && over.parentNode === dragged.parentNode) {
      e.preventDefault();
      var list = siblings(dragged);
      over.parentNode.insertBefore(dragged, list.indexOf(dragged) < list.indexOf(over) ? over.nextSibling : over);
      save();
      drawPanel();
    }
  });
  page.addEventListener('dragend', function () { dragged = null; });

  apply();
});
</script>
