<?php
/**
 * VibeStream - Premium checkout page: premium-checkout.php?plan=monthly
 * Put this file in the VibeStream main folder, next to premium.php and header.php.
 * Bank / wallet payment details are shown for reference.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/premium-store.php';

$me = trim((string)($_SESSION['username'] ?? ''));
if ($me === '') {
    header('Location: login.php');
    exit;
}
$planKey = (string)($_GET['plan'] ?? '');
if (!isset(VS_PREMIUM_PLANS[$planKey])) {
    header('Location: premium.php');
    exit;
}
$plan = VS_PREMIUM_PLANS[$planKey];
$tierName = $plan['tier'] === 'plus' ? 'Premium Plus' : 'Premium';
$planName = preg_replace('/^Plus /', '', (string)$plan['label']);
$price = (float)$plan['price'];
vs_premium_ensure($pdo);

$payLines = vs_premium_pay_info();
$payMethods = [];
foreach ($payLines as $index => $line) {
    $separator = strpos($line, ':');
    $label = $separator === false ? 'Payment option ' . ($index + 1) : trim(substr($line, 0, $separator));
    $details = $separator === false ? $line : trim(substr($line, $separator + 1));
    $payMethods[] = [
        'label' => $label !== '' ? $label : 'Payment option ' . ($index + 1),
        'details' => $details !== '' ? $details : $line,
        'copy' => $line,
    ];
}
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static fn(float $v): string => '$' . number_format($v, 2);

include __DIR__ . '/header.php';
require_once __DIR__ . '/sidebar-navigation.php';
?>
<style>
.pm-layout{display:flex;align-items:flex-start}
.pm-layout>.app-sidebar{flex:0 0 240px;width:240px;position:sticky!important;top:74px!important;left:auto!important;height:calc(100vh - 74px);overflow-y:auto;transform:none!important;z-index:1}
.pm-layout .sidebar-top{display:none}
.pm-layout .app-sidebar{border-right:1px solid rgba(255,42,50,.28);padding:8px 0;box-sizing:border-box}
.pm-layout .app-sidebar a{color:inherit;text-decoration:none}
.pm-layout .sidebar-block{display:block;padding:8px 12px;border-bottom:1px solid rgba(255,42,50,.2)}
.pm-layout .sidebar-block-title{display:flex;align-items:center;gap:6px;margin:0;padding:10px 12px;font-size:16px;font-weight:700}
.pm-layout .sidebar-link{display:flex;align-items:center;gap:22px;padding:10px 12px;border-radius:12px;font-size:14px;line-height:1.3}
.pm-layout .sidebar-link:hover{background:rgba(255,42,50,.12)}
.pm-layout .sidebar-link.active{background:rgba(255,42,50,.2);font-weight:700}
.pm-layout .sidebar-icon{display:inline-flex;flex:0 0 24px;width:24px;height:24px}
.pm-layout .sidebar-icon svg{width:24px;height:24px}
.pm-layout .sidebar-icon img{width:24px;height:24px;object-fit:contain}
.pm-layout .sidebar-account{display:flex;align-items:center;gap:10px;padding:14px 20px}
.pm-layout .sidebar-account-copy{display:flex;flex-direction:column;line-height:1.25;min-width:0}
.pm-layout .sidebar-account-copy small{opacity:.65}
.pm-layout .sidebar-account img,.pm-layout .sidebar-account-avatar{width:34px;height:34px;border-radius:50%;object-fit:cover}
@media (max-width:760px){.pm-layout>.app-sidebar{display:none}}
body{background:#080808!important;color:#f5eeee}
body .navbar{background:linear-gradient(90deg,#050505,#120505 55%,#050505)!important;color:#fff!important;border-bottom:1px solid rgba(255,42,50,.38)!important;box-shadow:0 8px 28px -18px rgba(255,26,26,.65)!important}
body .navbar .site-brand,body .navbar .nav-center,body .navbar .nav-right{color:#fff!important}
body .navbar .vs-search-box input{background:#0d0606!important;color:#fff!important;border-color:rgba(255,42,50,.38)!important}
body .navbar .vs-search-box input::placeholder{color:#bcaeae!important}
body .navbar .vs-theme-toggle,body .navbar .nav-right .upload-btn{background:#0d0606!important;color:#fff!important;border-color:rgba(255,42,50,.38)!important}
body .navbar .nav-right .upload-btn[data-vs-upgrade]{background:linear-gradient(135deg,#ff343c,#ad0c13)!important;color:#fff!important}
body .navbar .nav-right .upload-btn.vs-create-btn:hover,body .navbar .vs-theme-toggle:hover{border-color:#ff343c!important;box-shadow:0 0 14px rgba(255,26,26,.2)!important}
.pm-layout>.app-sidebar{background:#080808!important;color:#f5eeee!important;border-right:1px solid rgba(255,42,50,.32)!important}
.pm-layout .sidebar-block{border-color:rgba(255,42,50,.22)!important}
.pm-layout .sidebar-block-title{color:#ff5961}
.pm-layout .sidebar-link{color:#c7baba!important}
.pm-layout .sidebar-link:hover{background:rgba(255,42,50,.12)!important;color:#fff!important}
.pm-layout .sidebar-link.active{background:linear-gradient(135deg,#ff343c,#ad0c13)!important;color:#fff!important;box-shadow:0 0 18px rgba(255,26,26,.26)}
.co-page{--co-page:#0a0a0a;--co-card:#111;--co-text:#f5eeee;--co-muted:#b8a8a8;--co-line:rgba(255,55,62,.3);--co-field:#190a0b;--co-primary:#ff3038;--co-primary-soft:rgba(255,42,50,.12);--co-shadow:0 12px 36px rgba(0,0,0,.55),0 0 28px -18px rgba(255,26,26,.55);flex:1;min-width:0;max-width:1000px;margin:0 auto;padding:28px clamp(14px,3vw,32px) 72px;color:var(--co-text);font-family:system-ui,Arial,sans-serif}
.co-page a{color:var(--co-primary)}
.co-topbar{display:flex;align-items:center;gap:14px;margin-bottom:18px}
.co-back{display:inline-grid;width:42px;height:42px;place-items:center;border:1px solid var(--co-line);border-radius:50%;background:var(--co-card);color:var(--co-text)!important;text-decoration:none;font-size:20px}
.co-topbar-copy small{display:block;color:var(--co-muted);font-size:12px;font-weight:700;letter-spacing:.09em;text-transform:uppercase}
.co-topbar-copy strong{font-size:18px}
.co-card{display:grid;grid-template-columns:minmax(0,.82fr) minmax(0,1.18fr);border:1px solid var(--co-line);border-radius:22px;overflow:hidden;background:var(--co-card);box-shadow:var(--co-shadow)}
.co-left{padding:30px;background:var(--co-page);color:var(--co-text)}
.co-right{min-width:0;padding:30px;background:var(--co-card);color:var(--co-text)}
.co-brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:20px;margin-bottom:24px}
.co-brand img{width:42px;height:42px;border-radius:12px;object-fit:cover}
.co-overline{font-size:12px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;color:var(--co-muted)}
.co-plan-name{margin:8px 0 4px;font-size:22px;font-weight:800}
.co-plan-sub{margin:0;color:var(--co-muted);font-size:14px}
.co-price-card{margin:22px 0;padding:20px;border:1px solid var(--co-line);border-radius:18px;background:var(--co-card)}
.co-price-label{display:block;color:var(--co-muted);font-weight:700}
.co-total{display:block;margin:4px 0;font-size:38px;line-height:1.1;font-weight:850;letter-spacing:-.04em}
.co-price-state{display:inline-flex;align-items:center;margin-top:8px;padding:5px 10px;border:1px solid rgba(255,55,62,.38);border-radius:6px;background:rgba(255,42,50,.13);color:#ff858a;font-size:12px;font-weight:800;letter-spacing:.04em}
.co-plan-chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
.co-plan-chip{padding:8px 11px;border-radius:10px;background:var(--co-field);color:var(--co-text);font-size:13px;font-weight:650}
.co-summary-lines{margin-top:20px}
.co-line{display:flex;justify-content:space-between;gap:14px;padding:11px 0;border-bottom:1px solid var(--co-line);font-weight:650}
.co-line small{display:block;margin-top:3px;color:var(--co-muted);font-size:12px;font-weight:400}
.co-sep{display:none}
.co-line-total{padding-top:16px;border:0;font-size:16px}
.co-line-total strong{font-size:18px}
.co-note{font-size:13px;color:var(--co-muted);line-height:1.5}
.co-note a{font-weight:700;text-decoration:none}
.co-panel-heading{display:flex;align-items:center;gap:12px;margin-bottom:16px}
.co-panel-icon{display:grid;flex:0 0 44px;width:44px;height:44px;place-items:center;border-radius:13px;background:var(--co-primary-soft);color:var(--co-primary)}
.co-panel-heading h2{margin:0;font-size:18px}
.co-panel-heading p{margin:3px 0 0;color:var(--co-muted);font-size:13px}
.co-pay{display:grid;gap:10px;list-style:none;margin:0;padding:0}
.co-pay li{display:flex;align-items:center;gap:12px;min-width:0;padding:14px;border:1px solid var(--co-line);border-radius:15px;background:var(--co-card);box-shadow:0 3px 12px rgba(0,0,0,.3)}
.co-pay-icon{display:grid;flex:0 0 40px;width:40px;height:40px;place-items:center;border-radius:12px;background:var(--co-primary-soft);color:var(--co-primary);font-size:18px}
.co-pay-copy{min-width:0;flex:1}
.co-pay-copy small{display:block;margin-bottom:3px;color:var(--co-muted);font-size:12px;font-weight:700}
.co-pay-copy strong{display:block;overflow-wrap:anywhere;font-size:14px;font-weight:700}
.co-copy{flex:0 0 auto;border:0;border-radius:10px;background:var(--co-field);color:var(--co-primary);padding:9px 13px;font:inherit;font-size:13px;font-weight:750;cursor:pointer}
.co-copy:hover{filter:brightness(.96)}
.co-pay-actions{display:flex;flex:0 0 auto;gap:6px}
.co-share{display:grid;width:38px;place-items:center;border:0;border-radius:10px;background:var(--co-field);color:var(--co-primary);cursor:pointer}
.co-share:hover{filter:brightness(.96)}
.co-step{margin:20px 0 8px;font-size:14px;font-weight:750}
.co-amount-hint{margin:0 0 10px;color:var(--co-muted);font-size:13px}
.co-msg{margin-top:14px;padding:12px 14px;border:1px solid rgba(255,55,62,.38);border-radius:12px;font-size:14px;line-height:1.45;background:rgba(255,42,50,.12);color:#ffc4c6}
.co-msg.ok{background:rgba(255,42,50,.1);color:#ffb5b8;border-color:rgba(255,55,62,.38)}
.co-msg.err{background:rgba(255,42,50,.17);color:#ff858a;border-color:#ff535a}
.co-security{display:flex;align-items:center;gap:8px;margin:16px 0 0;color:var(--co-muted);font-size:12px}
.co-security svg{flex:none;color:#ff535a}
@media(max-width:1100px){.co-card{grid-template-columns:1fr}.co-left,.co-right{padding:26px}}
@media(max-width:760px){.co-page{padding:18px 14px 44px}.co-topbar{margin-bottom:14px}.co-card{border-radius:18px}.co-left,.co-right{padding:20px}.co-brand{margin-bottom:18px}.co-price-card{margin:16px 0;padding:17px}.co-total{font-size:34px}.co-pay li{padding:12px}.co-copy{padding:9px 10px}}

html[data-theme="light"] body{
  background:#f7f5f5!important;
  color:#191516!important;
}
html[data-theme="light"] body .navbar{
  background:rgba(255,255,255,.97)!important;
  color:#191516!important;
  border-bottom-color:rgba(217,16,32,.24)!important;
  box-shadow:0 6px 22px -16px rgba(90,20,25,.3)!important;
}
html[data-theme="light"] body .navbar .site-brand,
html[data-theme="light"] body .navbar .nav-center,
html[data-theme="light"] body .navbar .nav-right{color:#191516!important}
html[data-theme="light"] body .navbar .vs-search-box input{
  background:#fff!important;
  color:#191516!important;
  border-color:#dfc9cb!important;
}
html[data-theme="light"] body .navbar .vs-search-box input::placeholder{color:#817477!important}
html[data-theme="light"] body .navbar .vs-theme-toggle,
html[data-theme="light"] body .navbar .nav-right .upload-btn{
  background:#fff!important;
  color:#34292b!important;
  border-color:#dfc9cb!important;
}
html[data-theme="light"] body .navbar .nav-right .upload-btn[data-vs-upgrade]{
  background:linear-gradient(135deg,#e51b2b,#b90e1b)!important;
  color:#fff!important;
}
html[data-theme="light"] .pm-layout>.app-sidebar{
  background:#fff!important;
  color:#191516!important;
  border-right-color:rgba(217,16,32,.22)!important;
}
html[data-theme="light"] .pm-layout .sidebar-block{border-color:rgba(217,16,32,.16)!important}
html[data-theme="light"] .pm-layout .sidebar-block-title{color:#a90f1a}
html[data-theme="light"] .pm-layout .sidebar-link{color:#4a3b3d!important}
html[data-theme="light"] .pm-layout .sidebar-link:hover{background:#fff0f1!important;color:#9f101a!important}
html[data-theme="light"] .pm-layout .sidebar-link.active{
  background:linear-gradient(135deg,#e51b2b,#b90e1b)!important;
  color:#fff!important;
  box-shadow:0 0 14px rgba(217,16,32,.18);
}
html[data-theme="light"] .co-page{
  --co-page:#f7f5f5;
  --co-card:#fff;
  --co-text:#191516;
  --co-muted:#675b5d;
  --co-line:rgba(180,35,45,.22);
  --co-field:#f5eeee;
  --co-primary:#c6101d;
  --co-primary-soft:rgba(217,16,32,.09);
  --co-shadow:0 12px 36px rgba(40,20,20,.10),0 0 28px -18px rgba(217,16,32,.18);
}
html[data-theme="light"] .co-card{background:#fff}
html[data-theme="light"] .co-left{background:#f7f5f5;color:#191516}
html[data-theme="light"] .co-right{background:#fff;color:#191516}
html[data-theme="light"] .co-plan-name,
html[data-theme="light"] .co-panel-heading h2,
html[data-theme="light"] .co-step,
html[data-theme="light"] .co-line,
html[data-theme="light"] .co-total{color:#191516}
html[data-theme="light"] .co-brand{color:#c6101d}
html[data-theme="light"] .co-price-card{
  background:#fff;
  border-color:rgba(180,35,45,.22);
}
html[data-theme="light"] .co-plan-chip{background:#f5eeee;color:#34292b}
html[data-theme="light"] .co-pay li{
  background:#fff;
  box-shadow:0 3px 12px rgba(40,20,20,.06);
}
html[data-theme="light"] .co-copy,
html[data-theme="light"] .co-share{background:#fff0f1;color:#b90e1b}
html[data-theme="light"] .co-copy:hover,
html[data-theme="light"] .co-share:hover{background:#ffe5e7;filter:none}
html[data-theme="light"] .co-msg{color:#8e1920;background:#fff0f1}
html[data-theme="light"] .co-msg.ok{color:#17643a;background:#edf8f0;border-color:#b9dfc5}
html[data-theme="light"] .co-msg.err{color:#9e1721;background:#fff0f1;border-color:#eaa0a5}
</style>
<div class="pm-layout">
<?php vs_render_sidebar('premium'); ?>
<main class="co-page">
  <div class="co-topbar">
    <a class="co-back" href="premium.php" aria-label="Back to Premium plans">&larr;</a>
    <div class="co-topbar-copy"><small>VibeStream Premium</small><strong>Secure checkout</strong></div>
  </div>
  <div class="co-card">
    <section class="co-left" aria-label="Order summary">
      <a class="co-brand" href="index.php"><img src="branding-icon.php?size=96" alt="" onerror="this.style.display='none'"><span>VibeStream</span></a>
      <span class="co-overline">Your order</span>
      <h1 class="co-plan-name"><?php echo $h($tierName . ' ' . $planName); ?></h1>
      <p class="co-plan-sub">Premium access for <?php echo (int)$plan['days']; ?> days</p>
      <div class="co-price-card">
        <span class="co-price-label">Total due</span>
        <strong class="co-total"><?php echo $h($money($price)); ?></strong>
        <span class="co-price-state">PAYMENT DUE</span>
        <div class="co-plan-chips">
          <span class="co-plan-chip"><?php echo (int)$plan['days']; ?> days</span>
          <span class="co-plan-chip"><?php echo $h($plan['label']); ?></span>
        </div>
      </div>
      <div class="co-summary-lines">
        <div class="co-line"><span><?php echo $h($tierName . ' ' . $planName); ?><small>Premium membership</small></span><span><?php echo $h($money($price)); ?></span></div>
        <div class="co-line"><span>Discounts &amp; offers</span><span>$0.00</span></div>
        <div class="co-line"><span>Tax</span><span>$0.00</span></div>
        <div class="co-line co-line-total"><span>Total</span><strong><?php echo $h($money($price)); ?></strong></div>
      </div>
      <p class="co-note" style="margin-top:18px">Your receipt appears under <a href="premium.php">Your payments</a> after your payment is approved. <a href="premium.php">Change plan</a></p>
    </section>

    <section class="co-right" aria-label="Payment">
      <div class="co-panel">
        <?php if (!$payLines): ?>
          <div class="co-msg">Payments are not open yet. Please check back soon.</div>
        <?php endif; ?>
        <?php $coOpen = $payLines; ?>
        <div class="co-panel-heading">
          <span class="co-panel-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9.5 12 4l9 5.5"/><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 20h18"/></svg></span>
          <div><h2>Bank / wallet</h2><p>Send the exact amount using one of these payment options.</p></div>
        </div>
        <p class="co-step">1. Choose a payment detail</p>
        <p class="co-amount-hint">Send exactly <?php echo $h($money($price)); ?> for this order.</p>
        <ul class="co-pay">
          <?php foreach ($payMethods as $index => $method): ?>
            <li>
              <span class="co-pay-icon" aria-hidden="true"><?php echo $index === 0 ? '<i class="bi bi-bank"></i>' : '<i class="bi bi-wallet2"></i>'; ?></span>
              <span class="co-pay-copy"><small><?php echo $h($method['label']); ?></small><strong><?php echo $h($method['details']); ?></strong></span>
              <span class="co-pay-actions">
                <button class="co-copy" type="button" data-co-copy="<?php echo $h($method['copy']); ?>" aria-label="Copy <?php echo $h($method['label']); ?>">Copy</button>
                <button class="co-share" type="button" data-co-share="<?php echo $h($method['copy']); ?>" data-co-share-title="<?php echo $h($method['label']); ?>" aria-label="Share <?php echo $h($method['label']); ?>">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 10.6 6.8-4.2m-6.8 7 6.8 4.2"/></svg>
                </button>
              </span>
            </li>
          <?php endforeach; ?>
          <?php if (!$payLines): ?><li><span class="co-pay-copy"><strong>Payment details will appear here.</strong></span></li><?php endif; ?>
        </ul>
        <div class="co-msg" id="coMsg" hidden></div>
        <p class="co-security"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/></svg>Premium activates after we confirm your payment.</p>
      </div>
    </section>
  </div>
</main>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var $ = function (i) { return document.getElementById(i); };
  function say(text, cls) {
    var m = $('coMsg'); if (!m) return;
    m.hidden = false; m.className = 'co-msg ' + (cls || ''); m.textContent = text;
  }
  document.querySelectorAll('[data-co-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
      var text = button.getAttribute('data-co-copy') || '';
      var copied = function () {
        var oldText = button.textContent;
        button.textContent = 'Copied';
        setTimeout(function () { button.textContent = oldText; }, 1600);
      };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(copied).catch(function () {
          say('Could not copy the payment details. Please select and copy them manually.', 'err');
        });
        return;
      }
      var field = document.createElement('textarea');
      field.value = text;
      field.setAttribute('readonly', '');
      field.style.position = 'fixed';
      field.style.opacity = '0';
      document.body.appendChild(field);
      field.select();
      var success = document.execCommand('copy');
      field.remove();
      if (success) copied();
      else say('Could not copy the payment details. Please select and copy them manually.', 'err');
    });
  });
  document.querySelectorAll('[data-co-share]').forEach(function (button) {
    button.addEventListener('click', function () {
      var text = button.getAttribute('data-co-share') || '';
      if (navigator.share) {
        navigator.share({ title: button.getAttribute('data-co-share-title') || 'VibeStream payment details', text: text })
          .catch(function (error) {
            if (error.name !== 'AbortError') say('Could not share the payment details.', 'err');
          });
        return;
      }
      var copyButton = button.parentElement.querySelector('[data-co-copy]');
      if (copyButton) {
        copyButton.click();
        say('Sharing is not available here. Payment details copied instead.', 'ok');
      }
    });
  });
});
</script>
</body>
</html>