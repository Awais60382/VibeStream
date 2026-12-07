<?php
/* Included at the end of header.php: live search dropdown + counts next to sidebar links. */
$vsxBadges = [];
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        if (vs_cols($pdo, 'users')) {
            $vsxBadges['Users.php'] = [(int)$pdo->query('SELECT COUNT(*) FROM ' . vs_q('users'))->fetchColumn(), 'accounts'];
        }
        $vsxStats = vs_uploader_stats($pdo);
        $vsxBadges['videos.php'] = [(int)$vsxStats['totals']['videos'], 'videos'];
        $vsxBadges['shorts.php'] = [(int)$vsxStats['totals']['shorts'], 'shorts'];
        // Reports: only counted when the table has a status column, so closed ones are left out
        foreach (['reports', 'reported', 'reported_content', 'content_reports', 'video_reports'] as $vsxTable) {
            $vsxCols = vs_cols($pdo, $vsxTable);
            if (!$vsxCols) { continue; }
            $vsxStatus = vs_pick($vsxCols, ['status', 'report_status', 'state']);
            if ($vsxStatus) {
                $vsxBadges['reported.php'] = [(int)$pdo->query('SELECT COUNT(*) FROM ' . vs_q($vsxTable)
                    . ' WHERE LOWER(' . vs_q($vsxStatus) . ") IN ('pending','open','new')")->fetchColumn(), 'open reports'];
            }
            break;
        }
    } catch (Throwable $e) {
        error_log('Sidebar counts: ' . $e->getMessage());
    }
}
?>
<style>
  .vsx-count{margin-left:auto;min-width:22px;padding:1px 7px;border-radius:999px;font-size:11px;font-weight:700;text-align:center;background:rgba(255,42,50,.14);color:inherit}
  .vsx-count.is-alert{background:#dc2626;color:#fff}
  .vsx-search{position:relative}
  .vsx-drop{position:absolute;top:calc(100% + 6px);left:0;right:0;z-index:1080;max-height:70vh;overflow-y:auto;padding:6px;border-radius:14px;border:1px solid rgba(255,42,50,.35);background:#fff;color:#1f1717;box-shadow:0 14px 34px rgba(0,0,0,.22)}
  html[data-theme="dark"] .vsx-drop{background:#16161a;color:#f5f5f7}
  .vsx-drop[hidden]{display:none}
  .vsx-group{padding:8px 10px 3px;font-size:11px;font-weight:700;text-transform:uppercase;opacity:.6}
  .vsx-item{display:block;padding:7px 10px;border-radius:9px;color:inherit;text-decoration:none}
  .vsx-item:hover,.vsx-item.is-active{background:rgba(255,42,50,.12);color:inherit}
  .vsx-item small{display:block;opacity:.65}
  .vsx-empty{padding:10px;opacity:.7;font-size:14px}
</style>
<script>
(function () {
  /* ---------- Sidebar counts ---------- */
  var badges = <?php echo json_encode($vsxBadges, JSON_HEX_TAG | JSON_HEX_AMP | JSON_FORCE_OBJECT); ?>;
  Object.keys(badges).forEach(function (page) {
    var link = document.querySelector('.sidebar-nav a.nav-link[href="' + page + '"]');
    if (!link || link.querySelector('.badge, .vsx-count')) { return; }
    var n = badges[page][0];
    if (page === 'reported.php' && !n) { return; }
    var b = document.createElement('span');
    b.className = 'vsx-count' + (page === 'reported.php' ? ' is-alert' : '');
    b.textContent = n > 999 ? '999+' : n;
    b.title = n + ' ' + badges[page][1];
    link.appendChild(b);
  });

  /* ---------- Search dropdown ---------- */
  var input = document.getElementById('vsAdminSearch');
  if (!input) { return; }
  var form = input.form;
  form.classList.add('vsx-search');
  var drop = document.createElement('div');
  drop.className = 'vsx-drop';
  drop.hidden = true;
  form.appendChild(drop);
  var timer = null, latest = 0, active = -1;

  function note(text) {
    drop.textContent = '';
    var p = document.createElement('div');
    p.className = 'vsx-empty';
    p.textContent = text;
    drop.appendChild(p);
    drop.hidden = false;
  }
  function draw(results) {
    active = -1;
    if (!results.length) { note('No users, videos or shorts found.'); return; }
    drop.textContent = '';
    var group = '';
    results.forEach(function (r) {
      if (r.group !== group) {
        group = r.group;
        var h = document.createElement('div');
        h.className = 'vsx-group';
        h.textContent = group;
        drop.appendChild(h);
      }
      var a = document.createElement('a');
      a.className = 'vsx-item';
      a.href = r.url;
      var t = document.createElement('strong');
      t.textContent = r.title;
      var s = document.createElement('small');
      s.textContent = r.sub;
      a.appendChild(t);
      a.appendChild(s);
      drop.appendChild(a);
    });
    drop.hidden = false;
  }
  input.addEventListener('input', function () {
    clearTimeout(timer);
    var q = input.value.trim(), mine = ++latest;
    active = -1;
    if (q.length < 2) { drop.hidden = true; return; }
    timer = setTimeout(function () {
      fetch('admin-search.php?q=' + encodeURIComponent(q), { cache: 'no-store', credentials: 'same-origin' })
        .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
        .then(function (j) { if (mine === latest) { draw(j.results || []); } })
        .catch(function () { if (mine === latest) { note('Search is not available right now.'); } });
    }, 250);
  });
  input.addEventListener('keydown', function (e) {
    var items = drop.querySelectorAll('.vsx-item');
    if (e.key === 'Escape') { drop.hidden = true; return; }
    if (drop.hidden || !items.length) { return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      active = (active + (e.key === 'ArrowDown' ? 1 : (active < 0 ? 0 : -1)) + items.length) % items.length;
      Array.prototype.forEach.call(items, function (el, i) { el.classList.toggle('is-active', i === active); });
      items[active].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter' && active >= 0) {
      e.preventDefault();
      window.location.href = items[active].href;
    }
  });
  document.addEventListener('click', function (e) { if (!form.contains(e.target)) { drop.hidden = true; } });
})();
</script>