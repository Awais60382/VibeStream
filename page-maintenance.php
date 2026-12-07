<?php
/**
 * page-maintenance.php (main site folder, next to site-branding.php)
 *
 * Puts ONE page of the site into maintenance mode (Shorts, Live, Premium ...) while the rest keeps working.
 * The owner switches pages on and off on adminpanel/platform-control.php (check boxes).
 * The list is stored in the branding settings under "maintenance_pages".
 * vs_maintenance_gate() (site-branding.php) calls vs_pm_gate() on every page, and signed-in admins are let through.
 */

/** Pages that appear in the site sidebar, and that can be put in maintenance one by one. */
function vs_pm_items(): array
{
    return [
        ['file' => 'index.php',             'label' => 'Home',                'icon' => 'bi-house-door',        'group' => 'Main'],
        ['file' => 'shorts.php',            'label' => 'Shorts',              'icon' => 'bi-lightning-charge',  'group' => 'Main'],
        ['file' => 'watch.php',             'label' => 'Watch',               'icon' => 'bi-play-btn',          'group' => 'Main'],
        ['file' => 'profile.php',           'label' => 'Your Channel',        'icon' => 'bi-person-badge',      'group' => 'You'],
        ['file' => 'history.php',           'label' => 'History',             'icon' => 'bi-clock-history',     'group' => 'You'],
        ['file' => 'watch-later.php',       'label' => 'Watch later',         'icon' => 'bi-clock',             'group' => 'You'],
        ['file' => 'playlists.php',         'label' => 'Playlists',           'icon' => 'bi-collection-play',   'group' => 'You'],
        ['file' => 'liked.php',             'label' => 'Liked videos',        'icon' => 'bi-hand-thumbs-up',    'group' => 'You'],
        ['file' => 'subscriptions.php',     'label' => 'All subscriptions',   'icon' => 'bi-person-video3',     'group' => 'You'],
        ['file' => 'upload.php',            'label' => 'Upload Video',        'icon' => 'bi-cloud-arrow-up',    'group' => 'You'],
        ['file' => 'live.php',              'label' => 'Live streams',        'icon' => 'bi-broadcast',         'group' => 'You'],
        ['file' => 'memberships.php',       'label' => 'Channel memberships', 'icon' => 'bi-shield-check',      'group' => 'You'],
        ['file' => 'creator-analytics.php', 'label' => 'Creator Analytics',   'icon' => 'bi-graph-up',          'group' => 'You'],
        ['file' => 'premium.php',           'label' => 'Premium',             'icon' => 'bi-gem',               'group' => 'You'],
        ['file' => 'premium-points.php',    'label' => 'Premium Points',      'icon' => 'bi-stars',             'group' => 'You'],
    ];
}

/** The sidebar item for a file name (case-insensitive), or null if that page cannot be switched. */
function vs_pm_item(string $file): ?array
{
    $file = strtolower(basename($file));
    foreach (vs_pm_items() as $item) {
        if ($item['file'] === $file) {
            return $item;
        }
    }
    return null;
}

function vs_pm_default_message(string $label): string
{
    return $label . ' is under maintenance. Please check back soon.';
}

/** Pages currently in maintenance: file => ['message' => ..., 'by' => ..., 'at' => unix time]. */
function vs_pm_active(?array $state = null): array
{
    $state = $state ?? vs_branding_state();
    $raw = $state['maintenance_pages'] ?? [];
    $out = [];
    if (!is_array($raw)) {
        return $out;
    }
    foreach (vs_pm_items() as $item) {
        $f = $item['file'];
        if (!isset($raw[$f]) || !is_array($raw[$f])) {
            continue;
        }
        $message = trim((string)($raw[$f]['message'] ?? ''));
        $out[$f] = [
            'message' => mb_substr($message !== '' ? $message : vs_pm_default_message($item['label']), 0, 300),
            'by'      => mb_substr(trim((string)($raw[$f]['by'] ?? '')), 0, 80),
            'at'      => (int)($raw[$f]['at'] ?? 0),
        ];
    }
    return $out;
}

