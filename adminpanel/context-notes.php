<?php
require_once __DIR__ . '/admin-bootstrap.php';
require_once __DIR__ . '/../context-notes-store.php';

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['admin_csrf'];
$adminName = trim((string)($_SESSION['AdminSession'] ?? 'Admin'));
$message = '';
$notesReady = true;
try {
    vs_context_notes_ensure($conn);
} catch (Throwable $error) {
    error_log('Community context notes schema failed: ' . $error->getMessage());
    $notesReady = false;
    $message = 'Community context notes are temporarily unavailable.';
}
if ($notesReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? null;
    $noteId = filter_var($_POST['note_id'] ?? null, FILTER_VALIDATE_INT);
    $action = $_POST['action'] ?? '';
    if (!is_string($token) || !hash_equals($csrf, $token)) {
        $message = 'Your session expired. Refresh and try again.';
    } elseif ($noteId === false || $noteId <= 0 || !in_array($action, ['approve', 'reject'], true)) {
        $message = 'Choose a valid moderation action.';
    } else {
        $status = $action === 'approve' ? 'approved' : 'rejected';
        $stmt = $conn->prepare(
            'UPDATE `video_context_notes`
             SET `status` = ?, `reviewed_by` = ?, `reviewed_at` = NOW()
             WHERE `id` = ? AND `status` = \'pending\''
        );
        $stmt->bind_param('ssi', $status, $adminName, $noteId);
        $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();
        $message = $changed === 1
            ? ($status === 'approved' ? 'Context note approved and published.' : 'Context note rejected.')
            : 'That note was already reviewed or could not be found.';
    }
}

