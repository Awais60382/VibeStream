<?php
/*
 * VibeStream admin panel - My pay (every admin sees ONLY their own pay).
 * Restyled to match the neon-red dashboard mockup.
 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/admin-permissions.php';
vs_admin_enforce_route();
if (!isset($_SESSION['AdminSession']) && (!isset($_SESSION['role']) || strcasecmp((string)$_SESSION['role'], 'Admin') !== 0)) {
    header('Location: ../login.php'); exit;
}

include_once "../connection.php";
include_once "ui_helpers.php";
require_once __DIR__ . '/owner-guard.php';
require_once __DIR__ . '/owner-notice-store.php';
require_once __DIR__ . '/admin-pay-core.php';

if (!isset($pdo) || !($pdo instanceof PDO)) { http_response_code(500); exit('No database connection found.'); }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$vsIsOwnerView = function_exists('vs_is_owner') && vs_is_owner($pdo);
vs_pay_ensure($pdo);

$PM = [];
$me = vs_notice_me($pdo);
$PM['name'] = (string)$me['name'];
$PM['key']  = mb_strtolower(trim($PM['name']));

$PM['month'] = (string)($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $PM['month']) || $PM['month'] > date('Y-m')) { $PM['month'] = date('Y-m'); }
$PM['monthLabel'] = date('F Y', strtotime($PM['month'] . '-01'));
$PM['prevMonth']  = date('Y-m', strtotime($PM['month'] . '-01 -1 month'));
$PM['nextMonth']  = date('Y-m', strtotime($PM['month'] . '-01 +1 month'));

$PM['settings'] = [];
$q = $pdo->prepare('SELECT * FROM admin_pay_settings WHERE username = ? LIMIT 1');
$q->execute([$PM['key']]);
if ($row = $q->fetch(PDO::FETCH_ASSOC)) { $PM['settings'][$PM['key']] = $row; }
$PM['self'] = [['username' => $PM['name']]];
$PM['cur']  = $vsIsOwnerView ? null : (vs_pay_build($pdo, $PM['month'], $PM['self'], $PM['settings'])['rows'][0] ?? null);

$PM['history'] = [];
for ($i = 0; $i < ($vsIsOwnerView ? 0 : 6); $i++) {
    $m = date('Y-m', strtotime(date('Y-m-01') . ' -' . $i . ' months'));
    $r = vs_pay_build($pdo, $m, $PM['self'], $PM['settings'])['rows'][0] ?? null;
    if ($r) { $PM['history'][] = ['month' => $m, 'row' => $r]; }
}

$PM['days'] = [];
foreach (vs_checkin_json_read(VS_CHECKIN_DAILY) as $day => $names) {
    if (strpos((string)$day, $PM['month']) !== 0 || !is_array($names)) continue;
    foreach ($names as $nm => $sc) {
        if (mb_strtolower(trim((string)$nm)) === $PM['key'] && (int)$sc > 0) { $PM['days'][(string)$day] = ((int)$sc) / 3600; }
    }
}
krsort($PM['days']);

$q = $pdo->prepare('SELECT amount, reason, created_at FROM admin_pay_bonus WHERE month = ? AND username = ? ORDER BY created_at DESC');
$q->execute([$PM['month'], $PM['key']]);
$PM['bonuses'] = $q->fetchAll(PDO::FETCH_ASSOC);
if (!$PM['bonuses']) {
    $q = $pdo->prepare('SELECT amount, reason, created_at FROM admin_pay_bonus WHERE month = ? AND LOWER(TRIM(username)) = ? ORDER BY created_at DESC');
    $q->execute([$PM['month'], $PM['key']]);
    $PM['bonuses'] = $q->fetchAll(PDO::FETCH_ASSOC);
}
$q = $pdo->prepare('SELECT hours, reason, created_at FROM admin_pay_adjust WHERE month = ? AND username = ? ORDER BY id DESC');
$q->execute([$PM['month'], $PM['key']]);
$PM['adjusts'] = $q->fetchAll(PDO::FETCH_ASSOC);

$PM['title']  = (string)($PM['settings'][$PM['key']]['title'] ?? '');
$PM['canPay'] = $vsIsOwnerView || (bool)preg_match('/\b(ceo|manager)\b/i', $PM['title']);
if (empty($_SESSION['my_pay_csrf'])) { $_SESSION['my_pay_csrf'] = bin2hex(random_bytes(16)); }
$PM['csrf'] = (string)$_SESSION['my_pay_csrf'];

$vsMpTeam = static function (PDO $pdo, string $selfKey): array {
    $out = [];
    try {
        $uc = vs_cols($pdo, 'users') ?: [];
        $un = vs_pick($uc, ['username','user_name','login','uname']);
        $rc = vs_pick($uc, ['role','user_role','usertype','user_type','account_type']);
        $ec = vs_pick($uc, ['email','email_address','mail']);
        if ($un && $rc) {
            $sel = "`$un` AS n" . ($ec ? ", `$ec` AS e" : ", '' AS e");
            foreach ($pdo->query("SELECT $sel FROM `users` WHERE LOWER(`$rc`) = 'admin' ORDER BY `$un`")->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $n = trim((string)$u['n']); $k = mb_strtolower($n);
                if ($n === '' || $k === $selfKey) continue;
                if (function_exists('vs_is_site_owner_email') && trim((string)$u['e']) !== '' && vs_is_site_owner_email(strtolower(trim((string)$u['e'])))) continue;
                $out[$k] = ['username' => $n];
            }
        }
    } catch (Throwable $ex) { error_log('my-pay team list failed: ' . $ex->getMessage()); }
    return array_values($out);
};
$vsMpSettings = static function (PDO $pdo): array {
    $o = [];
    foreach ($pdo->query('SELECT * FROM admin_pay_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) { $o[mb_strtolower((string)$r['username'])] = $r; }
    return $o;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = ['ok' => false, 'msg' => 'Could not save the payment.'];
    $pMon = (string)($_POST['month'] ?? '');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $pMon) || $pMon > date('Y-m')) { $pMon = date('Y-m'); }
    $pKey = mb_strtolower(trim((string)($_POST['admin'] ?? '')));
    if (!hash_equals($PM['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $flash['msg'] = 'The page expired. Refresh and try again.';
    } elseif (($_POST['do'] ?? '') === 'request_payout') {
        if ($vsIsOwnerView) { $flash['msg'] = 'The site owner does not receive payroll.'; }
        elseif ($pMon !== $PM['month'] || $pMon !== date('Y-m')) { $flash['msg'] = 'Payout requests are only available for the current payroll month.'; }
        else {
            $payRow = vs_pay_build($pdo, $pMon, $PM['self'], $PM['settings'])['rows'][0] ?? null;
            if (!$payRow || $payRow['status'] !== 'pending' || empty($payRow['eligible']) || $payRow['amount'] <= 0) { $flash['msg'] = 'There is no eligible unpaid balance to request for this month.'; }
            else {
                try {
                    $pdo->beginTransaction();
                    $rq = $pdo->prepare('SELECT status FROM admin_pay_payout_requests WHERE month = ? AND username = ? FOR UPDATE');
                    $rq->execute([$pMon, $PM['key']]); $rs = $rq->fetchColumn();
                    if ($rs === 'pending') { $flash['msg'] = 'A payout request for this month is already awaiting review.'; }
                    elseif ($rs === 'paid') { $flash['msg'] = 'This month has already been paid.'; }
                    else {
                        $pdo->prepare("INSERT INTO admin_pay_payout_requests (month,username,amount,status,requested_at) VALUES (?,?,?,'pending',NOW()) ON DUPLICATE KEY UPDATE amount=VALUES(amount),status='pending',requested_at=NOW(),reviewed_at=NULL,reviewed_by='',review_note=''")->execute([$pMon,$PM['key'],$payRow['amount']]);
                        $flash = ['ok' => true, 'msg' => 'Payout request sent to the site owner. No fee was deducted.'];
                    }
                    $pdo->commit();
                    if ($flash['ok']) { vs_pay_log($pdo, $PM['name'] . ' requested a payout of ' . vs_pay_money((float)$payRow['amount']) . ' for ' . $pMon); }
                } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } error_log('my-pay payout request failed: '.$ex->getMessage()); $flash['msg'] = 'The payout request could not be saved.'; }
            }
        }
    } elseif (!$PM['canPay'] || ($_POST['do'] ?? '') !== 'markpaid') { $flash['msg'] = 'You are not allowed to mark payments as paid.'; }
    elseif ($pKey === '' || $pKey === $PM['key']) { $flash['msg'] = 'You cannot mark your own pay as paid.'; }
    else {
        try {
            $team = $vsMpTeam($pdo, $PM['key']);
            $match = array_values(array_filter($team, static fn($t) => mb_strtolower($t['username']) === $pKey));
            if (!$match) { $flash['msg'] = 'That admin was not found.'; }
            else {
                vs_activity_ensure($pdo);
                $pdo->beginTransaction();
                $pdo->prepare('SELECT status FROM admin_pay_months WHERE month = ? AND username = ? FOR UPDATE')->execute([$pMon,$pKey]);
                $row = vs_pay_build($pdo, $pMon, $match, $vsMpSettings($pdo))['rows'][0] ?? null;
                if (!$row) { $pdo->rollBack(); $flash['msg'] = "Could not work out that admin's pay."; }
                elseif ($row['status'] === 'paid') { $pdo->rollBack(); $flash['msg'] = $row['name'].' is already marked as paid.'; }
                elseif ($row['status'] !== 'pending' || $row['amount'] <= 0) { $pdo->rollBack(); $flash['msg'] = $row['name'].' has nothing payable.'; }
                else {
                    $pdo->prepare("INSERT INTO admin_pay_months (month,username,status,paid_amount,updated_at,paid_by,paid_at) VALUES (?,?,'paid',?,NOW(),?,NOW()) ON DUPLICATE KEY UPDATE status='paid',paid_amount=VALUES(paid_amount),updated_at=NOW(),paid_by=VALUES(paid_by),paid_at=VALUES(paid_at)")->execute([$pMon,$pKey,$row['amount'],mb_substr($PM['name'],0,100)]);
                    $pdo->prepare("UPDATE admin_pay_payout_requests SET status='paid',reviewed_at=NOW(),reviewed_by=?,review_note='Marked paid from team payroll' WHERE month=? AND username=? AND status='pending'")->execute([mb_substr($PM['name'],0,100),$pMon,$pKey]);
                    $pdo->commit();
                    vs_pay_log($pdo, $PM['name'].' marked '.$row['name'].' as paid: '.vs_pay_money($row['amount']).' for '.$pMon);
                    $flash = ['ok' => true, 'msg' => $row['name'].' marked as paid: '.vs_pay_money($row['amount']).'.'];
                }
            }
        } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } error_log('my-pay markpaid failed: '.$ex->getMessage()); }
    }
    $_SESSION['my_pay_flash'] = $flash;
    header('Location: my-pay.php?month='.urlencode($pMon)); exit;
}
$PM['flash'] = $_SESSION['my_pay_flash'] ?? null;
unset($_SESSION['my_pay_flash']);

$PM['payoutRequest'] = null;
$PM['totalPaid'] = 0.0;
if (!$vsIsOwnerView) {
    $q = $pdo->prepare('SELECT status,amount,requested_at,reviewed_at,review_note FROM admin_pay_payout_requests WHERE month=? AND username=? LIMIT 1');
    $q->execute([$PM['month'],$PM['key']]); $PM['payoutRequest'] = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $q = $pdo->prepare("SELECT COALESCE(SUM(paid_amount),0) FROM admin_pay_months WHERE username=? AND status='paid'");
    $q->execute([$PM['key']]); $PM['totalPaid'] = (float)$q->fetchColumn();
}
$PM['requestable'] = !$vsIsOwnerView && $PM['month'] === date('Y-m') && !empty($PM['cur'])
    && $PM['cur']['status'] === 'pending' && !empty($PM['cur']['eligible']) && (float)$PM['cur']['amount'] > 0
    && ($PM['payoutRequest']['status'] ?? '') !== 'pending' && ($PM['payoutRequest']['status'] ?? '') !== 'paid';

$PM['team'] = [];
if ($PM['canPay']) { $PM['team'] = vs_pay_build($pdo, $PM['month'], $vsMpTeam($pdo, $PM['key']), $vsMpSettings($pdo))['rows']; }
$PM['teamTotals'] = ['earnings'=>0.0,'available'=>0.0,'paid'=>0.0];
foreach ($PM['team'] as $tr) {
    $PM['teamTotals']['earnings'] += (float)$tr['live'];
    if ($tr['status']==='pending'&&!empty($tr['eligible'])) { $PM['teamTotals']['available'] += (float)$tr['amount']; }
    elseif ($tr['status']==='paid') { $PM['teamTotals']['paid'] += (float)$tr['amount']; }
}

include "header.php";
if (function_exists('vs_print_styles')) { vs_print_styles(); }

$c = $PM['cur'];
$stMeta = ['paid'=>['Paid','text-bg-success'],'pending'=>['Pending','text-bg-warning'],'nopay'=>['Not paid','text-bg-danger']];
$hoursPay = $c ? round($c['hours'] * $c['rate'], 2) : 0.0;
$availableBalance = $c && $c['status']==='pending' && !empty($c['eligible']) ? (float)$c['amount'] : 0.0;
$minH = (float)VS_PAY_MIN_HOURS; $minA = (int)VS_PAY_MIN_ACTIONS;
$prevRow = null;
if ($c) { $prevRow = vs_pay_build($pdo, $PM['prevMonth'], $PM['self'], $PM['settings'])['rows'][0] ?? null; }
$mpTrend = static function (float $now, ?float $before): string {
    if ($before===null||$before<=0) return $now>0?'<span class="myp-trend up">↑ new</span>':'';
    $p = (int)round(($now-$before)/$before*100);
    return '<span class="myp-trend '.($p>=0?'up':'down').'">'.($p>=0?'↑ ':'↓ ').abs($p).'%</span>';
};
$estimated = 0.0; $negAdj = 0.0; $basePay = 0.0; $deduct = 0.0;
if ($c) {
    $estimated = $c['status']==='paid' ? (float)$c['amount'] : round($hoursPay + $c['bonus'], 2);
    $negAdj = max(0.0,-(float)$c['adj']); $basePay = round(($c['hours']+$negAdj)*$c['rate'],2); $deduct = round($negAdj*$c['rate'],2);
}
$mpM = static function (float $v): string { return VS_PAY_CURRENCY.' '.(abs($v-round($v))<0.005?number_format($v,0):number_format($v,2)); };
$mpFeed = [];
foreach ($PM['bonuses'] as $b) { $mpFeed[] = ['t'=>strtotime((string)$b['created_at'])?:0,'kind'=>'bonus','title'=>'Task Bonus','sub'=>(string)$b['reason'],'val'=>'+ '.$mpM((float)$b['amount']),'pos'=>true]; }
foreach ($PM['adjusts'] as $ad) { $hv=(float)$ad['hours']; $mpFeed[]=['t'=>strtotime((string)$ad['created_at'])?:0,'kind'=>$hv<0?'minus':'plus','title'=>'Hours Adjustment','sub'=>(string)$ad['reason'],'val'=>($hv>0?'+':'').rtrim(rtrim(number_format($hv,2,'.',''),'0'),'.').' hrs','pos'=>$hv>=0]; }
usort($mpFeed, static fn($a,$b)=>$b['t']<=>$a['t']);
$stBadge=['paid'=>['Paid','ok'],'pending'=>['Pending','warn'],'nopay'=>['Not Paid','bad']];
$sb = $c ? $stBadge[$c['status']] : ['—',''];

/* pagination for feed */
$feedPage = max(1,(int)($_GET['fp']??1));
$feedPer  = 5;
$feedTotal = count($mpFeed);
$feedPages = max(1,(int)ceil($feedTotal/$feedPer));
$feedPage  = min($feedPage,$feedPages);
$feedSlice = array_slice($mpFeed,($feedPage-1)*$feedPer,$feedPer);
$feedFrom  = $feedTotal ? ($feedPage-1)*$feedPer+1 : 0;
$feedTo    = min($feedPage*$feedPer,$feedTotal);

