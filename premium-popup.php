<?php
require_once __DIR__ . '/premium-store.php';

function vs_premium_popup_eligible(string $username, bool $includeAdmins = false): bool
{
    if ($username === '' || (!$includeAdmins && vs_premium_is_admin($username))) {
        return false;
    }

    $pdo = vs_premium_pdo();
    if (!$pdo) {
        return false;
    }

    try {
        vs_premium_ensure($pdo);
        return !vs_premium_is_active(vs_premium_get($pdo, $username));
    } catch (Throwable $e) {
        error_log('Premium popup eligibility could not be checked: ' . $e->getMessage());
        return false;
    }
}

function vs_premium_popup_html(string $username, bool $eligible, string $upgradeUrl = 'premium.php'): string
{
    if ($username === '' || !$eligible) {
        return '';
    }

    $safeUsername = htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeUpgradeUrl = htmlspecialchars($upgradeUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return <<<HTML
<dialog class="vs-premium-prompt" id="vsPremiumPrompt" data-user="{$safeUsername}" aria-labelledby="vsPremiumPromptTitle" aria-describedby="vsPremiumPromptDescription">
  <div class="vs-premium-prompt-content">
    <button class="vs-premium-prompt-close" type="button" aria-label="Close Premium offer"><span aria-hidden="true">&times;</span></button>
    <div class="vs-premium-prompt-hero">
      <div class="vs-premium-prompt-copy">
        <div class="vs-premium-prompt-brand">
          <span class="vs-premium-prompt-crown" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none"><path d="m4 10 6 5 6-9 6 9 6-5-3 15H7L4 10Z" fill="currentColor"/><path d="M8 28h16" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg></span>
          <span class="vs-premium-prompt-brand-copy"><strong>Vibe<span>Stream</span></strong><small>PREMIUM</small></span>
        </div>
        <span class="vs-premium-prompt-kicker">A better way to watch</span>
        <h2 id="vsPremiumPromptTitle">More VibeStream.<br><span>Fewer limits.</span></h2>
        <p id="vsPremiumPromptDescription">Upgrade your experience with ad-free viewing, more playlists, extra Watch Later space, and downloads.</p>
      </div>
      <div class="vs-premium-prompt-art" aria-hidden="true">
        <svg viewBox="0 0 300 230" fill="none">
          <defs>
            <linearGradient id="vsPremiumPlay" x1="70" y1="45" x2="225" y2="190" gradientUnits="userSpaceOnUse"><stop stop-color="#ff3948"/><stop offset="1" stop-color="#8f0710"/></linearGradient>
            <filter id="vsPremiumGlow" x="-50%" y="-50%" width="200%" height="200%"><feGaussianBlur stdDeviation="9" result="blur"/><feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge></filter>
          </defs>
          <ellipse cx="153" cy="177" rx="125" ry="25" stroke="#ff2638" stroke-width="5" opacity=".8" transform="rotate(-13 153 177)"/>
          <ellipse cx="153" cy="177" rx="125" ry="25" stroke="#ff858b" stroke-width="1.5" opacity=".8" transform="rotate(-13 153 177)"/>
          <circle cx="146" cy="112" r="73" stroke="#a20d18" stroke-width="1" opacity=".65"/>
          <rect x="73" y="61" width="151" height="104" rx="27" fill="url(#vsPremiumPlay)" stroke="#ff737c" stroke-width="2.5" filter="url(#vsPremiumGlow)"/>
          <path d="M132 88v50l42-25-42-25Z" fill="white"/>
          <path d="m103 57 8-24 18 15 17-28 17 28 18-15 8 24z" fill="#b80d19" stroke="#ff6974" stroke-width="2.5"/>
          <path d="m39 44 7 12 12 7-12 7-7 12-7-12-12-7 12-7zM253 42l5 8 8 5-8 5-5 8-5-8-8-5 8-5z" fill="#ff3948"/>
          <circle cx="53" cy="129" r="23" fill="#130607" stroke="#ff3948" stroke-width="2"/>
          <path d="M42 129a11 11 0 0 1 19-7m1 7a11 11 0 0 1-19 7m1-18 17 22" stroke="#ff5963" stroke-width="2.5" stroke-linecap="round"/>
        </svg>
      </div>
    </div>
    <ul class="vs-premium-prompt-perks" aria-label="Premium benefits">
      <li><span class="vs-premium-prompt-perk-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="8.5"/><path d="m6 18 12-12"/></svg></span><span class="vs-premium-prompt-perk-label">Ad-free viewing</span><b aria-hidden="true">✓</b></li>
      <li><span class="vs-premium-prompt-perk-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 19V5l16 14V5"/><path d="M4 19 20 5"/></svg></span><span class="vs-premium-prompt-perk-label">More playlists</span><b aria-hidden="true">✓</b></li>
      <li><span class="vs-premium-prompt-perk-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span><span class="vs-premium-prompt-perk-label">More Watch Later space</span><b aria-hidden="true">✓</b></li>
      <li><span class="vs-premium-prompt-perk-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 3v12m0 0 5-5m-5 5-5-5"/><path d="M5 17v4h14v-4"/></svg></span><span class="vs-premium-prompt-perk-label">Downloads</span><b aria-hidden="true">✓</b></li>
    </ul>
    <div class="vs-premium-prompt-actions">
      <a class="vs-premium-prompt-upgrade" href="{$safeUpgradeUrl}"><span class="vs-premium-prompt-diamond" aria-hidden="true">◆</span>See Premium plans <span aria-hidden="true">→</span></a>
      <button class="vs-premium-prompt-later" type="button">Maybe later</button>
    </div>
  </div>
</dialog>
<style>
.vs-premium-prompt{width:min(840px,calc(100% - 32px));max-width:840px;max-height:calc(100% - 32px);overflow:auto;padding:0;border:1px solid #ff3948;border-radius:28px;background:radial-gradient(ellipse at 2% 0,rgba(229,9,20,.17),transparent 42%),radial-gradient(ellipse at 100% 100%,rgba(159,16,26,.18),transparent 46%),#080808;color:#f7f2f2;box-shadow:0 0 0 1px rgba(255,57,72,.25),0 0 34px rgba(229,9,20,.28),0 28px 90px rgba(0,0,0,.78)}
.vs-premium-prompt::backdrop{background:rgba(5,3,4,.78);backdrop-filter:blur(7px)}
.vs-premium-prompt-content{position:relative;padding:36px 46px 40px}
.vs-premium-prompt-close{position:absolute;top:18px;right:20px;z-index:2;display:grid;place-items:center;width:48px;height:48px;border:1px solid #ff3948;border-radius:14px;background:rgba(0,0,0,.72);color:#fff;font:inherit;font-size:30px;line-height:1;cursor:pointer;box-shadow:0 0 18px rgba(229,9,20,.32)}
.vs-premium-prompt-close:hover{background:#a90d18}
.vs-premium-prompt-hero{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(210px,.8fr);align-items:center;gap:16px;min-height:300px}
.vs-premium-prompt-copy{min-width:0}
.vs-premium-prompt-brand{display:flex;align-items:center;gap:14px;margin-bottom:22px}
.vs-premium-prompt-crown{display:grid;place-items:center;width:92px;height:92px;flex:0 0 92px;border:1px solid rgba(255,57,72,.85);border-radius:50%;background:radial-gradient(circle,rgba(229,9,20,.22),rgba(0,0,0,.92) 68%);color:#ffbd45;box-shadow:0 0 0 7px rgba(229,9,20,.08),0 0 28px rgba(229,9,20,.4)}
.vs-premium-prompt-crown svg{width:53px;height:53px;filter:drop-shadow(0 0 8px rgba(255,190,69,.65))}
.vs-premium-prompt-brand-copy{display:grid;justify-items:start;gap:6px}
.vs-premium-prompt-brand-copy strong{font-size:clamp(24px,3vw,34px);font-weight:850;letter-spacing:-.04em;color:#fff}
.vs-premium-prompt-brand-copy strong span{color:#ff3038}
.vs-premium-prompt-brand-copy small{padding:4px 12px;border:1px solid #ff3948;border-radius:999px;background:linear-gradient(90deg,#ef1b27,#9f101a);color:#fff;font-size:13px;font-weight:850;letter-spacing:.08em}
.vs-premium-prompt-kicker{display:block;margin-bottom:9px;color:#ff666e;font-size:11px;font-weight:850;letter-spacing:.16em;text-transform:uppercase}
.vs-premium-prompt h2{margin:0 0 14px;font-size:clamp(34px,5vw,54px);line-height:1.04;letter-spacing:-.045em;color:#fff}
.vs-premium-prompt h2 span{color:#ff202c;text-shadow:0 0 20px rgba(229,9,20,.3)}
.vs-premium-prompt p{max-width:58ch;margin:0;color:#d1c5c6;font-size:clamp(15px,1.8vw,20px);line-height:1.45}
.vs-premium-prompt-art{justify-self:center;width:min(100%,330px);filter:drop-shadow(0 0 20px rgba(255,26,38,.26))}
.vs-premium-prompt-art svg{display:block;width:100%;height:auto;overflow:visible}
.vs-premium-prompt-perks{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:11px 18px;margin:10px 0 0;padding:0;list-style:none}
.vs-premium-prompt-perks li{display:grid;grid-template-columns:52px minmax(0,1fr) 20px;align-items:center;gap:12px;min-width:0;min-height:62px;padding:8px 14px;border:1px solid rgba(255,57,72,.58);border-radius:19px;background:linear-gradient(110deg,rgba(255,30,42,.06),rgba(13,8,9,.92));font-size:15px;font-weight:650;box-shadow:inset 0 0 18px rgba(229,9,20,.035)}
.vs-premium-prompt-perk-icon{display:grid;place-items:center;width:48px;height:48px;border:1px solid rgba(255,57,72,.68);border-radius:50%;background:radial-gradient(circle,rgba(229,9,20,.22),rgba(18,6,7,.95));color:#ff626d;box-shadow:0 0 12px rgba(229,9,20,.15)}
.vs-premium-prompt-perk-icon svg{width:25px;height:25px;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.vs-premium-prompt-perk-label{min-width:0}
.vs-premium-prompt-perks li>b{color:#ff3038;font-size:22px}
.vs-premium-prompt-actions{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,.85fr);gap:18px;margin-top:36px}
.vs-premium-prompt-upgrade,.vs-premium-prompt-later{display:inline-flex;min-height:68px;align-items:center;justify-content:center;gap:12px;padding:14px 20px;border-radius:22px;font:inherit;font-size:18px;font-weight:800;text-decoration:none;cursor:pointer}
.vs-premium-prompt-upgrade{border:1px solid #ff7b82;background:linear-gradient(110deg,#ff202c,#c90012 58%,#8d0710);color:#fff;box-shadow:0 0 12px rgba(255,26,38,.82),0 0 32px rgba(229,9,20,.4),inset 0 1px rgba(255,255,255,.35)}
.vs-premium-prompt-upgrade:hover{color:#fff;filter:brightness(1.12);box-shadow:0 0 18px rgba(255,26,38,.95),0 0 38px rgba(229,9,20,.48)}
.vs-premium-prompt-diamond{font-size:23px}
.vs-premium-prompt-later{border:1px solid rgba(255,255,255,.5);background:linear-gradient(180deg,#161212,#080808);color:#fff}
.vs-premium-prompt-later:hover{border-color:#ff626d;background:#1c0c0e}
.vs-premium-prompt-close:focus-visible,.vs-premium-prompt-upgrade:focus-visible,.vs-premium-prompt-later:focus-visible{outline:3px solid #ff7780;outline-offset:3px}
@media(max-width:640px){.vs-premium-prompt-content{padding:30px 24px}.vs-premium-prompt-hero{grid-template-columns:1fr;min-height:0}.vs-premium-prompt-brand{margin-bottom:20px}.vs-premium-prompt-crown{width:68px;height:68px;flex-basis:68px}.vs-premium-prompt-crown svg{width:42px;height:42px}.vs-premium-prompt-art{position:absolute;right:20px;top:28px;width:112px;opacity:.38}.vs-premium-prompt-kicker{margin-top:16px}.vs-premium-prompt h2{font-size:clamp(34px,9vw,46px)}.vs-premium-prompt-perks{gap:9px}.vs-premium-prompt-perks li{grid-template-columns:36px minmax(0,1fr) 16px;gap:8px;min-height:54px;padding:7px 9px;font-size:12px;border-radius:14px}.vs-premium-prompt-perk-icon{width:34px;height:34px}.vs-premium-prompt-perk-icon svg{width:20px;height:20px}.vs-premium-prompt-actions{grid-template-columns:1fr;gap:10px;margin-top:24px}.vs-premium-prompt-upgrade,.vs-premium-prompt-later{min-height:54px;border-radius:16px;font-size:16px}}
@media(max-width:380px){.vs-premium-prompt-content{padding:26px 18px}.vs-premium-prompt-perks{grid-template-columns:1fr}.vs-premium-prompt-art{width:92px;right:12px;top:24px}.vs-premium-prompt-brand-copy strong{font-size:24px}}
</style>
<script>
(function () {
  var dialog = document.getElementById('vsPremiumPrompt');
  if (!dialog || typeof dialog.showModal !== 'function') return;
  var key = 'vs-premium-popup-dismissed:' + encodeURIComponent(dialog.dataset.user.toLowerCase());
  var dismissedAt;
  try {
    dismissedAt = Number(window.localStorage.getItem(key)) || 0;
  } catch (error) {
    return;
  }
  if (Date.now() - dismissedAt < 30 * 24 * 60 * 60 * 1000) return;
  function dismiss() {
    try { window.localStorage.setItem(key, String(Date.now())); } catch (error) {}
    if (dialog.open) dialog.close();
  }
  dialog.addEventListener('close', function () {
    try { window.localStorage.setItem(key, String(Date.now())); } catch (error) {}
  });
  dialog.querySelector('.vs-premium-prompt-close').addEventListener('click', dismiss);
  dialog.querySelector('.vs-premium-prompt-later').addEventListener('click', dismiss);
  dialog.querySelector('.vs-premium-prompt-upgrade').addEventListener('click', function () {
    try { window.localStorage.setItem(key, String(Date.now())); } catch (error) {}
  });
  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) dismiss();
  });
  setTimeout(function () { if (!dialog.open) dialog.showModal(); }, 1200);
})();
</script>
HTML;
}
