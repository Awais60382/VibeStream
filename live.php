<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/live-store.php';
require_once __DIR__ . '/youtube-api.php';
if (is_file(__DIR__ . '/vip-badge.php')) {
    require_once __DIR__ . '/vip-badge.php';
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$username = trim((string)($_SESSION['username'] ?? $_SESSION['AdminUsername'] ?? ''));
$streamId = (int)($_GET['stream'] ?? 0);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
if (empty($_SESSION['live_csrf'])) {
    $_SESSION['live_csrf'] = bin2hex(random_bytes(32));
}
$liveCsrf = $_SESSION['live_csrf'];

try {
    vs_live_ensure($pdo);
    $hasCat = false;
    try {
        $hasCat = (bool)$pdo->query("SHOW COLUMNS FROM live_streams LIKE 'category'")->fetch();
        if (!$hasCat) {
            $pdo->exec("ALTER TABLE live_streams ADD COLUMN category VARCHAR(60) NOT NULL DEFAULT ''");
            $hasCat = true;
        }
    } catch (Throwable $e) {}
    if ($streamId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM live_streams WHERE id = ? LIMIT 1');
        $stmt->execute([$streamId]);
        $activeStream = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } else {
        $activeStream = $pdo->query(
            "SELECT * FROM live_streams WHERE status = 'live' ORDER BY started_at DESC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$activeStream) {
        $stmt = $pdo->prepare(
            "SELECT * FROM live_streams WHERE status = 'scheduled' ORDER BY scheduled_at ASC LIMIT 1"
        );
        $stmt->execute();
        $activeStream = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $streams = $pdo->query(
        "SELECT id, username, title, description, thumbnail_url, status, scheduled_at, started_at, viewer_count" . ($hasCat ? ', category' : '') . "
         FROM live_streams WHERE status IN ('live', 'scheduled') ORDER BY status = 'live' DESC, started_at DESC, scheduled_at ASC LIMIT 50"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $error) {
    $hasCat = $hasCat ?? false;
    $activeStream = null;
    $streams = [];
    error_log('live.php: ' . $error->getMessage());
}

function vs_live_youtube_id(string $url): string {
    if (!preg_match('#(?:youtu\.be/|youtube\.com/(?:watch\?v=|shorts/|embed/|live/))([A-Za-z0-9_-]{11})#i', $url, $matches)) return '';
    return $matches[1];
}
function vs_live_embed_url(string $url, bool $autoplay = true): string {
    $youtubeId = vs_live_youtube_id($url);
    if ($youtubeId !== '') return 'https://www.youtube-nocookie.com/embed/' . rawurlencode($youtubeId) . ($autoplay ? '?autoplay=1&mute=1&rel=0' : '?rel=0');
    return $url;
}
function vs_live_duration(?string $from, ?string $to): string {
    $a = $from ? strtotime($from) : false; $b = $to ? strtotime($to) : false;
    if (!$a || !$b || $b < $a) return '';
    $d = $b - $a; $h2 = (int)floor($d / 3600); $m = (int)floor(($d % 3600) / 60);
    if ($h2 > 0) return $h2 . 'h ' . $m . 'm';
    return $m > 0 ? $m . 'm' : 'under a minute';
}
function vs_live_ago(?string $when): string {
    $ts = $when ? strtotime($when) : false;
    if (!$ts) return '';
    $d = max(0, time() - $ts);
    if ($d < 60) return 'just now';
    if ($d < 3600) return floor($d / 60) . 'm ago';
    if ($d < 86400) return floor($d / 3600) . 'h ago';
    return floor($d / 86400) . 'd ago';
}

$activeStreamUrl = $activeStream ? trim((string)$activeStream['stream_url']) : '';
$activeThumbnailUrl = $activeStream ? trim((string)$activeStream['thumbnail_url']) : '';
$activeYoutubeId = $activeThumbnailUrl !== '' ? vs_live_youtube_id($activeThumbnailUrl) : '';
$activePlayableUrl = $activeStreamUrl !== '' ? $activeStreamUrl : ($activeYoutubeId !== '' ? $activeThumbnailUrl : '');
$isLive = $activeStream && $activeStream['status'] === 'live';
$isEnded = $activeStream && $activeStream['status'] === 'ended';
$isMine = $activeStream && !$isEnded && $username !== '' && strcasecmp((string)$activeStream['username'], $username) === 0;
$chatOn = $username !== '' && $isLive;
$ytThumb = '';
if ($activeStream && $activeThumbnailUrl !== '') {
    $yid = vs_live_youtube_id($activeThumbnailUrl);
    $ytThumb = $yid !== '' ? 'https://i.ytimg.com/vi/' . rawurlencode($yid) . '/hqdefault.jpg' : $activeThumbnailUrl;
}
$desc = $activeStream ? trim((string)$activeStream['description']) : '';
$descLong = mb_strlen($desc) > 130 || substr_count($desc, "\n") > 1;
$creatorName = $activeStream ? (string)$activeStream['username'] : '';
$initial = $creatorName !== '' ? mb_strtoupper(mb_substr($creatorName, 0, 1)) : 'L';
$creatorAvatar = '';
if ($creatorName !== '') {
    try {
        if (!function_exists('avatar_url') && is_file(__DIR__ . '/avatar.php')) require_once __DIR__ . '/avatar.php';
        if (function_exists('avatar_url')) $creatorAvatar = trim((string)avatar_url($creatorName));
    } catch (Throwable $avatarError) { error_log('live.php avatar: ' . $avatarError->getMessage()); }
}
$dbRef = $pdo ?? null;
$vipBadge = static function (string $name, int $size = 16) use ($dbRef): string {
    return ($name !== '' && function_exists('vs_vip_badge')) ? vs_vip_badge($name, $dbRef, $size) : '';
};
$ringOpen  = ($creatorName !== '' && function_exists('vs_vip_ring_open'))  ? vs_vip_ring_open($creatorName,  $dbRef, 62) : '';
$ringClose = ($creatorName !== '' && function_exists('vs_vip_ring_close')) ? vs_vip_ring_close($creatorName, $dbRef) : '';
$ytId = $activeStream ? vs_live_youtube_id($activePlayableUrl !== '' ? $activePlayableUrl : $activeThumbnailUrl) : '';
$yt = $ytId !== '' ? vs_yt_video_details($ytId) : null;
$ytViewers = $yt && $yt['concurrent_viewers'] !== null ? (int)$yt['concurrent_viewers'] : null;

// ---- Categories: defaults + site categories table (if any) + categories used by streams ----
$catNames = ['Music', 'Gaming', 'Movies', 'Comedy', 'Sports', 'News', 'Fashion', 'Education', 'Anime', 'Technology', 'Cooking', 'Travel', 'Entertainment'];
try {
    foreach ($pdo->query("SELECT name FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN) as $n) {
        $n = trim((string)$n); if ($n !== '') $catNames[] = $n;
    }
} catch (Throwable $e) {}
foreach ($streams as $st) { $n = trim((string)($st['category'] ?? '')); if ($n !== '') $catNames[] = $n; }
$seen = []; $categories = [];
foreach ($catNames as $n) { $k = mb_strtolower($n); if (!isset($seen[$k])) { $seen[$k] = true; $categories[] = $n; } }
$catCounts = [];
foreach ($streams as $st) { $k = mb_strtolower(trim((string)($st['category'] ?? ''))); if ($k !== '') $catCounts[$k] = ($catCounts[$k] ?? 0) + 1; }

$catIcons = [
  'music' => ['#8b5cf6', '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>'],
  'gaming' => ['#f59e0b', '<rect x="2" y="7" width="20" height="11" rx="5"/><path d="M7 10v4M5 12h4"/><path d="M16 11h.01M18 13h.01"/>'],
  'movies' => ['#ef4444', '<rect x="3" y="5" width="18" height="15" rx="2"/><path d="M3 10h18M8 5l-2 5M14 5l-2 5"/>'],
  'comedy' => ['#eab308', '<circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 3 4 3 4-3 4-3M9 9.5h.01M15 9.5h.01"/>'],
  'sports' => ['#10b981', '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 01-10 0zM7 6H4v1a3 3 0 003 3M17 6h3v1a3 3 0 01-3 3"/>'],
  'news' => ['#3b82f6', '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 9h6M7 13h10M7 16h10"/>'],
  'fashion' => ['#d946ef', '<path d="M8 3L3 6l2 4 3-1v12h8V9l3 1 2-4-5-3a4 4 0 01-8 0z"/>'],
  'education' => ['#0ea5e9', '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11.5V16c0 1.5 3 3 6 3s6-1.5 6-3v-4.5"/>'],
  'anime' => ['#ec4899', '<path d="M12 3l2 6 6 2-6 2-2 6-2-6-6-2 6-2z"/>'],
  'technology' => ['#06b6d4', '<rect x="4" y="5" width="16" height="11" rx="2"/><path d="M2 20h20"/>'],
  'cooking' => ['#f97316', '<path d="M4 11h16v2a6 6 0 01-6 6h-4a6 6 0 01-6-6zM8 7c0-2 2-2 2-4M13 7c0-2 2-2 2-4"/>'],
  'travel' => ['#14b8a6', '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/>'],
];
$catIconFor = static function (string $name) use ($catIcons): array {
    return $catIcons[mb_strtolower($name)] ?? ['#a78bfa', '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1"/>'];
};

$extraCss = <<<'CSS'
/* ── Live page: follows the site's light / dark theme ── */
.lv-page{
  --lv-red:#e02020; --lv-red-glow:rgba(224,32,32,.45);
  --lv-text:#f1f1f1; --lv-muted:#9a9aa3; --lv-card:#161616; --lv-field:#1e1e1e;
  --lv-border:rgba(255,255,255,.09); --lv-chip:#1e1e26; --lv-chip-border:rgba(255,255,255,.12);
  --lv-count:rgba(255,255,255,.1); --lv-active-bg:#e02020; --lv-active-text:#fff;
  --lv-shadow:0 8px 28px rgba(0,0,0,.5);
  color:var(--lv-text); padding:0 28px 60px; max-width:1500px; margin:0 auto; width:100%; box-sizing:border-box;
}
html[data-theme="light"] .lv-page{
  --lv-text:#1a1a22; --lv-muted:#666672; --lv-card:#ffffff; --lv-field:#f3f3f8;
  --lv-border:rgba(0,0,0,.1); --lv-chip:#f1eefe; --lv-chip-border:#d8d2f3;
  --lv-count:rgba(0,0,0,.07); --lv-active-bg:#111111; --lv-active-text:#fff;
  --lv-shadow:0 8px 24px rgba(30,20,80,.14); --lv-red-glow:rgba(224,32,32,.28);
}

/* Header */
.lv-header{display:flex;align-items:center;gap:20px;padding:28px 0 22px}
.lv-header-icon{width:56px;height:56px;display:grid;place-items:center;background:rgba(224,32,32,.12);border-radius:14px;border:1px solid rgba(224,32,32,.3);flex-shrink:0}
.lv-header-icon svg{width:30px;height:30px}
.lv-header-text h1{margin:0;font-size:32px;font-weight:800;letter-spacing:-.5px}
.lv-header-text p{margin:4px 0 0;color:var(--lv-muted);font-size:14px}
.lv-go-live{margin-left:auto;display:inline-flex;align-items:center;gap:10px;padding:14px 26px;background:var(--lv-red);color:#fff;font-weight:800;font-size:15px;border-radius:10px;border:0;cursor:pointer;box-shadow:0 0 20px var(--lv-red-glow);text-decoration:none;transition:filter .15s}
.lv-go-live:hover{filter:brightness(1.12);color:#fff}
.lv-go-live svg{width:20px;height:20px;fill:none;stroke:#fff;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}

/* Category chips — every category visible, wraps onto extra rows */
.lv-tabs{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:26px}
.lv-tab{display:inline-flex;align-items:center;gap:9px;padding:9px 16px;border-radius:12px;border:1px solid var(--lv-chip-border);background:var(--lv-chip);color:var(--lv-text);font:inherit;font-size:15px;font-weight:600;cursor:pointer;transition:border-color .15s,transform .15s,box-shadow .15s}
.lv-tab svg{width:20px;height:20px;fill:none;stroke:var(--c,currentColor);stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round;flex:0 0 auto}
.lv-tab .n{min-width:26px;height:26px;padding:0 7px;display:inline-grid;place-items:center;border-radius:999px;background:var(--lv-count);font-size:13px;font-weight:700;color:var(--lv-muted)}
.lv-tab:hover{border-color:var(--lv-red);transform:translateY(-1px)}
.lv-tab:focus-visible{outline:2px solid var(--lv-red);outline-offset:2px}
.lv-tab.active{background:var(--lv-active-bg);border-color:var(--lv-active-bg);color:var(--lv-active-text)}
.lv-tab.active .n{background:rgba(255,255,255,.2);color:var(--lv-active-text)}
.lv-tab.active svg{stroke:var(--lv-active-text)}
.lv-tab.is-empty:not(.active){opacity:.8}

/* Grid + cards */
.lv-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px}
.lv-card{border-radius:14px;overflow:hidden;background:var(--lv-card);border:1px solid var(--lv-border);text-decoration:none;color:var(--lv-text);display:block;transition:transform .18s,border-color .18s,box-shadow .18s}
.lv-card:hover{transform:translateY(-4px);border-color:rgba(224,32,32,.5);box-shadow:var(--lv-shadow)}
.lv-thumb-wrap{position:relative;aspect-ratio:16/9;overflow:hidden;background:#111}
.lv-thumb-wrap img{width:100%;height:100%;object-fit:cover;display:block}
.lv-thumb-fallback{width:100%;height:100%;background:radial-gradient(circle at 40% 45%,rgba(224,32,32,.35),rgba(13,13,13,.92) 60%);display:grid;place-items:center;font-size:44px}
.lv-badge-wrap{position:absolute;top:10px;left:10px;display:flex;gap:6px}
.lv-badge{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:6px;background:var(--lv-red);color:#fff;font-size:11px;font-weight:900;letter-spacing:.06em}
.lv-badge::before{content:'';width:7px;height:7px;border-radius:50%;background:#fff;animation:lv-pulse 1.4s ease infinite}
.lv-badge.scheduled{background:#6d28d9}.lv-badge.scheduled::before{animation:none}
.lv-viewers-chip{position:absolute;top:10px;right:10px;display:inline-flex;align-items:center;gap:5px;padding:5px 10px;background:rgba(0,0,0,.72);backdrop-filter:blur(4px);border-radius:6px;color:#fff;font-size:12px;font-weight:700}
.lv-viewers-chip svg{width:14px;height:14px;fill:none;stroke:#ccc;stroke-width:2}
.lv-card-foot{display:flex;align-items:center;gap:12px;padding:14px 16px}
.lv-creator-av{flex:0 0 40px;width:40px;height:40px;border-radius:50%;display:grid;place-items:center;font-size:17px;font-weight:800;color:#0d0d0d}
.lv-card-meta{flex:1;min-width:0}
.lv-card-title{font-size:15px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:3px}
.lv-card-sub{color:var(--lv-muted);font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.lv-card-dots{flex-shrink:0;width:32px;height:32px;border-radius:8px;display:grid;place-items:center;background:transparent;border:1px solid transparent;cursor:pointer;color:var(--lv-muted)}
.lv-card-dots:hover{background:var(--lv-field);border-color:var(--lv-border);color:var(--lv-text)}
.lv-card-dots svg{width:18px;height:18px;fill:currentColor}
.lv-empty-state{grid-column:1/-1;text-align:center;padding:60px 20px;border:1px dashed var(--lv-border);border-radius:14px;color:var(--lv-muted)}
.lv-empty-state strong{display:block;font-size:18px;color:var(--lv-text);margin-bottom:8px}

/* Creator controls */
.lv-controls{margin-top:32px;border:1px solid var(--lv-border);border-radius:14px;background:var(--lv-card);overflow:hidden}
.lv-controls summary{display:flex;align-items:center;gap:12px;padding:18px 24px;cursor:pointer;list-style:none;font-size:16px;font-weight:800}
.lv-controls[open] summary{border-bottom:1px solid var(--lv-border)}
.lv-controls summary::-webkit-details-marker{display:none}
.lv-controls summary i{width:12px;height:12px;border-radius:50%;background:var(--lv-red);box-shadow:0 0 10px var(--lv-red-glow)}
.lv-controls summary::after{content:'';margin-left:auto;width:10px;height:10px;border-right:2px solid var(--lv-muted);border-bottom:2px solid var(--lv-muted);transform:rotate(45deg);transition:transform .15s}
.lv-controls[open] summary::after{transform:rotate(-135deg)}
.lv-creator-form{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:14px 16px;padding:22px 24px;align-items:end}
.lv-cf{display:grid;gap:7px;font-size:13px;font-weight:700;color:var(--lv-muted)}
.lv-cf.c4{grid-column:span 4}.lv-cf.c3{grid-column:span 3}.lv-cf.c6{grid-column:span 6}.lv-cf.c12{grid-column:1/-1}
.lv-creator-form input,.lv-creator-form textarea,.lv-creator-form select{width:100%;box-sizing:border-box;min-height:46px;border:1px solid var(--lv-border);border-radius:10px;padding:11px 14px;background:var(--lv-field);color:var(--lv-text);font:inherit}
.lv-creator-form input:focus,.lv-creator-form textarea:focus,.lv-creator-form select:focus{outline:0;border-color:var(--lv-red);box-shadow:0 0 0 3px rgba(224,32,32,.18)}
.lv-creator-form textarea{min-height:84px;resize:vertical}
.lv-cf-thumb{display:flex;align-items:center;gap:10px}
.lv-cf-thumb img{flex:0 0 auto;width:90px;height:52px;object-fit:cover;border-radius:8px;border:1px solid var(--lv-border)}
.lv-form-btns{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.lv-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:46px;padding:0 22px;border-radius:10px;border:1px solid var(--lv-border);background:var(--lv-field);color:var(--lv-text);font:inherit;font-weight:700;cursor:pointer}
.lv-btn:hover{border-color:rgba(224,32,32,.5)}
.lv-btn.primary{border:0;background:var(--lv-red);color:#fff}
.lv-btn.go{border:0;background:linear-gradient(135deg,#ff2a32,#c8003d);color:#fff}
.lv-btn[hidden]{display:none}
.lv-form-status{color:var(--lv-muted);font-size:13px}

@keyframes lv-pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.5;transform:scale(.8)}}
@media(max-width:1100px){.lv-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.lv-cf.c4,.lv-cf.c3{grid-column:span 6}}
@media(max-width:700px){
  .lv-page{padding:0 12px 48px}.lv-header{flex-wrap:wrap;gap:14px}.lv-go-live{width:100%;justify-content:center;order:3}
  .lv-grid{grid-template-columns:1fr}.lv-cf.c4,.lv-cf.c3,.lv-cf.c6{grid-column:1/-1}.lv-creator-form{padding:14px}.lv-btn{flex:1 1 130px}
  .lv-tabs{gap:8px}.lv-tab{padding:8px 12px;font-size:14px}
}
@media(prefers-reduced-motion:reduce){.lv-badge::before{animation:none}.lv-card,.lv-tab{transition:none}}
CSS;

vs_page_start('Live', 'live', $extraCss);
?>
<div class="lv-page">

  <!-- Page header -->
  <div class="lv-header">
    <div class="lv-header-icon">
      <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="2"/><path d="M16.2 7.8a6 6 0 010 8.4M7.8 16.2a6 6 0 010-8.4M19 5a10 10 0 010 14M5 19A10 10 0 015 5" fill="none" stroke="#ff2a2a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </div>
    <div class="lv-header-text">
      <h1>Live</h1>
      <p>Browse all live streams and shorts</p>
    </div>
    <?php if ($username !== ''): ?>
    <a class="lv-go-live" href="#lv-creator-controls">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 10l4.553-2.07A1 1 0 0121 8.9V15.1a1 1 0 01-1.447.97L15 14M5 8h7a2 2 0 012 2v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4a2 2 0 012-2z"/></svg>
      Go Live
    </a>
    <?php endif; ?>
  </div>

  <!-- Category filter chips (all categories) -->
  <div class="lv-tabs" role="tablist" id="lvTabs" aria-label="Filter by category">
    <button class="lv-tab active" role="tab" aria-selected="true" data-cat="all"><span>All</span><span class="n"><?= count($streams) ?></span></button>
    <?php foreach ($categories as $cat):
      [$ic, $ip] = $catIconFor($cat);
      $cn = $catCounts[mb_strtolower($cat)] ?? 0; ?>
      <button class="lv-tab<?= $cn === 0 ? ' is-empty' : '' ?>" role="tab" aria-selected="false" data-cat="<?= $h(mb_strtolower($cat)) ?>" style="--c:<?= $h($ic) ?>">
        <svg viewBox="0 0 24 24" aria-hidden="true"><?= $ip ?></svg><span><?= $h($cat) ?></span><span class="n"><?= (int)$cn ?></span>
      </button>
    <?php endforeach; ?>
  </div>

  <!-- Live stream grid -->
  <div class="lv-grid" id="lvGrid">
    <?php if ($streams): ?>
      <?php
      $palette = ['#c084fc','#22d3ee','#34d399','#f472b6','#fbbf24','#60a5fa','#f97316','#e879f9'];
      foreach ($streams as $stream):
        $cardThumb = '';
        $cardYtId = '';
        if ($stream['thumbnail_url'] !== '') {
          $cardYtId = vs_live_youtube_id((string)$stream['thumbnail_url']);
          $cardThumb = $cardYtId !== '' ? 'https://i.ytimg.com/vi/' . rawurlencode($cardYtId) . '/hqdefault.jpg' : $stream['thumbnail_url'];
        }
        $cardIsLive = $stream['status'] === 'live';
        $vc = (int)$stream['viewer_count'];
        $vcStr = $vc >= 1000 ? round($vc / 1000, 1) . 'K' : (string)$vc;
        $catLabel = trim((string)($stream['category'] ?? ''));
        $catShow = $catLabel !== '' ? $catLabel : ($cardIsLive ? 'Live' : 'Scheduled');
        $cardInitial = strtoupper(substr((string)$stream['username'], 0, 1) ?: 'L');
        $hval = 0; foreach (str_split((string)$stream['username']) as $ch) $hval = ($hval * 31 + ord($ch)) & 0x7fffffff;
        $avColor = $palette[$hval % count($palette)];
        $timeAgo = $cardIsLive ? vs_live_ago($stream['started_at']) : ($stream['scheduled_at'] ? date('M j, g:i A', strtotime($stream['scheduled_at'])) : 'Scheduled');
      ?>
        <a class="lv-card" href="live.php?stream=<?= (int)$stream['id'] ?>" data-cat="<?= $h(mb_strtolower($catLabel)) ?>">
          <div class="lv-thumb-wrap">
            <?php if ($cardThumb !== ''): ?>
              <img src="<?= $h($cardThumb) ?>" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('div'),{className:'lv-thumb-fallback',textContent:'📺'}))">
            <?php else: ?>
              <div class="lv-thumb-fallback">📺</div>
            <?php endif; ?>
            <!-- LIVE / SCHEDULED badge -->
            <div class="lv-badge-wrap">
              <span class="lv-badge<?= $cardIsLive ? '' : ' scheduled' ?>"><?= $cardIsLive ? 'LIVE' : 'UPCOMING' ?></span>
            </div>
            <!-- Viewer count chip -->
            <?php if ($cardIsLive): ?>
            <div class="lv-viewers-chip">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
              <?= $h($vcStr) ?>
            </div>
            <?php endif; ?>
          </div>
          <div class="lv-card-foot">
            <span class="lv-creator-av" style="background:<?= $h($avColor) ?>" aria-hidden="true"><?= $h($cardInitial) ?></span>
            <div class="lv-card-meta">
              <div class="lv-card-title"><?= $h($stream['title']) ?></div>
              <div class="lv-card-sub"><?= $h($catShow) ?> &bull; <?= $h($timeAgo) ?></div>
            </div>
            <button class="lv-card-dots" aria-label="More options" onclick="event.preventDefault()">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="12" cy="19" r="1.5"/></svg>
            </button>
          </div>
        </a>
      <?php endforeach; ?>
    <?php else: ?>
      <div class="lv-empty-state">
        <strong>No live streams yet</strong>
        Go live to be the first on the platform.
      </div>
    <?php endif; ?>
  </div>

  <!-- Creator Controls -->
  <?php if ($username !== ''): ?>
  <details class="lv-controls" id="lv-creator-controls"<?= $isMine ? ' open' : '' ?>>
    <summary><i></i>Creator Live Controls</summary>
    <form class="lv-creator-form" id="liveForm">
      <input type="hidden" name="csrf" value="<?= $h($liveCsrf) ?>">
      <label class="lv-cf c4">Stream Title
        <input name="title" maxlength="160" placeholder="Your stream title" required value="<?= $h($isMine ? $activeStream['title'] : '') ?>">
      </label>
      <label class="lv-cf c4">Stream URL
        <input name="stream_url" type="url" placeholder="https://www.youtube.com/watch?v=..." value="<?= $h($isMine && trim((string)$activeStream['stream_url']) !== '' ? $activeStream['stream_url'] : 'https://www.youtube.com/') ?>">
      </label>
      <div class="lv-cf c4">Thumbnail
        <div class="lv-cf-thumb">
          <?php if ($isMine && $ytThumb !== ''): ?><img src="<?= $h($ytThumb) ?>" alt="" onerror="this.style.display='none'"><?php endif; ?>
          <input name="thumbnail_url" type="url" placeholder="Thumbnail URL" value="<?= $h($isMine ? $activeStream['thumbnail_url'] : '') ?>">
        </div>
      </div>
      <label class="lv-cf c4">Schedule
        <input name="scheduled_at" type="datetime-local" value="<?= $h($isMine && $activeStream['scheduled_at'] ? date('Y-m-d\TH:i', strtotime($activeStream['scheduled_at'])) : '') ?>">
      </label>
      <label class="lv-cf c4">Category
        <select name="category">
          <option value="">Choose a category</option>
          <?php $myCat = $isMine ? mb_strtolower(trim((string)($activeStream['category'] ?? ''))) : ''; foreach ($categories as $cat): ?>
            <option value="<?= $h($cat) ?>"<?= $myCat === mb_strtolower($cat) ? ' selected' : '' ?>><?= $h($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="lv-cf c12">Description
        <textarea name="description" maxlength="1000" rows="3" placeholder="Describe your live stream"><?= $h($isMine ? $activeStream['description'] : '') ?></textarea>
      </label>
      <div class="lv-form-btns">
        <button type="submit" class="lv-btn primary">Save Stream</button>
        <button type="button" id="ytFetch" class="lv-btn">Fetch from YouTube</button>
        <button type="button" id="goLiveButton" class="lv-btn go" <?= $isMine && $activeStream['status'] === 'scheduled' ? '' : 'hidden' ?>>▶ Go Live</button>
        <button type="button" id="endLiveButton" class="lv-btn go" <?= $isMine && $isLive ? '' : 'hidden' ?>>■ End Stream</button>
        <span class="lv-form-status" id="lvStatus" role="status"></span>
      </div>
    </form>
  </details>
  <?php endif; ?>

</div>

<script>
(() => {
  const streamId = <?= $activeStream ? (int)$activeStream['id'] : 0 ?>;
  const streamIsLive = <?= $isLive ? 'true' : 'false' ?>;
  const form = document.getElementById('liveForm');
  const statusEl = document.getElementById('lvStatus');
  const liveCsrf = <?= json_encode($liveCsrf, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  let savedId = <?= $activeStream && $isMine ? (int)$activeStream['id'] : 0 ?>;

  const say = (t) => { if (statusEl) statusEl.textContent = t || ''; };
  const isYtHome = (u) => /^https?:\/\/(www\.|m\.)?youtube\.com\/?$/i.test((u || '').trim());

  // ── Category filter chips ──
  const tabs = document.querySelectorAll('.lv-tab');
  const cards = document.querySelectorAll('.lv-card');
  const grid = document.getElementById('lvGrid');
  const noMatch = document.createElement('div');
  noMatch.className = 'lv-empty-state';
  noMatch.hidden = true;
  noMatch.innerHTML = '<strong>Nothing live in this category</strong>Try another category or check back soon.';
  grid.append(noMatch);
  tabs.forEach(tab => tab.addEventListener('click', () => {
    tabs.forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected', 'false'); });
    tab.classList.add('active'); tab.setAttribute('aria-selected', 'true');
    const cat = tab.dataset.cat; let shown = 0;
    cards.forEach(card => {
      const ok = cat === 'all' || card.dataset.cat === cat;
      card.style.display = ok ? '' : 'none';
      if (ok) shown++;
    });
    noMatch.hidden = shown > 0 || cards.length === 0;
  }));

  // ── Creator form: Save ──
  if (form) form.addEventListener('submit', async (e) => {
    e.preventDefault();
    say('Saving...');
    if (isYtHome(form.elements.stream_url.value)) form.elements.stream_url.value = ''; // bare homepage is not a stream
    const body = new URLSearchParams(new FormData(form));
    body.set('action', 'save');
    if (savedId) body.set('id', String(savedId));
    try {
      const r = await fetch('live-api.php?action=save', { method: 'POST', body });
      const d = await r.json();
      if (!d.ok) return alert(d.error || 'Could not save stream');
      savedId = d.id;
      document.getElementById('goLiveButton').hidden = false;
      say('Saved ✓');
    } catch { alert('Could not save stream'); }
  });

  // ── Go live / End stream ──
  async function control(action) {
    if (!savedId && !streamId) return;
    const body = new URLSearchParams({ action, id: String(savedId || streamId), csrf: liveCsrf });
    const r = await fetch('live-api.php?action=' + action, { method: 'POST', body });
    const d = await r.json();
    if (!d.ok) return alert(d.error || 'Could not update stream');
    location.href = 'live.php?stream=' + (savedId || streamId);
  }
  document.getElementById('goLiveButton')?.addEventListener('click', () => control('go_live'));
  document.getElementById('endLiveButton')?.addEventListener('click', async (e) => {
    if (!confirm('End this stream? Viewers will be disconnected and chat will close.')) return;
    const btn = e.currentTarget; btn.disabled = true; say('Ending...');
    try { await control('end'); } finally { btn.disabled = false; }
  });

  // ── YouTube auto-fill ──
  const ytFetch = document.getElementById('ytFetch');
  if (ytFetch && form) ytFetch.addEventListener('click', async () => {
    const link = form.elements.stream_url?.value?.trim() || form.elements.thumbnail_url?.value?.trim();
    if (!link || isYtHome(link)) { say('Add the video or live link after youtube.com/ (for example https://www.youtube.com/watch?v=VIDEO_ID).'); form.elements.stream_url.focus(); return; }
    say('Fetching from YouTube...');
    try {
      const r = await fetch('live-api.php?action=yt_lookup&url=' + encodeURIComponent(link), { credentials: 'same-origin', cache: 'no-store' });
      const d = await r.json();
      if (!d.ok) { say(d.error || 'YouTube lookup failed.'); return; }
      const v = d.video;
      if (v.title) form.elements.title.value = v.title.slice(0, 160);
      if (v.description) form.elements.description.value = v.description.slice(0, 1000);
      if (v.thumbnail) form.elements.thumbnail_url.value = v.thumbnail;
      if (v.live_status === 'upcoming' && v.scheduled_start) {
        const dt = new Date(v.scheduled_start);
        if (!isNaN(dt)) {
          const p = n => String(n).padStart(2,'0');
          form.elements.scheduled_at.value = dt.getFullYear() + '-' + p(dt.getMonth()+1) + '-' + p(dt.getDate()) + 'T' + p(dt.getHours()) + ':' + p(dt.getMinutes());
        }
      }
      say('Filled from YouTube. Review and Save.');
    } catch { say('YouTube lookup failed.'); }
  });

  // ── Heartbeat (viewer counts) ──
  async function heartbeat() {
    if (!streamId) return;
    try {
      const r = await fetch('live-api.php?action=heartbeat&stream_id=' + streamId, { cache: 'no-store', credentials: 'same-origin' });
      const d = await r.json();
      if (d.ok && d.status && d.status !== 'live' && streamIsLive) { location.reload(); return; }
    } catch {}
  }
  if (streamId) {
    heartbeat();
    setInterval(heartbeat, 30000);
  }
})();
</script>
<?php vs_page_end(); ?>