function myp_url(array $extra=[]): string {
    $p = array_merge(['month'=>$_GET['month']??date('Y-m'),'fp'=>$_GET['fp']??1],$extra);
    return '?'.http_build_query(array_filter($p,fn($v)=>$v!==null&&$v!==''));
}
$esc = static fn($s): string => htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
?>
<style>
/* ═══════════════════════════════════════════
   MY PAY  –  neon red dashboard style
═══════════════════════════════════════════ */
/* ── force override of admin shell / Bootstrap dark-blue tokens ── */
.admin-content.myp-page,
.dashboard-content.myp-page,
main.myp-page {
  --bs-body-bg: #0a0a0b !important;
  --bs-body-color: #f0f0f4 !important;
  --bs-border-color: rgba(232,25,44,.22) !important;
  background: #0a0a0b !important;
}

/* ── page-scoped tokens ── */
.myp-page {
  --myp-red:   #e8192c;
  --myp-red2:  #b30d1d;
  --myp-bg:    #0a0a0b;
  --myp-card:  #130d0e;
  --myp-card2: #1a1012;
  --myp-line:  rgba(232,25,44,.30);
  --myp-line2: rgba(232,25,44,.14);
  --myp-text:  #f4eeef;
  --myp-muted: #9a8a8d;
  --myp-glow:  rgba(232,25,44,.30);
  --myp-green: #22c55e;
}