/** Returns the state with one page switched on or off (it does not save; the caller saves). */
function vs_pm_with(array $state, string $file, bool $on, string $message, string $by): array
{
    $item = vs_pm_item($file);
    if ($item === null) {
        throw new RuntimeException('That page cannot be put in maintenance mode.');
    }
    $message = trim($message);
    if (mb_strlen($message) > 300) {
        throw new RuntimeException('The maintenance message can be at most 300 characters.');
    }
    $pages = vs_pm_active($state);
    if ($on) {
        $pages[$item['file']] = [
            'message' => $message !== '' ? $message : vs_pm_default_message($item['label']),
            'by'      => $by,
            'at'      => time(),
        ];
    } else {
        unset($pages[$item['file']]);
    }
    $state['maintenance_pages'] = $pages;
    return $state;
}

/**
 * Called by vs_maintenance_gate() for everybody except signed-in admins.
 * If the page being opened is in maintenance, shows a 503 page and stops.
 */
function vs_pm_gate(array $state): void
{
    $file = strtolower(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
    $item = vs_pm_item($file);
    if ($item === null) {
        return;
    }
    $active = vs_pm_active($state);
    if (!isset($active[$item['file']])) {
        return;
    }

    $name = vs_branding_app_name($state);
    $message = $active[$item['file']]['message'];
    $logo = '';
    try {
        $logo = vs_branding_logo_url();
    } catch (Throwable $error) {
        $logo = '';
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 3600');
        header('Cache-Control: no-store');
    }
    $e = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $isHome = $item['file'] === 'index.php';
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($item['label']) ?> - Maintenance - <?= $e($name) ?></title>
<style>
:root { color-scheme: light dark; }
* { box-sizing: border-box; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
    font-family: "Segoe UI", system-ui, sans-serif; background: #0a0a0c; color: #f1f1f1; }
.box { width: min(480px, 100%); text-align: center; background: #121214; border: 1px solid rgba(255, 42, 50, .5);
    border-radius: 22px; padding: 34px 28px; }
.box img { width: 64px; height: 64px; border-radius: 16px; object-fit: cover; }
.tag { display: inline-block; margin: 14px 0 0; padding: 4px 12px; border-radius: 999px; background: rgba(255, 42, 50, .16);
    border: 1px solid rgba(255, 42, 50, .55); color: #ff7a80; font-size: 12px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
h1 { margin: 12px 0 10px; font-size: 26px; }
p { margin: 0 0 20px; line-height: 1.6; color: #bdbdc4; white-space: pre-line; overflow-wrap: anywhere; }
.btns { display: flex; justify-content: center; flex-wrap: wrap; gap: 10px; }
a.btn { display: inline-block; padding: 11px 22px; border-radius: 999px; background: #ff2a32; color: #fff; font-weight: 700; text-decoration: none; }
a.ghost { background: transparent; border: 1px solid rgba(255, 255, 255, .3); color: #f1f1f1; }
@media (prefers-color-scheme: light) {
    body { background: #f5f6fa; color: #17181c; }
    .box { background: #ffffff; }
    p { color: #4b5160; }
    a.ghost { border-color: #c9ccd6; color: #17181c; }
}
</style>
</head>
<body>
<div class="box">
    <?php if ($logo !== ''): ?><img src="<?= $e($logo) ?>" alt=""><?php endif; ?>
    <div><span class="tag">Under maintenance</span></div>
    <h1><?= $e($item['label']) ?></h1>
    <p><?= $e($message) ?></p>
    <div class="btns">
        <?php if (!$isHome): ?><a class="btn" href="index.php">Back to home</a><?php endif; ?>
        <a class="btn ghost" href="login.php">Admin sign in</a>
    </div>
</div>
</body>
</html>
<?php
    exit;
}
