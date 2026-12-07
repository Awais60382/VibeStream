<?php
include __DIR__ . '/header.php';
require_once __DIR__ . '/sidebar-navigation.php';

$period = in_array(($_GET['period'] ?? 'all'), ['all', 'month', 'week'], true) ? (string)$_GET['period'] : 'all';
$viewer = trim((string)($_SESSION['username'] ?? ''));
$rows = [];
$loadError = false;
try {
    $lbPdo = vs_premium_pdo();
    if ($lbPdo) {
        vs_premium_ensure($lbPdo);
        $rows = vs_rewards_decorate_leaders(vs_rewards_leaderboard($lbPdo, 50, $period), $viewer, $lbPdo);
    } else {
        $loadError = true;
    }
} catch (Throwable $e) {
    error_log('Leaderboard page failed: ' . $e->getMessage());
    $loadError = true;
}
$periodLabels = ['all' => 'All time', 'month' => 'This month', 'week' => 'Last 7 days'];
$h = static function ($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?>
<style>
@import url("sidebar.css");
html:not([data-theme="light"]){--lb-bg:#06030f;--lb-sidebar:linear-gradient(180deg,#0c0720,#06030f);--lb-text:#f7f3ff;--lb-muted:#b9acd9;--lb-line:rgba(184,107,255,.32);--lb-card:linear-gradient(145deg,rgba(30,12,62,.94),rgba(10,6,26,.96));--lb-gold:#ffc23d;--lb-hero:radial-gradient(700px 360px at 85% 0,rgba(168,85,247,.4),transparent 70%),radial-gradient(520px 340px at 0 100%,rgba(255,46,147,.2),transparent 70%),linear-gradient(135deg,#150a33,#07040f)}
html[data-theme="light"]{--lb-bg:#f6f2ff;--lb-sidebar:linear-gradient(180deg,#fff,#f4f0ff);--lb-text:#1a1035;--lb-muted:#5d5580;--lb-line:rgba(123,47,214,.28);--lb-card:linear-gradient(145deg,#fff,#f6f0ff);--lb-gold:#8a5a00;--lb-hero:radial-gradient(700px 360px at 85% 0,rgba(168,85,247,.22),transparent 70%),linear-gradient(135deg,#fff,#f1e9ff)}
html body{background-color:var(--lb-bg);background-image:var(--lb-hero);background-attachment:fixed;color:var(--lb-text)}
.lb-layout{display:flex;align-items:flex-start}
.lb-layout>.app-sidebar{flex:0 0 206px;width:206px;position:sticky!important;top:74px!important;height:calc(100vh - 74px);margin-top:74px;overflow-y:auto;transform:none!important;z-index:1;border-right:1px solid var(--lb-line);padding:8px 0;box-sizing:border-box;background:var(--lb-sidebar)}
.lb-layout .sidebar-top{display:none}
.lb-layout .app-sidebar a{color:inherit;text-decoration:none}
.lb-page{flex:1;min-width:0;max-width:820px;margin:0 auto;padding:20px clamp(12px,2vw,24px) 56px}
.lb-back{display:inline-block;margin-bottom:12px;color:var(--lb-muted);font-weight:700;text-decoration:none}
.lb-back:hover{color:var(--lb-text)}
.lb-card{border:1px solid var(--lb-line);border-radius:20px;background:var(--lb-card);padding:20px 22px;box-shadow:0 16px 44px -24px rgba(168,85,247,.75)}
.lb-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.lb-head h1{margin:0;font-size:clamp(24px,3.4vw,34px)}
.lb-tabs{display:flex;gap:6px}
.lb-tabs a{padding:6px 14px;border:1px solid var(--lb-line);border-radius:999px;color:var(--lb-muted);font-size:13px;font-weight:700;text-decoration:none}
.lb-tabs a.is-on{background:linear-gradient(90deg,#ff2e93,#a855f7);border-color:transparent;color:#fff}
.lb-note{color:var(--lb-muted);font-size:13px;margin:8px 0 14px}
.lb-list{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.lb-list li{display:flex;align-items:center;gap:12px;padding:10px 12px;border:1px solid var(--lb-line);border-radius:14px;background:rgba(168,85,247,.07)}
.lb-list li.is-me{border-color:rgba(255,176,32,.7);background:rgba(255,176,32,.1)}
.lb-rank{width:30px;height:30px;flex:0 0 30px;border-radius:50%;display:grid;place-items:center;font-weight:800;font-size:13px;background:rgba(168,85,247,.25)}
.lb-list li:nth-child(1) .lb-rank{background:linear-gradient(135deg,#ffe27a,#e79300);color:#2a1300}
.lb-list li:nth-child(2) .lb-rank{background:linear-gradient(135deg,#e9e9ff,#9aa3d6);color:#2a1300}
.lb-list li:nth-child(3) .lb-rank{background:linear-gradient(135deg,#ffb27a,#c4622a);color:#2a1300}
.lb-av{width:34px;height:34px;flex:0 0 34px;border-radius:50%;object-fit:cover}
.lb-name{flex:1;min-width:0;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.lb-you{margin-left:6px;padding:1px 8px;border-radius:999px;background:rgba(255,176,32,.2);color:var(--lb-gold);font-size:11px;font-weight:800}
.lb-pts{color:var(--lb-gold);font-weight:800;white-space:nowrap}
.lb-empty{padding:24px 8px;text-align:center;color:var(--lb-muted)}
@media(max-width:900px){.lb-layout>.app-sidebar{display:none}}
</style>
<div class="lb-layout">
<?php vs_render_sidebar('premium'); ?>
<main class="lb-page">
  <a class="lb-back" href="premium-points.php">&larr; Back to Rewards</a>
  <section class="lb-card" aria-labelledby="lbTitle">
    <div class="lb-head">
      <h1 id="lbTitle">&#127942; Top Earners</h1>
      <nav class="lb-tabs" aria-label="Leaderboard period">
        <?php foreach ($periodLabels as $key => $label): ?>
          <a href="leaderboard.php?period=<?= $h($key) ?>"<?= $key === $period ? ' class="is-on" aria-current="page"' : '' ?>><?= $h($label) ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
    <p class="lb-note">Ranked by points earned, not your current balance. Updates about once a minute.</p>
    <?php if ($loadError): ?>
      <p class="lb-empty">The leaderboard could not be loaded right now. Please try again later.</p>
    <?php elseif (!$rows): ?>
      <p class="lb-empty">No earners yet. Be the first!</p>
    <?php else: ?>
      <ol class="lb-list">
        <?php foreach ($rows as $i => $row): ?>
          <li<?= !empty($row['me']) ? ' class="is-me"' : '' ?>>
            <span class="lb-rank"><?= (int)($i + 1) ?></span>
            <?php if (!empty($row['avatar'])): ?><img class="lb-av" src="<?= $h($row['avatar']) ?>" alt="" loading="lazy"><?php endif; ?>
            <span class="lb-name"><?= $h($row['name']) ?><?= !empty($row['vip']) ? ' &#128081;' : '' ?><?php if (!empty($row['me'])): ?><span class="lb-you">You</span><?php endif; ?></span>
            <span class="lb-pts"><?= number_format((int)$row['points']) ?> pts</span>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </section>
</main>
</div>
</body>
</html>