$noteCounts = ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];
$noteStatuses = ['all', 'pending', 'approved', 'rejected'];
$noteFilter = (string)($_GET['status'] ?? 'all');
if (!in_array($noteFilter, $noteStatuses, true)) {
    $noteFilter = 'all';
}
$notePage = max(1, (int)($_GET['page'] ?? 1));
$notePageSize = 5;
$pageCount = 1;
$offset = 0;
$filteredNotesCount = 0;
$pendingNotes = [];
$selectedNote = null;
$requestedNoteId = (string)($_GET['id'] ?? '');
$selectedNoteId = ctype_digit($requestedNoteId) ? $requestedNoteId : '';
try {
    if ($notesReady) {
        $countResult = $conn->query(
            "SELECT COUNT(*) AS `total`,
                    COALESCE(SUM(`status` = 'pending'), 0) AS `pending`,
                    COALESCE(SUM(`status` = 'approved'), 0) AS `approved`,
                    COALESCE(SUM(`status` = 'rejected'), 0) AS `rejected`
             FROM `video_context_notes`"
        );
        $noteCounts = $countResult->fetch_assoc() ?: $noteCounts;
        $videoTitleSelect = 'NULL AS `content_title`';
        $videoColumns = $conn->query("SHOW COLUMNS FROM `videos`");
        if ($videoColumns) {
            $availableVideoColumns = [];
            while ($videoColumn = $videoColumns->fetch_assoc()) {
                $availableVideoColumns[strtolower((string)$videoColumn['Field'])] = true;
            }
            foreach (['title', 'video_title', 'name'] as $candidate) {
                if (isset($availableVideoColumns[$candidate])) {
                    $videoTitleSelect = 'v.`' . $candidate . '` AS `content_title`';
                    break;
                }
            }
        }
        if ($noteFilter === 'all') {
            $filteredNotesCount = (int)$conn->query('SELECT COUNT(*) FROM `video_context_notes`')->fetch_row()[0];
        } else {
            $countStmt = $conn->prepare('SELECT COUNT(*) FROM `video_context_notes` WHERE `status` = ?');
            $countStmt->bind_param('s', $noteFilter);
            $countStmt->execute();
            $filteredNotesCount = (int)$countStmt->get_result()->fetch_row()[0];
            $countStmt->close();
        }
        $pageCount = max(1, (int)ceil($filteredNotesCount / $notePageSize));
        $notePage = min($notePage, $pageCount);
        $offset = ($notePage - 1) * $notePageSize;
        $pageStart = max(1, min($notePage - 1, $pageCount - 2));
        $pageEnd = min($pageCount, $pageStart + 2);
        $query = "SELECT n.`id`, n.`video_id`, n.`content_type`, n.`author`, n.`note`, n.`source_url`, n.`created_at`,
                         n.`status`, n.`reviewed_by`, n.`reviewed_at`, {$videoTitleSelect}
                  FROM `video_context_notes` n
                  LEFT JOIN `videos` v ON v.`id` = n.`video_id`";
        if ($noteFilter === 'all') {
            $stmt = $conn->prepare($query . ' ORDER BY n.`created_at` DESC, n.`id` DESC LIMIT ?, ?');
            $stmt->bind_param('ii', $offset, $notePageSize);
        } else {
            $stmt = $conn->prepare($query . ' WHERE n.`status` = ? ORDER BY n.`created_at` DESC, n.`id` DESC LIMIT ?, ?');
            $stmt->bind_param('sii', $noteFilter, $offset, $notePageSize);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $pendingNotes = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($pendingNotes as $note) {
            if ($selectedNoteId !== '' && (string)$note['id'] === $selectedNoteId) {
                $selectedNote = $note;
                break;
            }
        }
        if ($selectedNote === null && $pendingNotes) {
            $selectedNote = $pendingNotes[0];
            $selectedNoteId = (string)$selectedNote['id'];
        }
    }
} catch (Throwable $error) {
    error_log('Context notes dashboard could not load: ' . $error->getMessage());
    $message = 'Context notes could not be loaded. Please try again later.';
}

require_once __DIR__ . '/header.php';
$e = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};
$safeHttpUrl = static function ($value): string {
    $url = trim((string)$value);
    return preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL)
        ? $url
        : '';
};
?>
<style>
  .context-notes-page{min-height:calc(100vh - 140px);color:#f5eff0}
  .context-notes-page .cn-shell{max-width:1500px;margin:0 auto}
  .cn-head{display:flex;align-items:center;gap:18px;margin-bottom:20px}
  .cn-head-icon{width:76px;height:76px;display:grid;place-items:center;flex:none;border:1px solid rgba(255,35,46,.45);border-radius:17px;background:linear-gradient(145deg,#8b111a,#29090c);color:#ff2934;font-size:2rem;box-shadow:0 0 26px rgba(255,20,35,.18)}
  .cn-head-copy{flex:1;min-width:200px}
  .cn-head h1{margin:0;color:#fff;font-size:clamp(1.7rem,3vw,2.4rem);font-weight:850;letter-spacing:-.03em}
  .cn-head h1 span{color:#ff2531}
  .cn-head p{margin:4px 0 0;color:#c5b7b9}
  .cn-action{display:inline-flex;align-items:center;gap:9px;padding:12px 18px;border:1px solid #ff1d2b;border-radius:10px;background:linear-gradient(135deg,#ff202d,#c10c17);color:#fff;text-decoration:none;font-weight:800;box-shadow:0 0 20px rgba(255,23,39,.2)}
  .cn-action:hover{color:#fff;filter:brightness(1.1)}
  .cn-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:15px;margin-bottom:18px}
  .cn-stat{display:flex;align-items:center;gap:15px;min-width:0;padding:14px 18px;border:1px solid rgba(255,35,46,.4);border-radius:13px;background:linear-gradient(145deg,#210b0d,#0d0809);box-shadow:0 10px 28px rgba(0,0,0,.24)}
  .cn-stat-icon{width:53px;height:53px;display:grid;place-items:center;flex:none;border-radius:50%;background:rgba(255,28,42,.13);color:#ff3540;font-size:1.55rem}
  .cn-stat-icon.green{background:rgba(10,185,111,.15);color:#17d889}
  .cn-stat small{display:block;color:#b9a9ac;font-size:.88rem}
  .cn-stat strong{display:block;color:#fff;font-size:1.55rem;line-height:1.2}
  .cn-alert{margin-bottom:16px;padding:12px 16px;border:1px solid rgba(255,47,58,.38);border-radius:10px;background:rgba(255,27,42,.09);color:#ffe8e9}
  .cn-alert.success{border-color:rgba(20,190,126,.4);background:rgba(12,150,95,.12)}
  .cn-layout{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(290px,.9fr);gap:16px;align-items:stretch}
  .cn-panel{min-width:0;overflow:hidden;border:1px solid rgba(255,35,46,.43);border-radius:15px;background:linear-gradient(145deg,#17090b,#0b0809);box-shadow:0 16px 38px rgba(0,0,0,.28)}
  .cn-panel-head{display:flex;align-items:center;gap:12px;min-height:56px;padding:10px 16px;border-bottom:1px solid rgba(255,35,46,.25)}
  .cn-panel-head h2{flex:1;margin:0;color:#fff;font-size:1.12rem;font-weight:800}
  .cn-panel-head h2 i{margin-right:8px;color:#ff2934}
  .cn-filter{display:flex;gap:7px;align-items:center}
  .cn-filter select{min-width:120px;padding:8px 30px 8px 10px;border:1px solid rgba(255,35,46,.42);border-radius:8px;background:#10090a;color:#fff}
  .cn-filter button{width:37px;height:37px;border:1px solid rgba(255,35,46,.42);border-radius:8px;background:#210b0e;color:#ff5962}
  .cn-note-list{display:flex;flex-direction:column}
  .cn-note-row{display:flex;align-items:center;gap:12px;min-width:0;padding:12px 14px;border-bottom:1px solid rgba(255,255,255,.07);color:inherit;text-decoration:none;transition:background .15s ease}
  .cn-note-row:hover,.cn-note-row.selected{background:linear-gradient(90deg,rgba(255,28,42,.25),rgba(166,12,22,.12));color:#fff}
  .cn-note-icon{width:42px;height:42px;display:grid;place-items:center;flex:none;border-radius:11px;background:rgba(255,35,46,.12);color:#ff4650;font-size:1.1rem}
  .cn-note-copy{flex:1;min-width:0}
  .cn-note-title{display:block;overflow:hidden;color:#f8f2f3;font-weight:800;text-overflow:ellipsis;white-space:nowrap}
  .cn-note-excerpt{display:block;overflow:hidden;margin-top:3px;color:#b9a9ac;font-size:.85rem;text-overflow:ellipsis;white-space:nowrap}
  .cn-note-date{flex:none;color:#b9a9ac;font-size:.82rem;white-space:nowrap}
  .cn-status{display:inline-flex;align-items:center;justify-content:center;flex:none;min-width:78px;padding:5px 10px;border-radius:999px;background:rgba(255,255,255,.08);color:#d5cdd0;font-size:.76rem;font-weight:800}
  .cn-status.pending{background:rgba(235,166,35,.16);color:#ffc24c}
  .cn-status.approved{background:rgba(16,177,106,.18);color:#21d487}
  .cn-status.rejected{background:rgba(255,55,65,.14);color:#ff7c84}
  .cn-list-foot{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:12px 15px;color:#b9a9ac;font-size:.85rem}
  .cn-pager{display:flex;gap:6px;align-items:center}
  .cn-pager a,.cn-pager span{min-width:32px;height:32px;display:grid;place-items:center;border:1px solid rgba(255,35,46,.28);border-radius:8px;color:#f5eff0;text-decoration:none}
  .cn-pager a:hover,.cn-pager .current{border-color:#ff2633;background:#ea1724;color:#fff}
  .cn-detail{padding:18px}
  .cn-detail h2{margin:0 0 12px;color:#fff;font-size:1.3rem;font-weight:850;overflow-wrap:anywhere}
  .cn-detail-badges{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:15px}
  .cn-detail-type{padding:5px 10px;border:1px solid rgba(255,35,46,.28);border-radius:999px;color:#ff747c;font-size:.78rem;font-weight:800}
  .cn-detail-note{margin:0;padding:14px 0;border-top:1px solid rgba(255,255,255,.12);border-bottom:1px solid rgba(255,255,255,.12);color:#e5dddf;line-height:1.65;overflow-wrap:anywhere}
  .cn-detail-meta{display:grid;gap:11px;margin:15px 0;color:#b9a9ac;font-size:.88rem}
  .cn-detail-meta div{display:flex;gap:10px;align-items:flex-start}
  .cn-detail-meta i{width:18px;color:#ff4650}
  .cn-detail-meta strong{color:#f6eff0;font-weight:700}
  .cn-detail-source{color:#ff5962;text-decoration:none;overflow-wrap:anywhere}
  .cn-detail-source:hover{text-decoration:underline}
  .cn-detail-actions{display:flex;gap:9px;margin-top:16px}
  .cn-detail-actions form{flex:1}
  .cn-detail-actions button{width:100%;padding:10px 12px;border:1px solid #ff2633;border-radius:9px;background:linear-gradient(135deg,#ee1e2b,#a90b14);color:#fff;font-weight:800}
  .cn-detail-actions button.reject{background:#16090b;color:#ff6670}
  .cn-reviewed{margin-top:15px;padding-top:12px;border-top:1px solid rgba(255,255,255,.1);color:#b9a9ac;font-size:.84rem}
  .cn-empty{padding:28px 18px;color:#b9a9ac;text-align:center}
  @media(max-width:900px){.cn-layout{grid-template-columns:minmax(0,1fr)}}
  @media(max-width:650px){.cn-head{align-items:flex-start;flex-wrap:wrap}.cn-head-icon{width:58px;height:58px;font-size:1.55rem}.cn-head-copy{min-width:calc(100% - 78px)}.cn-action{margin-left:76px}.cn-stats{grid-template-columns:minmax(0,1fr)}.cn-note-date{display:none}.cn-list-foot{align-items:flex-start;flex-direction:column}}
</style>
<main class="dashboard-content context-notes-page">
    <div class="container-fluid py-4 cn-shell">
        <header class="cn-head">
            <span class="cn-head-icon"><i class="bi bi-journal-text" aria-hidden="true"></i></span>
            <div class="cn-head-copy">
                <h1>Context <span>Notes</span></h1>
                <p>Review community context before it appears on videos and Shorts.</p>
            </div>
            <a class="cn-action" href="context-notes.php?status=pending"><i class="bi bi-inbox" aria-hidden="true"></i> Review Pending <span class="badge rounded-pill text-bg-light"><?= number_format((int)$noteCounts['pending']) ?></span></a>
        </header>

        <section class="cn-stats" aria-label="Context note summary">
            <article class="cn-stat"><span class="cn-stat-icon"><i class="bi bi-journal-richtext" aria-hidden="true"></i></span><div><small>Total Notes</small><strong><?= number_format((int)$noteCounts['total']) ?></strong></div></article>
            <article class="cn-stat"><span class="cn-stat-icon"><i class="bi bi-hourglass-split" aria-hidden="true"></i></span><div><small>Pending Review</small><strong><?= number_format((int)$noteCounts['pending']) ?></strong></div></article>
            <article class="cn-stat"><span class="cn-stat-icon green"><i class="bi bi-check-circle" aria-hidden="true"></i></span><div><small>Published</small><strong><?= number_format((int)$noteCounts['approved']) ?></strong></div></article>
        </section>

        <?php if ($message !== ''): ?>
            <div class="cn-alert <?= in_array($message, ['Context note approved and published.', 'Context note rejected.'], true) ? 'success' : '' ?>" role="status"><?= $e($message) ?></div>
        <?php endif; ?>

        <div class="cn-layout">
            <section class="cn-panel" aria-label="Context notes list">
                <div class="cn-panel-head">
                    <h2><i class="bi bi-list-ul" aria-hidden="true"></i><?= $noteFilter === 'all' ? 'All Notes' : ucfirst($noteFilter) . ' Notes' ?></h2>
                    <form class="cn-filter" method="get" action="context-notes.php">
                        <select name="status" aria-label="Filter notes by status">
                            <?php foreach ($noteStatuses as $statusOption): ?>
                                <?php $statusCount = $statusOption === 'all' ? (int)$noteCounts['total'] : (int)$noteCounts[$statusOption]; ?>
                                <option value="<?= $e($statusOption) ?>" <?= $noteFilter === $statusOption ? 'selected' : '' ?>><?= $statusOption === 'all' ? 'All statuses' : $e(ucfirst($statusOption)) ?> (<?= number_format($statusCount) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" name="page" value="1">
                        <button type="submit" aria-label="Apply status filter"><i class="bi bi-funnel" aria-hidden="true"></i></button>
                    </form>
                </div>
                <?php if (!$notesReady): ?>
                    <div class="cn-empty">Context notes are temporarily unavailable.</div>
                <?php elseif (!$pendingNotes): ?>
                    <div class="cn-empty">No notes match this status.</div>
                <?php else: ?>
                    <div class="cn-note-list">
                        <?php foreach ($pendingNotes as $note):
                            $rowStatus = (string)$note['status'];
                            $rowTitle = trim((string)($note['content_title'] ?? '')) ?: 'Context note';
                            $rowExcerpt = trim((string)$note['note']);
                            $rowExcerpt = mb_strlen($rowExcerpt, 'UTF-8') > 66 ? mb_substr($rowExcerpt, 0, 63, 'UTF-8') . '…' : $rowExcerpt;
                            $rowUrl = 'context-notes.php?' . http_build_query(['status' => $noteFilter, 'page' => $notePage, 'id' => $note['id']]);
                        ?>
                            <a class="cn-note-row <?= (string)$note['id'] === $selectedNoteId ? 'selected' : '' ?>" href="<?= $e($rowUrl) ?>" <?= (string)$note['id'] === $selectedNoteId ? 'aria-current="true"' : '' ?>>
                                <span class="cn-note-icon"><i class="bi <?= $rowStatus === 'approved' ? 'bi-check2-circle' : ($rowStatus === 'rejected' ? 'bi-x-circle' : 'bi-megaphone') ?>" aria-hidden="true"></i></span>
                                <span class="cn-note-copy"><span class="cn-note-title"><?= $e($rowTitle) ?></span><span class="cn-note-excerpt"><?= $e($rowExcerpt) ?></span></span>
                                <span class="cn-note-date"><?= $e(date('M j, Y', strtotime((string)$note['created_at']))) ?></span>
                                <span class="cn-status <?= $e($rowStatus) ?>"><?= $e(ucfirst($rowStatus)) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <footer class="cn-list-foot">
                        <span>Showing <?= number_format($offset + 1) ?>–<?= number_format($offset + count($pendingNotes)) ?> of <?= number_format($filteredNotesCount) ?> notes</span>
                        <nav class="cn-pager" aria-label="Notes pages">
                            <?php if ($notePage > 1): ?><a href="?<?= $e(http_build_query(['status' => $noteFilter, 'page' => $notePage - 1])) ?>" aria-label="Previous page"><i class="bi bi-chevron-left"></i></a><?php endif; ?>
                            <?php for ($pageLink = $pageStart; $pageLink <= $pageEnd; $pageLink++): ?>
                                <?php if ($pageLink === $notePage): ?><span class="current" aria-current="page"><?= $pageLink ?></span>
                                <?php else: ?><a href="?<?= $e(http_build_query(['status' => $noteFilter, 'page' => $pageLink])) ?>"><?= $pageLink ?></a><?php endif; ?>
                            <?php endfor; ?>
                            <?php if ($notePage < $pageCount): ?><a href="?<?= $e(http_build_query(['status' => $noteFilter, 'page' => $notePage + 1])) ?>" aria-label="Next page"><i class="bi bi-chevron-right"></i></a><?php endif; ?>
                        </nav>
                    </footer>
                <?php endif; ?>
            </section>

            <aside class="cn-panel" aria-label="Selected context note details">
                <?php if (!$selectedNote): ?>
                    <div class="cn-panel-head"><h2><i class="bi bi-journal-text" aria-hidden="true"></i>Note Details</h2></div>
                    <div class="cn-empty">Select a note to review its details.</div>
                <?php else: ?>
                    <?php
                    $selectedStatus = (string)$selectedNote['status'];
                    $selectedTitle = trim((string)($selectedNote['content_title'] ?? '')) ?: 'Content no longer available';
                    $sourceUrl = $safeHttpUrl($selectedNote['source_url'] ?? '');
                    ?>
                    <div class="cn-panel-head"><h2><i class="bi bi-journal-text" aria-hidden="true"></i>Note Details</h2></div>
                    <div class="cn-detail">
                        <h2><?= $e($selectedTitle) ?></h2>
                        <div class="cn-detail-badges">
                            <span class="cn-status <?= $e($selectedStatus) ?>"><?= $e(ucfirst($selectedStatus)) ?></span>
                            <span class="cn-detail-type"><?= $e(ucfirst((string)$selectedNote['content_type'])) ?> · #<?= $e($selectedNote['video_id']) ?></span>
                        </div>
                        <p class="cn-detail-note"><?= nl2br($e($selectedNote['note'])) ?></p>
                        <div class="cn-detail-meta">
                            <div><i class="bi bi-calendar3" aria-hidden="true"></i><span>Submitted<br><strong><?= $e(date('M j, Y \a\t g:i A', strtotime((string)$selectedNote['created_at']))) ?></strong></span></div>
                            <div><i class="bi bi-person" aria-hidden="true"></i><span>Submitted by<br><strong>@<?= $e($selectedNote['author']) ?></strong></span></div>
                            <?php if ($sourceUrl !== ''): ?><div><i class="bi bi-link-45deg" aria-hidden="true"></i><span>Source<br><a class="cn-detail-source" href="<?= $e($sourceUrl) ?>" target="_blank" rel="noopener noreferrer"><?= $e($sourceUrl) ?></a></span></div><?php endif; ?>
                        </div>
                        <?php if ($selectedStatus === 'pending'): ?>
                            <div class="cn-detail-actions">
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="note_id" value="<?= $e($selectedNote['id']) ?>">
                                    <input type="hidden" name="action" value="approve">
                                    <button type="submit"><i class="bi bi-check-lg" aria-hidden="true"></i> Approve &amp; Publish</button>
                                </form>
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="note_id" value="<?= $e($selectedNote['id']) ?>">
                                    <input type="hidden" name="action" value="reject">
                                    <button class="reject" type="submit"><i class="bi bi-x-lg" aria-hidden="true"></i> Reject</button>
                                </form>
                            </div>
                        <?php elseif (!empty($selectedNote['reviewed_at'])): ?>
                            <div class="cn-reviewed">Reviewed by <?= $e($selectedNote['reviewed_by'] ?: 'moderator') ?> · <?= $e(date('M j, Y g:i A', strtotime((string)$selectedNote['reviewed_at']))) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </aside>
        </div>
    </div>
</main>