.myp-page { color:var(--myp-text); background:var(--myp-bg) !important; min-height:100vh; padding:28px 32px 80px; font-variant-numeric:tabular-nums; }

/* ── hero ── */
.myp-hero { display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap; margin-bottom:28px; }
.myp-hero-left { display:flex; align-items:center; gap:18px; }
.myp-hero-ico { width:72px; height:72px; border-radius:18px; display:grid; place-items:center; font-size:2rem; color:#fff;
  background:linear-gradient(145deg,var(--myp-red),var(--myp-red2)); box-shadow:0 0 28px var(--myp-glow),inset 0 1px 0 rgba(255,255,255,.18); flex:0 0 auto; }
.myp-hero h1 { margin:0; font-size:2rem; font-weight:800; }
.myp-hero h1 span { color:var(--myp-red); }
.myp-hero p  { margin:4px 0 0; font-size:.9rem; color:var(--myp-muted); }
.myp-req-btn { display:inline-flex; align-items:center; gap:9px; padding:12px 22px; border-radius:12px; font-size:.9rem; font-weight:700; color:#fff;
  background:transparent; border:1.5px solid var(--myp-red); transition:.15s; cursor:pointer; white-space:nowrap; }
.myp-req-btn:hover:not(:disabled) { background:var(--myp-red); box-shadow:0 6px 20px var(--myp-glow); color:#fff; }
.myp-req-btn:disabled { opacity:.45; cursor:not-allowed; }
.myp-month-nav { display:flex; align-items:center; gap:0; border:1px solid var(--myp-line2); border-radius:12px; overflow:hidden; background:var(--myp-card); }
.myp-month-nav a,.myp-month-nav span { width:40px; height:40px; display:grid; place-items:center; color:var(--myp-muted); text-decoration:none; }
.myp-month-nav a:hover { background:rgba(255,255,255,.06); color:var(--myp-text); }
.myp-month-nav span.off { opacity:.3; }
.myp-month-nav strong { padding:0 16px; border-left:1px solid var(--myp-line2); border-right:1px solid var(--myp-line2); font-size:.88rem; font-weight:600; white-space:nowrap; color:var(--myp-text); }

/* ── alerts ── */
.myp-alert { padding:12px 16px; border-radius:12px; font-size:.88rem; margin-bottom:16px; display:flex; align-items:center; gap:10px; }
.myp-alert.ok  { background:rgba(34,197,94,.1); border:1px solid rgba(34,197,94,.3); color:#4ade80; }
.myp-alert.err { background:rgba(232,25,44,.1); border:1px solid rgba(232,25,44,.3); color:#ff6b7a; }

/* ── stat cards ── */
.myp-stats { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; margin-bottom:20px; }
.myp-stat { display:flex; align-items:center; gap:16px; padding:22px 20px; border-radius:16px;
  background:linear-gradient(145deg,#1c0a0d,#100608); border:1px solid rgba(232,25,44,.30); transition:.15s; }
.myp-stat:hover { border-color:rgba(232,25,44,.55); box-shadow:0 0 28px rgba(232,25,44,.12); }
.myp-stat-ico { width:56px; height:56px; border-radius:50%; display:grid; place-items:center;
  font-size:1.5rem; color:#ff5962; background:rgba(140,15,25,.55); box-shadow:0 0 18px rgba(232,25,44,.30); flex:0 0 auto; }
.myp-stat-label { font-size:.82rem; color:var(--myp-muted); margin-bottom:4px; }
.myp-stat-val   { font-size:2rem; font-weight:800; line-height:1; color:#fff; }
.myp-trend { font-size:.82rem; font-weight:700; margin-top:5px; }
.myp-trend.up   { color:var(--myp-green); }
.myp-trend.down { color:#ff6b7a; }

/* ── 2-col main layout ── */
.myp-main { display:grid; grid-template-columns:1fr 360px; gap:16px; margin-bottom:16px; }

/* ── card base ── */
.myp-card { background:linear-gradient(160deg,#160a0c,#0d0608); border:1px solid rgba(232,25,44,.22); border-radius:16px; padding:20px; }
.myp-card-head { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:18px; flex-wrap:wrap; }
.myp-card-head h2 { margin:0; font-size:1.05rem; font-weight:800; display:flex; align-items:center; gap:10px; color:#fff; }
.myp-card-head h2 i { color:var(--myp-red); font-size:1.1rem; }

/* ── history table ── */
.myp-table { width:100%; border-collapse:collapse; font-size:.875rem; }
.myp-table thead th { padding:11px 12px; text-align:left; font-size:.78rem; font-weight:700; color:#c8b8bb;
  letter-spacing:.03em; background:rgba(232,25,44,.14);
  border-bottom:1px solid rgba(232,25,44,.25); }
.myp-table tbody tr { border-top:1px solid rgba(232,25,44,.08); transition:.12s; }
.myp-table tbody tr:first-child { border-top:0; }
.myp-table tbody tr:hover { background:rgba(232,25,44,.06); }
.myp-table td { padding:13px 12px; vertical-align:middle; color:var(--myp-text); }
.myp-amount-pos { color:#22c55e; font-weight:700; }
.myp-badge { display:inline-flex; align-items:center; justify-content:center; padding:5px 14px;
  border-radius:999px; font-size:.75rem; font-weight:700; }
.myp-badge.ok  { background:rgba(34,197,94,.18); color:#4ade80; border:1px solid rgba(34,197,94,.4); }
.myp-badge.warn{ background:rgba(245,158,11,.18); color:#fcd34d; border:1px solid rgba(245,158,11,.4); }
.myp-badge.bad { background:rgba(232,25,44,.18);  color:#ff6b7a; border:1px solid rgba(232,25,44,.4); }

/* pagination */
.myp-pager { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-top:16px; padding-top:14px;
  border-top:1px solid rgba(232,25,44,.14); flex-wrap:wrap; }
.myp-pager-info { font-size:.82rem; color:var(--myp-muted); }
.myp-pages { display:flex; gap:6px; }
.myp-pg { display:inline-flex; align-items:center; justify-content:center; width:34px; height:34px;
  border-radius:8px; border:1px solid rgba(232,25,44,.22); background:rgba(232,25,44,.06); color:var(--myp-muted);
  font-size:.82rem; font-weight:700; text-decoration:none; transition:.12s; }
.myp-pg:hover  { border-color:rgba(232,25,44,.5); color:#fff; }
.myp-pg.active { background:var(--myp-red); border-color:var(--myp-red); color:#fff; box-shadow:0 0 14px var(--myp-glow); }
.myp-pg.disabled { opacity:.3; pointer-events:none; }

/* ── filter pill for table ── */
.myp-filter-pill { padding:7px 16px; border-radius:999px; border:1px solid rgba(232,25,44,.35);
  background:rgba(232,25,44,.08); color:var(--myp-text); font-size:.8rem; font-weight:600; cursor:pointer;
  appearance:none; outline:0; transition:.12s;
  background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='7'%3E%3Cpath d='M1 1l4 4 4-4' stroke='%239a8a8d' stroke-width='1.5' fill='none' stroke-linecap='round'/%3E%3C/svg%3E");
  background-repeat:no-repeat; background-position:right 10px center; padding-right:28px; }
.myp-filter-pill:focus { border-color:var(--myp-red); }

/* ── payout info card ── */
.myp-payout-row { display:flex; align-items:center; gap:14px; padding:16px 0; border-bottom:1px solid rgba(232,25,44,.12); }
.myp-payout-row:last-child { border-bottom:0; }
.myp-payout-ico { width:46px; height:46px; border-radius:12px; display:grid; place-items:center;
  background:rgba(232,25,44,.12); color:#ff5962; font-size:1.25rem; flex:0 0 auto; }
.myp-payout-label { font-size:.78rem; color:var(--myp-muted); margin-bottom:3px; }
.myp-payout-val   { font-size:1rem; font-weight:800; color:#fff; }
.myp-payout-action { margin-left:auto; padding:7px 16px; border-radius:8px; border:1.5px solid var(--myp-red);
  color:var(--myp-red); font-size:.8rem; font-weight:700; background:transparent; cursor:pointer; transition:.12s; text-decoration:none; white-space:nowrap; }
.myp-payout-action:hover { background:var(--myp-red); color:#fff; }
.myp-payout-amount { margin-left:auto; padding:9px 18px; border-radius:12px; background:var(--myp-red);
  color:#fff; font-size:.95rem; font-weight:800; box-shadow:0 0 16px var(--myp-glow); white-space:nowrap; }

/* ── info notice bar ── */
.myp-notice { display:flex; align-items:center; gap:12px; padding:16px 20px; border-radius:12px;
  border:1px solid rgba(232,25,44,.28); background:rgba(232,25,44,.07); color:var(--myp-muted); font-size:.875rem; margin-top:16px; }
.myp-notice i { color:var(--myp-red); font-size:1.25rem; flex:0 0 auto; }

/* ── print payslip ── */
.myp-slip { display:none; }
@media print {
  body *{visibility:hidden}
  #mpSlip,#mpSlip *{visibility:visible}
  #mpSlip{display:block!important;position:absolute;left:0;top:0;width:100%;padding:28px;background:#fff;color:#111;font-family:Arial,Helvetica,sans-serif}
  #mpSlip h1{font-size:22px;margin:0 0 2px}
  #mpSlip table{width:100%;border-collapse:collapse;font-size:13px;margin-bottom:16px}
  #mpSlip th,#mpSlip td{padding:8px 6px;border-bottom:1px solid #ddd;text-align:left}
  #mpSlip td.r,#mpSlip th.r{text-align:right}
  #mpSlip tr.tot td{font-weight:700;border-top:2px solid #111;border-bottom:0}
}

/* ── responsive ── */
@media(max-width:1100px) { .myp-main { grid-template-columns:1fr; } }
@media(max-width:768px)  { .myp-stats { grid-template-columns:1fr; } .myp-page { padding:16px 14px 60px; } }

/* ── hard override: prevent admin shell from bleeding dark-blue bg ── */
.admin-shell .admin-content:has(.myp-page),
.admin-shell .dashboard-content:has(.myp-page),
.admin-content:has(.myp-page),
body:has(.myp-page) .admin-content,
body:has(.myp-page) .dashboard-content {
  background: #0a0a0b !important;
}
/* fallback for browsers without :has() */
.myp-page * { box-sizing:border-box; }
</style>

<main class="admin-content myp-page" style="background:#0a0a0b!important">

  <!-- HERO -->
  <div class="myp-hero">
    <div class="myp-hero-left">
      <div class="myp-hero-ico"><i class="bi bi-wallet2"></i></div>
      <div>
        <h1>My <span>Pay</span></h1>
        <p>View your earnings and request payouts</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
      <?php if (!$vsIsOwnerView && $PM['month'] === date('Y-m')): ?>
        <?php if ($PM['requestable']): ?>
          <form method="post" style="margin:0" onsubmit="return confirm('Request payout of <?php echo $esc($mpM((float)$c['amount'])); ?> for <?php echo $esc($PM['monthLabel']); ?>?')">
            <input type="hidden" name="csrf"  value="<?php echo $esc($PM['csrf']); ?>">
            <input type="hidden" name="do"    value="request_payout">
            <input type="hidden" name="month" value="<?php echo $esc($PM['month']); ?>">
            <button type="submit" class="myp-req-btn"><i class="bi bi-credit-card-2-front"></i>Request Payout</button>
          </form>
        <?php else: ?>
          <button class="myp-req-btn" disabled>
            <i class="bi bi-credit-card-2-front"></i>
            <?php echo ($PM['payoutRequest']['status']??'')==='pending' ? 'Request Pending' : ($c&&$c['status']==='paid'?'Paid This Month':'Request Payout'); ?>
          </button>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($c): ?>
        <button class="myp-req-btn" onclick="window.print()" style="border-color:var(--myp-line2);color:var(--myp-muted)"><i class="bi bi-printer"></i>Print</button>
      <?php endif; ?>
      <div class="myp-month-nav">
        <a href="<?php echo $esc('my-pay.php?month='.$PM['prevMonth']); ?>" aria-label="Prev"><i class="bi bi-chevron-left"></i></a>
        <strong><i class="bi bi-calendar3"></i> <?php echo $esc($PM['monthLabel']); ?></strong>
        <?php if ($PM['month'] < date('Y-m')): ?>
          <a href="<?php echo $esc('my-pay.php?month='.$PM['nextMonth']); ?>" aria-label="Next"><i class="bi bi-chevron-right"></i></a>
        <?php else: ?>
          <span class="off"><i class="bi bi-chevron-right"></i></span>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- ALERTS -->
  <?php if ($PM['flash']): ?>
    <div class="myp-alert <?php echo !empty($PM['flash']['ok'])?'ok':'err'; ?>">
      <i class="bi <?php echo !empty($PM['flash']['ok'])?'bi-check-circle-fill':'bi-exclamation-circle-fill'; ?>"></i>
      <?php echo $esc($PM['flash']['msg']); ?>
    </div>
  <?php endif; ?>

  <?php if ($vsIsOwnerView): ?>
    <!-- OWNER VIEW -->
    <div class="myp-stats">
      <div class="myp-stat"><div class="myp-stat-ico"><i class="bi bi-cash-stack"></i></div>
        <div><div class="myp-stat-label">Team Earnings · <?php echo $esc($PM['monthLabel']); ?></div>
        <div class="myp-stat-val"><?php echo $esc($mpM((float)$PM['teamTotals']['earnings'])); ?></div></div></div>
      <div class="myp-stat"><div class="myp-stat-ico"><i class="bi bi-wallet2"></i></div>
        <div><div class="myp-stat-label">Available Balance</div>
        <div class="myp-stat-val"><?php echo $esc($mpM((float)$PM['teamTotals']['available'])); ?></div></div></div>
      <div class="myp-stat"><div class="myp-stat-ico"><i class="bi bi-calendar-check"></i></div>
        <div><div class="myp-stat-label">Total Payouts · This Month</div>
        <div class="myp-stat-val"><?php echo $esc($mpM((float)$PM['teamTotals']['paid'])); ?></div></div></div>
    </div>
    <div class="myp-notice"><i class="bi bi-info-circle-fill"></i>Owner accounts are not paid through My Pay. Manage team rates and payouts from the <a href="admin-pay.php" style="color:var(--myp-red);font-weight:700">Payroll page</a>.</div>

  <?php elseif (!$c): ?>
    <div class="myp-alert err"><i class="bi bi-exclamation-circle-fill"></i>Your pay could not be loaded right now.</div>

  <?php else: ?>

  <!-- STAT CARDS -->
  <div class="myp-stats">
    <div class="myp-stat">
      <div class="myp-stat-ico"><i class="bi bi-currency-dollar"></i></div>
      <div>
        <div class="myp-stat-label">Total Earnings</div>
        <div class="myp-stat-val"><?php echo $esc($mpM($estimated)); ?></div>
        <?php echo $mpTrend($estimated, $prevRow ? round((float)$prevRow['hours']*(float)$prevRow['rate']+(float)$prevRow['bonus'],2) : null); ?>
      </div>
    </div>
    <div class="myp-stat">
      <div class="myp-stat-ico"><i class="bi bi-graph-up-arrow"></i></div>
      <div>
        <div class="myp-stat-label">Available Balance</div>
        <div class="myp-stat-val"><?php echo $esc($mpM($availableBalance)); ?></div>
        <?php echo $mpTrend($availableBalance, $prevRow&&$prevRow['status']==='pending'?(float)$prevRow['amount']:null); ?>
      </div>
    </div>
    <div class="myp-stat">
      <div class="myp-stat-ico"><i class="bi bi-calendar-check-fill"></i></div>
      <div>
        <div class="myp-stat-label">Total Payouts</div>
        <div class="myp-stat-val"><?php echo $esc($mpM((float)$PM['totalPaid'])); ?></div>
      </div>
    </div>
  </div>

  <!-- MAIN 2-COL -->
  <div class="myp-main">

    <!-- LEFT: Earnings History table -->
    <div class="myp-card">
      <div class="myp-card-head">
        <h2><i class="bi bi-clock-history"></i>Earnings History</h2>
        <select class="myp-filter-pill" onchange="location.href=this.value">
          <option value="<?php echo $esc(myp_url(['fp'=>1,'hf'=>'30'])); ?>"<?php echo ($_GET['hf']??'30')==='30'?' selected':''; ?>>Last 30 Days</option>
          <option value="<?php echo $esc(myp_url(['fp'=>1,'hf'=>'90'])); ?>"<?php echo ($_GET['hf']??'')==='90'?' selected':''; ?>>Last 90 Days</option>
          <option value="<?php echo $esc(myp_url(['fp'=>1,'hf'=>'all'])); ?>"<?php echo ($_GET['hf']??'')==='all'?' selected':''; ?>>All Time</option>
        </select>
      </div>

      <table class="myp-table">
        <thead>
          <tr>
            <th>Date</th>
            <th>Description</th>
            <th>Amount</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$feedSlice): ?>
            <tr><td colspan="4" style="text-align:center;padding:32px;color:var(--myp-muted)">
              <i class="bi bi-inbox" style="display:block;font-size:2rem;margin-bottom:8px"></i>No records this month.
            </td></tr>
          <?php else: ?>
            <?php foreach ($feedSlice as $f): ?>
              <tr>
                <td style="color:var(--myp-muted);white-space:nowrap"><?php echo $f['t'] ? date('M d, Y', $f['t']) : '—'; ?></td>
                <td style="font-weight:600"><?php echo $esc($f['title'].($f['sub']?' · '.$f['sub']:'')); ?></td>
                <td class="myp-amount-pos"><?php echo $esc($f['val']); ?></td>
                <td><span class="myp-badge ok">Completed</span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>

      <!-- pagination -->
      <div class="myp-pager">
        <div class="myp-pager-info">Showing <?php echo $feedFrom; ?> to <?php echo $feedTo; ?> of <?php echo $feedTotal; ?> entries</div>
        <div class="myp-pages">
          <a class="myp-pg <?php echo $feedPage<=1?'disabled':''; ?>" href="<?php echo $esc(myp_url(['fp'=>$feedPage-1])); ?>"><i class="bi bi-chevron-left"></i></a>
          <?php for ($fp=max(1,$feedPage-2);$fp<=min($feedPages,$feedPage+2);$fp++): ?>
            <a class="myp-pg <?php echo $fp===$feedPage?'active':''; ?>" href="<?php echo $esc(myp_url(['fp'=>$fp])); ?>"><?php echo $fp; ?></a>
          <?php endfor; ?>
          <a class="myp-pg <?php echo $feedPage>=$feedPages?'disabled':''; ?>" href="<?php echo $esc(myp_url(['fp'=>$feedPage+1])); ?>"><i class="bi bi-chevron-right"></i></a>
        </div>
      </div>
    </div>

    <!-- RIGHT: Payout Info -->
    <div class="myp-card">
      <div class="myp-card-head">
        <h2><i class="bi bi-credit-card-fill"></i>Payout Info</h2>
      </div>

      <!-- Payment Method -->
      <div class="myp-payout-row">
        <div class="myp-payout-ico"><i class="bi bi-bank"></i></div>
        <div>
          <div class="myp-payout-label">Payment Method</div>
          <div class="myp-payout-val">Owner Reviewed</div>
        </div>
        <a class="myp-payout-action" href="admin-pay.php">Change</a>
      </div>

      <!-- Account Details -->
      <div class="myp-payout-row">
        <div class="myp-payout-ico"><i class="bi bi-grid-3x3"></i></div>
        <div>
          <div class="myp-payout-label">Account Details</div>
          <div class="myp-payout-val">Not stored here</div>
        </div>
        <a class="myp-payout-action" href="admin-pay.php">View</a>
      </div>

      <!-- Next Payout / Available Balance -->
      <div class="myp-payout-row">
        <div class="myp-payout-ico"><i class="bi bi-calendar-event"></i></div>
        <div>
          <div class="myp-payout-label">
            <?php if ($c['status']==='paid'): ?>Paid<?php else: ?>Next Payout<?php endif; ?>
          </div>
          <div class="myp-payout-val">
            <?php if ($c['status']==='paid' && $c['paid_at']!==''): ?>
              <?php echo date('M d, Y', strtotime($c['paid_at'])); ?>
            <?php else: ?>
              <?php echo date('M d, Y', strtotime('first day of next month')); ?>
            <?php endif; ?>
          </div>
        </div>
        <div class="myp-payout-amount"><?php echo $esc($mpM($availableBalance > 0 ? $availableBalance : $estimated)); ?></div>
      </div>

      <!-- Request status notice -->
      <?php if (($PM['payoutRequest']['status']??'')==='pending'): ?>
        <div style="margin-top:12px;padding:10px 14px;border-radius:10px;background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.3);color:#fcd34d;font-size:.82rem">
          <i class="bi bi-clock"></i> Payout request of <?php echo $esc($mpM((float)$PM['payoutRequest']['amount'])); ?> is awaiting owner review.
        </div>
      <?php elseif (($PM['payoutRequest']['status']??'')==='rejected'): ?>
        <div style="margin-top:12px;padding:10px 14px;border-radius:10px;background:rgba(232,25,44,.08);border:1px solid rgba(232,25,44,.3);color:#ff6b7a;font-size:.82rem">
          <i class="bi bi-x-circle"></i> Your last payout request was declined. You can resubmit if eligible.
        </div>
      <?php elseif ($c['status']==='paid'): ?>
        <div style="margin-top:12px;padding:10px 14px;border-radius:10px;background:rgba(34,197,94,.08);border:1px solid rgba(34,197,94,.3);color:#4ade80;font-size:.82rem">
          <i class="bi bi-check-circle"></i> Paid by <?php echo $esc($c['paid_by']!==''?$c['paid_by']:'owner'); ?><?php echo $c['paid_at']!==''?' on '.date('M j, Y',strtotime($c['paid_at'])):''; ?>.
        </div>
      <?php endif; ?>
    </div>

  </div><!-- /myp-main -->

  <!-- MINIMUM PAYOUT NOTICE -->
  <div class="myp-notice">
    <i class="bi bi-info-circle-fill"></i>
    Minimum payout eligibility: <?php echo $esc(vs_pay_fmt_hours($minH)); ?> hours worked and <?php echo (int)$minA; ?> actions this month.
    You have <?php echo $esc(vs_pay_fmt_hours($c['hours'])); ?> hours and <?php echo (int)$c['actions']; ?> actions recorded.
  </div>

  <?php endif; // end !$vsIsOwnerView && $c ?>

  <!-- TEAM PAYMENTS (CEO/Manager/Owner) -->
  <?php if ($PM['canPay'] && $PM['team']): ?>
    <div class="myp-card" style="margin-top:16px">
      <div class="myp-card-head">
        <h2><i class="bi bi-people-fill"></i>Team Payments · <?php echo $esc($PM['monthLabel']); ?></h2>
      </div>
      <div style="overflow-x:auto">
        <table class="myp-table">
          <thead><tr><th>Admin</th><th>Hours</th><th>Rate</th><th>Bonus</th><th>Pay</th><th>Status</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($PM['team'] as $t): ?>
              <tr>
                <td><strong><?php echo $esc($t['name']); ?></strong><?php if ($t['title']!==''): ?><div style="font-size:.75rem;color:var(--myp-muted)"><?php echo $esc($t['title']); ?></div><?php endif; ?></td>
                <td><?php echo $esc(vs_pay_fmt_hours($t['hours'])); ?></td>
                <td><?php echo $esc($mpM($t['rate'])); ?></td>
                <td><?php echo $esc($mpM($t['bonus'])); ?></td>
                <td><strong><?php echo $esc($mpM($t['amount'])); ?></strong></td>
                <td><span class="myp-badge <?php echo $t['status']==='paid'?'ok':($t['status']==='pending'?'warn':'bad'); ?>"><?php echo $stMeta[$t['status']][0]; ?></span></td>
                <td>
                  <?php if ($t['status']==='pending' && $t['amount']>0): ?>
                    <form method="post" style="margin:0" onsubmit="return confirm('Mark <?php echo $esc($t['name']); ?> as paid <?php echo $esc($mpM($t['amount'])); ?>?')">
                      <input type="hidden" name="csrf"  value="<?php echo $esc($PM['csrf']); ?>">
                      <input type="hidden" name="do"    value="markpaid">
                      <input type="hidden" name="month" value="<?php echo $esc($PM['month']); ?>">
                      <input type="hidden" name="admin" value="<?php echo $esc($t['key']); ?>">
                      <button class="myp-payout-action" type="submit">Mark Paid</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <!-- PRINT PAYSLIP (hidden on screen) -->
  <?php if ($c): ?>
  <div id="mpSlip" class="myp-slip" aria-hidden="true">
    <h1>Payslip · <?php echo $esc($PM['monthLabel']); ?></h1>
    <div>VibeStream Admin Panel</div>
    <table>
      <thead><tr><th>Description</th><th class="r">Qty</th><th class="r">Rate</th><th class="r">Amount</th></tr></thead>
      <tbody>
        <tr><td>Hours worked</td><td class="r"><?php echo $esc(vs_pay_fmt_hours($c['hours']+$negAdj)); ?> hrs</td><td class="r"><?php echo $esc($mpM((float)$c['rate'])); ?></td><td class="r"><?php echo $esc($mpM($basePay)); ?></td></tr>
        <?php if ($deduct>0): ?><tr><td>Deductions</td><td class="r"><?php echo $esc(vs_pay_fmt_hours($negAdj)); ?> hrs</td><td class="r"><?php echo $esc($mpM((float)$c['rate'])); ?></td><td class="r">-<?php echo $esc($mpM($deduct)); ?></td></tr><?php endif; ?>
        <?php foreach ($PM['bonuses'] as $b): ?><tr><td>Task bonus: <?php echo $esc($b['reason']!==''?$b['reason']:'Task'); ?></td><td class="r"></td><td class="r"></td><td class="r"><?php echo $esc($mpM((float)$b['amount'])); ?></td></tr><?php endforeach; ?>
        <tr class="tot"><td colspan="3">Total</td><td class="r"><?php echo $esc($mpM($estimated)); ?></td></tr>
      </tbody>
    </table>
    <div>Generated on <?php echo date('M j, Y g:i A'); ?>.</div>
  </div>
  <?php endif; ?>

</main>

<footer class="admin-footer">
  <div class="container-fluid px-3 px-lg-4"><span>VibeStream Admin Panel</span></div>
</footer>
</div></div>

<script src="./assets/js/bootstrap.bundle.min.js"></script>
<script src="./assets/js/main.js"></script>
</body>
</html>