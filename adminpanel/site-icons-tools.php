<?php
/*
 * site-icons-tools.php  (put it in the adminpanel folder, next to site-icons.php)
 * The "Tools" tab of the Site Icons page. Included by site-icons.php.
 */
if (!isset($csrf)) {
    return;
}
$tl = vs_itools_state();
try {
    $tlCurrentLogo = (string)(vs_branding_state()['logo'] ?? '');
} catch (Throwable $e) {
    $tlCurrentLogo = '';
}
$tlUrl = function (string $rel): string {
    return '../' . $rel . '?v=' . (int)@filemtime(__DIR__ . '/../' . $rel);
};
$tlVariants = vs_itools_variant_rules();
$tlHist = array_values(array_filter($tl['logo_history'], fn($x) => is_array($x) && !empty($x['path']) && is_file(__DIR__ . '/../' . $x['path'])));
$tlLabels = [
    'logo' => 'App logo uploaded', 'logo_reset' => 'App logo reset', 'logo_restore' => 'Logo version restored',
    'variant_save' => 'Theme / favicon icon uploaded', 'variant_remove' => 'Theme / favicon icon removed', 'bulk_icons' => 'Bulk upload',
    'itools_autofix' => 'Auto-fix setting changed', 'season_add' => 'Seasonal logo added', 'season_remove' => 'Seasonal logo removed', 'unused_clean' => 'Unused logo files removed', 'cat_icon' => 'Category icon uploaded', 'cat_icon_remove' => 'Category icon removed',
    'ui_icon' => 'Icon uploaded', 'ui_icon_remove' => 'Icon reset', 'si_icon' => 'Sidebar icon uploaded', 'si_icon_remove' => 'Sidebar icon reset',
    'si_icon_hide' => 'Sidebar icon hidden', 'si_icon_show' => 'Sidebar icon shown', 'si_mode' => 'Icon colour mode changed',
    'csb_add_section' => 'Website menu section added', 'csb_delete_section' => 'Website menu section deleted', 'csb_add_item' => 'Website menu item added',
    'csb_item_icon' => 'Website menu icon changed', 'csb_delete_item' => 'Website menu item deleted',
    'acsb_add_section' => 'Admin menu section added', 'acsb_delete_section' => 'Admin menu section deleted', 'acsb_add_item' => 'Admin menu item added',
    'acsb_item_icon' => 'Admin menu icon changed', 'acsb_delete_item' => 'Admin menu item deleted', 'acsb_update_item' => 'Admin menu item edited',
    'acsb_move_item' => 'Admin menu reordered', 'acsb_move_section' => 'Admin menu reordered', 'acsb_rename_section' => 'Admin menu section renamed',
    'acsb_reset_all' => 'Admin menu reset',
];
$tlLog = array_slice($tl['changelog'], 0, 30);
$tlUnused = vs_itools_unused_logos($tlCurrentLogo);
$tlLightPreview = $tl['logo_light'] !== '' ? $tlUrl($tl['logo_light']) : $logoUrl;
?>
<style>
  .tl-box{padding:14px;border:1px solid var(--vn-line-soft,rgba(255,42,50,.25));border-radius:12px;background:rgba(255,35,45,.04)}
  .tl-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
  .tl-thumb{width:72px;height:72px;border-radius:12px;display:flex;align-items:center;justify-content:center;overflow:hidden;border:1px solid var(--si-ring,rgba(255,42,50,.5));
    background:repeating-conic-gradient(#2a1a1c 0% 25%,#1a1011 0% 50%) 0 0/16px 16px}
  .tl-thumb.tl-lightbg{background:#f5f1f1}
  .tl-thumb img{max-width:86%;max-height:86%;object-fit:contain}
  .tl-hist{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin-top:10px}
  .tl-hist .tl-item{display:flex;flex-direction:column;align-items:center;gap:6px;padding:10px;text-align:center;border-radius:12px;border:1px solid var(--vn-line-soft,rgba(255,42,50,.25));background:rgba(255,35,45,.035)}
  .tl-item small{font-size:.72rem;opacity:.75;line-height:1.3}
  .tl-code{margin:8px 0 0;padding:10px 12px;border-radius:10px;background:rgba(0,0,0,.35);border:1px solid var(--vn-line-soft,rgba(255,42,50,.25));font:12px/1.5 ui-monospace,Consolas,monospace;white-space:pre-wrap;word-break:break-word;color:#ffb3b7}
  html[data-theme="light"] .tl-code{background:#fff3f3;color:#8a1b22}
  .tl-mini{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:9px;border:1px solid var(--si-ring,rgba(255,42,50,.5));background:rgba(255,35,45,.08);color:inherit;font:inherit;font-size:.8rem;font-weight:600;cursor:pointer;text-decoration:none}
  .tl-mini:hover{background:rgba(255,35,45,.2);color:inherit}
  .tl-mini.tl-danger{color:#ff8a80}
  .tl-fav{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px}
  .tl-table{width:100%;border-collapse:collapse;font-size:.84rem}
  .tl-table th{text-align:left;padding:8px 10px;font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;opacity:.7;border-bottom:1px solid var(--vn-line-soft,rgba(255,42,50,.25))}
  .tl-table td{padding:9px 10px;border-bottom:1px solid var(--vn-line-soft,rgba(255,42,50,.15))}
  .tl-names{margin-top:10px;font-size:.78rem}
  .tl-names summary{cursor:pointer;font-weight:600}
  .tl-names code{display:inline-block;margin:3px 4px 0 0;padding:2px 8px;border-radius:6px;background:rgba(255,42,50,.12)}
  /* live preview */
  .lp-wrap{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;margin-top:12px}
  .lp{border-radius:14px;padding:14px;border:1px solid var(--si-ring,rgba(255,42,50,.5));background:#0b0808;color:#f6f1f1;transition:background .2s,color .2s}
  .lp.lp-light{background:#fff;color:#291a1a;border-color:rgba(205,24,32,.3)}
  .lp-title{font-size:.72rem;text-transform:uppercase;letter-spacing:.06em;opacity:.65;margin-bottom:8px}
  .lp-brand{display:flex;align-items:center;gap:8px;font-weight:700;margin-bottom:10px}
  .lp-brand img{width:28px;height:28px;object-fit:contain}
  .lp .lp-l-light{display:none}
  .lp.lp-light .lp-l-dark{display:none}
  .lp.lp-light .lp-l-light{display:block}
  .lp-item{display:flex;align-items:center;gap:10px;padding:7px 8px;border-radius:9px;font-size:.84rem}
  .lp-item.lp-on{background:linear-gradient(135deg,#ff343c,#ad0c13);color:#fff}
  .lp-ic{width:26px;height:26px;display:flex;align-items:center;justify-content:center;font-size:1.05rem;flex:0 0 26px;color:inherit}
  .lp-ic img{max-width:100%;max-height:100%;object-fit:contain}
</style>

<div class="si-pane" id="si-pane-tools" role="tabpanel" data-pane="tools">

  <!-- ===== Logo versions + light-theme logo ===== -->
  <section class="panel" aria-label="Logo versions" id="sec-logo-versions">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-clock-history" aria-hidden="true"></i></span>Logo Versions &amp; Light Logo</h2>
    <p class="vn-sub mb-3">Go back to an earlier logo with one click, and upload a separate logo for the light theme.</p>

    <div class="tl-box mb-3">
      <div class="tl-row">
        <div class="tl-thumb tl-lightbg"><?php if ($tl['logo_light'] !== ''): ?><img src="<?php echo vs_e($tlUrl($tl['logo_light'])); ?>" alt="Light-theme logo"><?php else: ?><i class="bi bi-image" style="opacity:.4;font-size:1.6rem" aria-hidden="true"></i><?php endif; ?></div>
        <div style="flex:1;min-width:200px">
          <b>Light-theme logo</b>
          <div class="small" style="opacity:.75"><?php echo $tl['logo_light'] !== '' ? 'Shown on the light theme. The main logo is used on the dark theme.' : 'Not set. The main logo is used on both themes.'; ?> PNG, square, 128&ndash;2048 px.</div>
        </div>
        <form method="post" enctype="multipart/form-data" class="d-inline">
          <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
          <input type="hidden" name="action" value="variant_save">
          <input type="hidden" name="kind" value="logo_light">
          <label class="tl-mini mb-0"><i class="bi bi-upload" aria-hidden="true"></i> <?php echo $tl['logo_light'] !== '' ? 'Change' : 'Upload'; ?><input type="file" name="icon" accept="image/png,image/jpeg,image/webp,image/gif" hidden onchange="this.form.submit()"></label>
        </form>
        <?php if ($tl['logo_light'] !== ''): ?>
          <form method="post" class="d-inline" onsubmit="return confirm('Remove the light-theme logo?');">
            <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
            <input type="hidden" name="action" value="variant_remove">
            <input type="hidden" name="kind" value="logo_light">
            <button type="submit" class="tl-mini tl-danger"><i class="bi bi-trash" aria-hidden="true"></i> Remove</button>
          </form>
        <?php endif; ?>
      </div>
      <details class="tl-names">
        <summary>How to show it on the website</summary>
        Where the website prints the logo image, use this instead (it shows the right logo for each theme):
        <div class="tl-code">&lt;?php require_once __DIR__ . '/adminpanel/icon-tools.php';
echo vs_icon_tools_logo_html($logoUrl, 'site-logo'); ?&gt;</div>
        Use <code>$logoUrl</code> = the variable that holds your main logo address on that page.
      </details>
    </div>

    <p class="si-rail-h" style="margin-top:0">Earlier logos</p>
    <?php if (count($tlHist) < 2): ?>
      <p class="text-muted mb-0">Your logo history will appear here after you upload another logo.</p>
    <?php else: ?>
      <div class="tl-hist">
        <?php foreach ($tlHist as $hx): $isCur = ($hx['path'] === $tlCurrentLogo); ?>
          <div class="tl-item">
            <div class="tl-thumb"><img src="<?php echo vs_e($tlUrl((string)$hx['path'])); ?>" alt=""></div>
            <b style="font-size:.8rem"><?php echo vs_e($hx['action'] ?? ''); ?></b>
            <small><?php echo vs_e(date('M j, Y H:i', strtotime((string)($hx['at'] ?? '')) ?: 0)); ?><?php echo !empty($hx['by']) ? '<br>by ' . vs_e($hx['by']) : ''; ?></small>
            <?php if ($isCur): ?>
              <span class="si-pill">Current</span>
            <?php else: ?>
              <form method="post" onsubmit="return confirm('Use this logo again?');">
                <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
                <input type="hidden" name="action" value="logo_restore">
                <input type="hidden" name="name" value="<?php echo vs_e((string)$hx['id']); ?>">
                <button type="submit" class="tl-mini"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restore</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- ===== Favicon and phone icons ===== -->
  <section class="panel" aria-label="Favicon and phone icons" id="sec-favicons">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-phone" aria-hidden="true"></i></span>Favicon &amp; Phone Icons</h2>
    <p class="vn-sub mb-3">Separate icons for the browser tab and for the home screen of phones. If you leave one empty, the main logo is used.</p>
    <div class="tl-fav">
      <?php foreach (['favicon', 'touch', 'icon192', 'icon512'] as $vk): $vr = $tlVariants[$vk]; ?>
        <div class="tl-box">
          <div class="tl-row" style="margin-bottom:8px">
            <div class="tl-thumb" style="width:56px;height:56px"><?php if ($tl[$vk] !== ''): ?><img src="<?php echo vs_e($tlUrl($tl[$vk])); ?>" alt=""><?php else: ?><i class="bi bi-image" style="opacity:.4" aria-hidden="true"></i><?php endif; ?></div>
            <div><b style="font-size:.88rem"><?php echo vs_e($vr['label']); ?></b><div class="small" style="opacity:.7"><?php echo (int)$vr['min']; ?>&ndash;<?php echo (int)$vr['max']; ?> px</div></div>
          </div>
          <div class="tl-row">
            <form method="post" enctype="multipart/form-data" class="d-inline">
              <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
              <input type="hidden" name="action" value="variant_save">
              <input type="hidden" name="kind" value="<?php echo vs_e($vk); ?>">
              <label class="tl-mini mb-0"><i class="bi bi-upload" aria-hidden="true"></i> <?php echo $tl[$vk] !== '' ? 'Change' : 'Upload'; ?><input type="file" name="icon" accept="image/png,image/jpeg,image/webp,image/gif" hidden onchange="this.form.submit()"></label>
            </form>
            <?php if ($tl[$vk] !== ''): ?>
              <form method="post" class="d-inline" onsubmit="return confirm('Remove this icon?');">
                <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
                <input type="hidden" name="action" value="variant_remove">
                <input type="hidden" name="kind" value="<?php echo vs_e($vk); ?>">
                <button type="submit" class="tl-mini tl-danger"><i class="bi bi-trash" aria-hidden="true"></i></button>
              </form>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <details class="tl-names">
      <summary>How to add them to the website</summary>
      Inside the <code>&lt;head&gt;</code> of your website pages:
      <div class="tl-code">&lt;?php require_once __DIR__ . '/adminpanel/icon-tools.php';
echo vs_icon_tools_head_tags(); ?&gt;</div>
    </details>
  </section>

  <!-- ===== Bulk upload ===== -->
  <section class="panel" aria-label="Bulk upload" id="sec-bulk">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-images" aria-hidden="true"></i></span>Bulk Upload</h2>
    <p class="vn-sub mb-3">Choose many images at once. Each file is matched to an icon by its file name, for example <code>dashboard.png</code> for the Dashboard icon.</p>
    <form method="post" enctype="multipart/form-data" class="si-formbox">
      <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
      <input type="hidden" name="action" value="bulk_icons">
      <label class="si-lab">Where do these icons belong?
        <select name="bulk_scope" class="form-select form-select-sm" required>
          <option value="admin">Admin panel sidebar icons</option>
          <option value="site">Website sidebar icons</option>
          <option value="ui">Menu / Explore / Button icons</option>
          <option value="cat">Category icons</option>
        </select>
      </label>
      <label class="si-lab">Images (up to 60)<input type="file" name="icons[]" multiple accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml" class="form-control form-control-sm" required></label>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="keep" value="1" id="bulkKeep"><label class="form-check-label" for="bulkKeep">Keep original colours (sidebar icons only)</label></div>
      <button type="submit" class="si-btn-primary"><i class="bi bi-upload" aria-hidden="true"></i> Upload and match</button>
    </form>
    <details class="tl-names">
      <summary>Which file names are expected?</summary>
      <div><b>Admin panel:</b> <?php foreach (($siItems['admin'] ?? []) as $k => $d): ?><code><?php echo vs_e((string)$k); ?></code><?php endforeach; ?></div>
      <div class="mt-2"><b>Website:</b> <?php foreach (($siItems['site'] ?? []) as $k => $d): ?><code><?php echo vs_e((string)$k); ?></code><?php endforeach; ?></div>
      <div class="mt-2"><b>Menu / Explore / Button:</b> <?php foreach (vs_ui_icon_all_names() as $k => $l): ?><code><?php echo vs_e((string)$k); ?></code><?php endforeach; ?></div>
      <div class="mt-2"><b>Categories:</b> <?php foreach ($categories as $c): ?><code><?php echo vs_e((string)$c); ?></code><?php endforeach; ?></div>
      <div class="mt-2" style="opacity:.75">The icon's displayed name also works (spaces and capitals do not matter).</div>
    </details>
  </section>

  <!-- ===== Seasonal logos ===== -->
  <section class="panel" aria-label="Seasonal logos" id="sec-seasons">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-calendar-event" aria-hidden="true"></i></span>Seasonal Logos</h2>
    <p class="vn-sub mb-3">Pick a logo for a date range (Ramadan, Eid, New Year...). It switches on the first day and your normal logo comes back after the last day.</p>
    <form method="post" enctype="multipart/form-data" class="si-formbox">
      <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
      <input type="hidden" name="action" value="season_add">
      <label class="si-lab">Name<input type="text" name="label" maxlength="40" required class="form-control form-control-sm" placeholder="e.g. Eid"></label>
      <div class="tl-row">
        <label class="si-lab" style="flex:1;min-width:140px">From<input type="date" name="from" required class="form-control form-control-sm"></label>
        <label class="si-lab" style="flex:1;min-width:140px">To<input type="date" name="to" required class="form-control form-control-sm"></label>
      </div>
      <label class="si-lab">Logo (PNG, square, 128&ndash;2048 px)<input type="file" name="icon" accept="image/png,image/jpeg,image/webp,image/gif" required class="form-control form-control-sm"></label>
      <button type="submit" class="si-btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add seasonal logo</button>
    </form>
    <?php if ($tl['seasons']): ?>
      <div class="tl-hist">
        <?php foreach ($tl['seasons'] as $se): $seActive = ($tl['season_active'] === ($se['id'] ?? '')); ?>
          <div class="tl-item">
            <div class="tl-thumb"><img src="<?php echo vs_e($tlUrl((string)$se['file'])); ?>" alt=""></div>
            <b style="font-size:.8rem"><?php echo vs_e($se['label'] ?? ''); ?></b>
            <small><?php echo vs_e(date('M j, Y', strtotime((string)$se['from']) ?: 0)); ?> &ndash; <?php echo vs_e(date('M j, Y', strtotime((string)$se['to']) ?: 0)); ?></small>
            <?php if ($seActive): ?>
              <span class="si-pill">Active now</span>
            <?php else: ?>
              <form method="post" onsubmit="return confirm('Remove this seasonal logo?');">
                <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
                <input type="hidden" name="action" value="season_remove">
                <input type="hidden" name="name" value="<?php echo vs_e((string)$se['id']); ?>">
                <button type="submit" class="tl-mini tl-danger"><i class="bi bi-trash" aria-hidden="true"></i> Remove</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <details class="tl-names">
      <summary>Make the switch fully automatic</summary>
      The logo changes when you open this page. To make it change on its own on the right day, add this line to a page the website loads on every visit, after <code>site-branding.php</code> is loaded:
      <div class="tl-code">&lt;?php require_once __DIR__ . '/adminpanel/icon-tools.php'; vs_itools_apply_schedule(); ?&gt;</div>
    </details>
  </section>

  <!-- ===== Unused logo files ===== -->
  <section class="panel" aria-label="Unused logo files" id="sec-unused">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-trash3" aria-hidden="true"></i></span>Unused Logo Files <span class="si-count-pill"><?php echo count($tlUnused); ?></span></h2>
    <p class="vn-sub mb-2">Old logo, theme-logo and favicon files that nothing uses any more (not in your logo history, seasons or settings). Files uploaded in the last 10 minutes are never listed.</p>
    <?php if (!$tlUnused): ?>
      <p class="text-muted mb-0">Nothing to clean up.</p>
    <?php else: ?>
      <form method="post" onsubmit="return confirm('Delete these <?php echo (int)count($tlUnused); ?> unused file(s)? This cannot be undone.');">
        <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
        <input type="hidden" name="action" value="unused_clean">
        <button type="submit" class="si-btn-primary"><i class="bi bi-trash" aria-hidden="true"></i> Delete <?php echo (int)count($tlUnused); ?> unused file<?php echo count($tlUnused) === 1 ? '' : 's'; ?></button>
      </form>
    <?php endif; ?>
  </section>

  <!-- ===== Auto-fix + backup ===== -->
  <section class="panel" aria-label="Upload helper and backup" id="sec-backup">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-magic" aria-hidden="true"></i></span>Auto-fix &amp; Backup</h2>
    <div class="si-forms mt-2">
      <form method="post" class="si-formbox">
        <h3 class="si-h3"><i class="bi bi-aspect-ratio" aria-hidden="true"></i> Auto-fix uploads</h3>
        <input type="hidden" name="csrf" value="<?php echo vs_e($csrf); ?>">
        <input type="hidden" name="action" value="itools_autofix">
        <div class="form-check"><input class="form-check-input" type="checkbox" name="autofix" value="1" id="afOn"<?php echo $tl['autofix'] ? ' checked' : ''; ?>><label class="form-check-label" for="afOn">Fix images automatically</label></div>
        <div class="small" style="opacity:.75">Images that are not square get transparent padding, JPG / WEBP / GIF are converted to PNG, and very large or small sizes are adjusted. Animated GIFs keep only their first frame. SVG files are left as they are.<?php if (!function_exists('imagecreatefromstring')): ?> <b>The PHP image (GD) extension is not enabled, so this has no effect.</b><?php endif; ?></div>
        <button type="submit" class="si-btn-primary"><i class="bi bi-check-lg" aria-hidden="true"></i> Save</button>
      </form>
      <div class="si-formbox">
        <h3 class="si-h3"><i class="bi bi-file-earmark-zip" aria-hidden="true"></i> Backup</h3>
        <div class="small" style="opacity:.75">Download all your custom icons (logo, sidebar, menu, category, favicon and phone icons) in one ZIP, with a list of what each file is used for. Restoring is done by uploading the icons again (Bulk Upload makes that quick).</div>
        <a class="si-btn-primary" href="site-icons.php?download=backup" style="text-decoration:none;justify-content:center"><i class="bi bi-download" aria-hidden="true"></i> Download backup (ZIP)</a>
      </div>
    </div>
  </section>

  <!-- ===== Live preview ===== -->
  <section class="panel" aria-label="Live preview" id="sec-preview">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-eye" aria-hidden="true"></i></span>Live Preview</h2>
    <p class="vn-sub mb-2">How your icons look in the two sidebars. Switch the theme to check both.</p>
    <button type="button" class="si-btn-primary" id="lpToggle"><i class="bi bi-circle-half" aria-hidden="true"></i> <span>Show light theme</span></button>
    <div class="lp-wrap">
      <?php foreach (['admin' => 'Admin panel', 'site' => 'Website'] as $lpScope => $lpTitle): ?>
        <div class="lp">
          <div class="lp-title"><?php echo vs_e($lpTitle); ?> sidebar</div>
          <div class="lp-brand">
            <?php if ($logoUrl !== ''): ?><img class="lp-l-dark" src="<?php echo vs_e($logoUrl); ?>?v=<?php echo (int)$bust; ?>" alt=""><img class="lp-l-light" src="<?php echo vs_e($tlLightPreview); ?>" alt=""><?php endif; ?>
            <span><?php echo vs_e((isset($siteName) && trim((string)$siteName) !== '') ? (string)$siteName : 'VibeStream'); ?></span>
          </div>
          <?php $lpN = 0; foreach (array_slice($siItems[$lpScope] ?? [], 0, 8, true) as $lpKey => [$lpLabel, $lpDef]): ?>
            <div class="lp-item<?php echo $lpN === 0 ? ' lp-on' : ''; ?>"><span class="lp-ic"><?php echo vs_si_preview($siMap, $lpScope, (string)$lpKey, (string)$lpDef); ?></span><span><?php echo vs_e($lpLabel); ?></span></div>
          <?php $lpN++; endforeach; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- ===== Change log ===== -->
  <section class="panel" aria-label="Change log" id="sec-changelog">
    <h2 class="vn-card-title"><span class="vn-ico"><i class="bi bi-journal-text" aria-hidden="true"></i></span>Change Log</h2>
    <p class="vn-sub mb-2">The latest 30 icon changes, with who made them. Changes made before this log was added are not listed.</p>
    <?php if (!$tlLog): ?>
      <p class="text-muted mb-0">No changes recorded yet.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="tl-table">
          <thead><tr><th>When</th><th>Who</th><th>Change</th><th>Item</th></tr></thead>
          <tbody>
            <?php foreach ($tlLog as $lg): $lgT = strtotime((string)($lg['at'] ?? '')) ?: 0; ?>
              <tr>
                <td style="white-space:nowrap"><?php echo $lgT ? vs_e(date('M j, Y H:i', $lgT)) : '&mdash;'; ?></td>
                <td><?php echo vs_e($lg['who'] ?? ''); ?></td>
                <td><?php echo vs_e($tlLabels[$lg['action'] ?? ''] ?? ($lg['action'] ?? '')); ?></td>
                <td style="opacity:.8"><?php echo ($lg['target'] ?? '') !== '' ? vs_e($lg['target']) : '&mdash;'; ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <script>
    (function () {
      var btn = document.getElementById('lpToggle');
      if (!btn) { return; }
      btn.addEventListener('click', function () {
        var light = false;
        document.querySelectorAll('.lp').forEach(function (el) { light = el.classList.toggle('lp-light'); });
        btn.querySelector('span').textContent = light ? 'Show dark theme' : 'Show light theme';
      });
    })();
  </script>
</div>