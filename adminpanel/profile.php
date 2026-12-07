<?php
require_once __DIR__ . '/admin-bootstrap.php';
require_once __DIR__ . '/ui_helpers.php'; 
require_once __DIR__ . '/../avatar.php';
require_once __DIR__ . '/owner-guard.php';
require_once __DIR__ . '/two-factor.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Every table/column that stores a user name (same list release-username.php uses).
 * The `users` table itself is skipped: its row is changed by the profile form.
 */
if (!function_exists('vs_profile_name_columns')) {
    function vs_profile_name_columns(PDO $pdo): array
    {
        $names = ['username', 'user_name', 'uploader', 'channel', 'channel_name', 'subscriber', 'subscriber_name',
                  'author', 'owner', 'commenter', 'posted_by', 'created_by'];
        $in = implode(',', array_map(static fn($c) => "'" . $c . "'", $names));
        $rows = $pdo->query(
            "SELECT c.TABLE_NAME, c.COLUMN_NAME
             FROM information_schema.COLUMNS c
             JOIN information_schema.TABLES t
               ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
             WHERE c.TABLE_SCHEMA = DATABASE()
               AND c.DATA_TYPE IN ('varchar','char','tinytext','text','mediumtext','longtext')
               AND c.COLUMN_NAME IN ($in)"
        )->fetchAll(PDO::FETCH_NUM);
        $out = [];
        foreach ($rows as [$t, $c]) {
            if (strcasecmp((string)$t, 'users') !== 0) {
                $out[] = [(string)$t, (string)$c];
            }
        }
        return $out;
    }
}

/** Returns '' when $new is a free, valid user name, otherwise a message to show. */
if (!function_exists('vs_profile_check_username')) {
    function vs_profile_check_username(PDO $pdo, string $new, string $old, string $unameCol, string $matchCol, $matchVal): string
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{3,30}$/', $new)) {
            return 'User name must be 3 to 30 characters: letters, numbers, dot, dash or underscore.';
        }
        if (stripos($new, 'deleted_') === 0) {
            return 'That user name is not allowed.';
        }
        if (strcasecmp($new, $old) === 0) {
            return ''; // only the letter case changes
        }
        $st = $pdo->prepare(
            'SELECT 1 FROM `users` WHERE LOWER(' . vs_q($unameCol) . ') = LOWER(?) AND ' . vs_q($matchCol) . ' <> ? LIMIT 1'
        );
        $st->execute([$new, $matchVal]);
        if ($st->fetchColumn()) {
            return 'That user name is already taken.';
        }
        // A deleted account may have left videos, comments... under this name.
        foreach (vs_profile_name_columns($pdo) as [$t, $c]) {
            try {
                $st = $pdo->prepare('SELECT 1 FROM ' . vs_q($t) . ' WHERE LOWER(' . vs_q($c) . ') = LOWER(?) LIMIT 1');
                $st->execute([$new]);
                if ($st->fetchColumn()) {
                    return 'That user name is still attached to old content. Ask the owner to free it first.';
                }
            } catch (Throwable $e) {
                // a column we cannot read cannot clash
            }
        }
        return '';
    }
}

/** Renames the user everywhere (videos, shorts, comments, subscriptions, ...). */
if (!function_exists('vs_profile_rename_everywhere')) {
    function vs_profile_rename_everywhere(PDO $pdo, string $old, string $new): void
    {
        foreach (vs_profile_name_columns($pdo) as [$t, $c]) {
            $st = $pdo->prepare('UPDATE ' . vs_q($t) . ' SET ' . vs_q($c) . ' = ? WHERE LOWER(' . vs_q($c) . ') = LOWER(?)');
            $st->execute([$new, $old]);
        }
    }
}

/** True when $given matches the password currently stored for this account. */
if (!function_exists('vs_profile_current_password_ok')) {
    function vs_profile_current_password_ok(PDO $pdo, string $passCol, string $matchCol, $matchVal, string $given): bool
    {
        if ($given === '') {
            return false;
        }
        try {
            $st = $pdo->prepare('SELECT ' . vs_q($passCol) . ' FROM `users` WHERE ' . vs_q($matchCol) . ' = ? LIMIT 1');
            $st->execute([$matchVal]);
            $stored = (string)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
        if ($stored === '') {
            return false;
        }
        foreach (array_unique([$given, trim($given)]) as $try) {
            if (password_verify($try, $stored)) {
                return true;
            }
            // old accounts that were saved before password_hash was used
            if (hash_equals($stored, $try)) {
                return true;
            }
            if (strlen($stored) === 32 && hash_equals(strtolower($stored), md5($try))) {
                return true;
            }
            if (strlen($stored) === 40 && hash_equals(strtolower($stored), sha1($try))) {
                return true;
            }
        }
        return false;
    }
}

/** Makes sure a column exists on `users` (adds it when missing). */
if (!function_exists('vs_profile_ensure_col')) {
    function vs_profile_ensure_col(PDO $pdo, string $col, string $ddl): bool
    {
        try {
            $q = $pdo->query('SHOW COLUMNS FROM `users` LIKE ' . $pdo->quote($col));
            if ($q && $q->fetch()) {
                return true;
            }
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `' . $col . '` ' . $ddl);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

/** "Chrome on Windows" from a browser user-agent string. */
if (!function_exists('vs_profile_ua_label')) {
    function vs_profile_ua_label(string $ua): string
    {
        if ($ua === '') {
            return '';
        }
        $browser = 'Browser';
        foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'] as $needle => $label) {
            if (stripos($ua, $needle) !== false) {
                $browser = $label;
                break;
            }
        }
        $os = '';
        foreach (['Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Mac OS' => 'Mac', 'Linux' => 'Linux'] as $needle => $label) {
            if (stripos($ua, $needle) !== false) {
                $os = $label;
                break;
            }
        }
        return $os !== '' ? $browser . ' on ' . $os : $browser;
    }
}

/** Table that holds email-change requests waiting for the owner (created when first needed). */
if (!function_exists('vs_profile_email_requests_table')) {
    function vs_profile_email_requests_table(PDO $pdo): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `email_change_requests` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `ref_col` VARCHAR(64) NOT NULL,
                    `ref_val` VARCHAR(190) NOT NULL,
                    `username` VARCHAR(190) NOT NULL DEFAULT '',
                    `old_email` VARCHAR(190) NOT NULL DEFAULT '',
                    `new_email` VARCHAR(190) NOT NULL,
                    `status` VARCHAR(12) NOT NULL DEFAULT 'pending',
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `decided_at` DATETIME NULL DEFAULT NULL,
                    `decided_by` VARCHAR(190) NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `status_idx` (`status`),
                    KEY `ref_idx` (`ref_col`, `ref_val`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
            $ok = true;
        } catch (Throwable $e) {
            $ok = false;
        }
        return $ok;
    }
}

$successMsg = '';
$errorMsg   = '';


$nameCol    = $nameCol    ?? null;
$unameCol   = $unameCol   ?? null;
$matchCol   = $matchCol   ?? null;
$matchVal   = $matchVal   ?? null;
$avatarCol  = $avatarCol  ?? null;
$emailCol   = null;
$passCol    = null;
$phoneCol   = null;
$bioCol     = null;

if (isset($pdo) && $pdo instanceof PDO) {
    if (!isset($uCols) || !$uCols) {
        $uCols = vs_cols($pdo, 'users');
    }

    if ($uCols) {
        $emailCol = vs_pick($uCols, ['email', 'email_address']);
        $passCol  = vs_pick($uCols, ['password', 'pass', 'passwd']);
        $phoneCol = vs_pick($uCols, ['phone', 'phone_number', 'mobile', 'mobile_number', 'contact_number']);
        $bioCol   = vs_pick($uCols, ['about', 'about_me', 'bio']);

        // Phone number and About Me need a column each: add them once if the table has none yet.
        if (!$phoneCol) {
            try {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `phone` VARCHAR(30) NULL DEFAULT NULL");
                $phoneCol = 'phone';
            } catch (Throwable $e) {
                // no permission to change the table: the field stays disabled
            }
        }
        if (!$bioCol) {
            try {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `about` VARCHAR(300) NULL DEFAULT NULL");
                $bioCol = 'about';
            } catch (Throwable $e) {
                // no permission to change the table: the field stays disabled
            }
        }

        if (!$nameCol)   $nameCol   = vs_pick($uCols, ['name', 'full_name', 'fullname', 'display_name']);
        if (!$unameCol)  $unameCol  = vs_pick($uCols, ['username', 'user_name', 'login', 'uname']);
        if (!$avatarCol) $avatarCol = vs_pick($uCols, ['avatar', 'profile_image', 'photo', 'image']);

        if (!$matchCol) {
            $idCol = vs_pick($uCols, ['id', 'user_id']);
            if ($idCol && !empty($_SESSION['AdminID'])) {
                $matchCol = $idCol;
                $matchVal = $_SESSION['AdminID'];
            } elseif ($unameCol && !empty($_SESSION['AdminSession'])) {
                $matchCol = $unameCol;
                $matchVal = $_SESSION['AdminSession'];
            } elseif ($nameCol && !empty($_SESSION['AdminSession'])) {
                $matchCol = $nameCol;
                $matchVal = $_SESSION['AdminSession'];
            }
        }
    }
}

// The main site stores avatars per username, so use the real username here
// (not the display name) to keep the admin panel, messages and main site in sync.
$avatarUser = trim((string)($_SESSION['username'] ?? ''));
if ($avatarUser === '' && isset($pdo) && $pdo instanceof PDO && $unameCol && $matchCol) {
    try {
        $unStmt = $pdo->prepare("SELECT `$unameCol` FROM `users` WHERE `$matchCol` = :val LIMIT 1");
        $unStmt->execute([':val' => $matchVal]);
        $avatarUser = trim((string)$unStmt->fetchColumn());
    } catch (Throwable $e) {
    }
}
if ($avatarUser === '') {
    $avatarUser = trim((string)($_SESSION['AdminSession'] ?? ''));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_avatar') {
    header('Content-Type: application/json');

    if ($avatarUser === '') {
        echo json_encode(['ok' => false, 'error' => 'Avatar upload is not available right now. Your account name could not be found.']);
        exit;
    }

    $saveError = avatar_save($avatarUser, $_FILES['avatar'] ?? null);
    if ($saveError !== '') {
        echo json_encode(['ok' => false, 'error' => $saveError]);
        exit;
    }

    if (isset($pdo) && $pdo instanceof PDO && $matchCol && $avatarCol) {
        try {
            $upd = $pdo->prepare("UPDATE `users` SET `$avatarCol` = :avatar WHERE `$matchCol` = :val");
            $upd->execute([':avatar' => 'uploads/avatars/' . basename(avatar_path($avatarUser)), ':val' => $matchVal]);
        } catch (Throwable $e) {
            // the picture itself is saved; the database copy is optional
        }
    }
    echo json_encode(['ok' => true, 'path' => avatar_url($avatarUser)]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'check_username') {
    header('Content-Type: application/json');
    $candidate = trim((string)($_POST['username'] ?? ''));
    if (!isset($pdo) || !($pdo instanceof PDO) || !$unameCol || !$matchCol || $avatarUser === '') {
        echo json_encode(['ok' => false, 'message' => 'Could not check right now.']);
        exit;
    }
    $problem = vs_profile_check_username($pdo, $candidate, $avatarUser, $unameCol, $matchCol, $matchVal);
    echo json_encode(['ok' => $problem === '', 'same' => strcasecmp($candidate, $avatarUser) === 0, 'message' => $problem]);
    exit;
}

// ---- Security actions: two-factor sign-in and "sign out other devices"
if (empty($_SESSION['vp_csrf'])) {
    $_SESSION['vp_csrf'] = bin2hex(random_bytes(16));
}
$csrf      = $_SESSION['vp_csrf'];
$secAction = ($_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['action'] ?? '') : '';
if (in_array($secAction, ['signout_others', 'totp_start', 'totp_confirm', 'totp_cancel', 'totp_disable', 'email_cancel', 'email_approve', 'email_deny'], true)) {
    if (!isset($pdo) || !($pdo instanceof PDO) || !$matchCol) {
        $errorMsg = 'This is not available right now.';
    } elseif (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $errorMsg = 'This page expired. Reload it and try again.';
    } elseif ($secAction === 'signout_others') {
        if (!vs_profile_ensure_col($pdo, 'session_reset_at', 'BIGINT NULL DEFAULT NULL')) {
            $errorMsg = 'Could not prepare the sign-out. Please try again.';
        } else {
            try {
                $now = time();
                $pdo->prepare("UPDATE `users` SET `session_reset_at` = :t WHERE `$matchCol` = :val")->execute([':t' => $now, ':val' => $matchVal]);
                $_SESSION['vs_login_at'] = $now; // this device stays signed in
                $successMsg = 'Your other devices will be signed out the next time they open the admin panel.';
            } catch (Throwable $e) {
                $errorMsg = 'Could not sign out other devices. Please try again.';
            }
        }
    } elseif ($secAction === 'totp_cancel') {
        unset($_SESSION['vp_totp_pending']);
    } elseif ($secAction === 'totp_start') {
        if (!vs_profile_ensure_col($pdo, 'totp_secret', 'VARCHAR(64) NULL DEFAULT NULL')
            || !vs_profile_ensure_col($pdo, 'totp_enabled', 'TINYINT(1) NOT NULL DEFAULT 0')) {
            $errorMsg = 'Two-factor sign-in could not be prepared (the users table cannot be changed).';
        } else {
            $_SESSION['vp_totp_pending'] = vs_totp_secret();
        }
    } elseif ($secAction === 'totp_confirm') {
        $pending = (string)($_SESSION['vp_totp_pending'] ?? '');
        if ($pending === '') {
            $errorMsg = 'Start the set-up again.';
        } elseif (!vs_totp_verify($pending, (string)($_POST['code'] ?? ''))) {
            $errorMsg = 'That code is not correct. Check the code in your app (and the time on your phone) and try again.';
        } else {
            try {
                $pdo->prepare("UPDATE `users` SET `totp_secret` = :s, `totp_enabled` = 1 WHERE `$matchCol` = :val")->execute([':s' => $pending, ':val' => $matchVal]);
                unset($_SESSION['vp_totp_pending']);
                $successMsg = 'Two-factor sign-in is now on.';
            } catch (Throwable $e) {
                $errorMsg = 'Could not turn on two-factor sign-in. Please try again.';
            }
        }
    } elseif ($secAction === 'email_cancel') {
        if (vs_profile_email_requests_table($pdo)) {
            try {
                $pdo->prepare("UPDATE `email_change_requests` SET `status` = 'cancelled', `decided_at` = NOW() WHERE `ref_col` = :c AND `ref_val` = :v AND `status` = 'pending'")
                    ->execute([':c' => $matchCol, ':v' => (string)$matchVal]);
                $successMsg = 'Your email change request was cancelled.';
            } catch (Throwable $e) {
                $errorMsg = 'Could not cancel the request. Please try again.';
            }
        }
    } elseif ($secAction === 'email_approve' || $secAction === 'email_deny') {
        $reqId = (int)($_POST['request_id'] ?? 0);
        if (!function_exists('vs_is_owner') || !vs_is_owner($pdo)) {
            $errorMsg = 'Only the owner can approve or deny email changes.';
        } elseif ($reqId <= 0 || !vs_profile_email_requests_table($pdo)) {
            $errorMsg = 'That request was not found.';
        } else {
            try {
                $st = $pdo->prepare("SELECT * FROM `email_change_requests` WHERE `id` = :id AND `status` = 'pending' LIMIT 1");
                $st->execute([':id' => $reqId]);
                $req = $st->fetch(PDO::FETCH_ASSOC);
                if (!$req) {
                    $errorMsg = 'That request was already handled.';
                } elseif ($secAction === 'email_deny') {
                    $pdo->prepare("UPDATE `email_change_requests` SET `status` = 'denied', `decided_at` = NOW(), `decided_by` = :by WHERE `id` = :id")
                        ->execute([':by' => $avatarUser, ':id' => $reqId]);
                    $successMsg = 'Email change denied.';
                } else {
                    $targetCol = $uCols ? vs_pick($uCols, [(string)$req['ref_col']]) : null;
                    $newMail   = (string)$req['new_email'];
                    if (!$targetCol || !$emailCol) {
                        $errorMsg = 'The account for this request could not be found.';
                    } elseif (!filter_var($newMail, FILTER_VALIDATE_EMAIL) || strtolower($newMail) === strtolower(VS_OWNER_EMAIL)) {
                        $errorMsg = 'That email address can no longer be used.';
                    } else {
                        $dup = $pdo->prepare('SELECT 1 FROM `users` WHERE LOWER(TRIM(' . vs_q($emailCol) . ')) = ? AND ' . vs_q($targetCol) . ' <> ? LIMIT 1');
                        $dup->execute([strtolower($newMail), (string)$req['ref_val']]);
                        if ($dup->fetchColumn()) {
                            $errorMsg = 'That email is now used by another account.';
                        } else {
                            $pdo->beginTransaction();
                            $up = $pdo->prepare('UPDATE `users` SET ' . vs_q($emailCol) . ' = ? WHERE ' . vs_q($targetCol) . ' = ?');
                            $up->execute([$newMail, (string)$req['ref_val']]);
                            if ($up->rowCount() < 1) {
                                $pdo->rollBack();
                                $errorMsg = 'The account for this request could not be found.';
                            } else {
                                $pdo->prepare("UPDATE `email_change_requests` SET `status` = 'approved', `decided_at` = NOW(), `decided_by` = :by WHERE `id` = :id")
                                    ->execute([':by' => $avatarUser, ':id' => $reqId]);
                                $pdo->commit();
                                $successMsg = 'Email change approved. ' . ($req['username'] !== '' ? $req['username'] . ' now uses ' : 'The new address is ') . $newMail . '.';
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errorMsg = 'Could not finish that. Please try again.';
            }
        }
    } else { // totp_disable
        $secret = '';
        try {
            $st = $pdo->prepare("SELECT `totp_secret` FROM `users` WHERE `$matchCol` = :val LIMIT 1");
            $st->execute([':val' => $matchVal]);
            $secret = (string)$st->fetchColumn();
        } catch (Throwable $e) {
        }
        if (!$passCol || !vs_profile_current_password_ok($pdo, $passCol, $matchCol, $matchVal, (string)($_POST['current_password'] ?? ''))) {
            $errorMsg = 'Your current password is not correct.';
        } elseif ($secret === '' || !vs_totp_verify($secret, (string)($_POST['code'] ?? ''))) {
            $errorMsg = 'That code is not correct.';
        } else {
            try {
                $pdo->prepare("UPDATE `users` SET `totp_secret` = NULL, `totp_enabled` = 0 WHERE `$matchCol` = :val")->execute([':val' => $matchVal]);
                $successMsg = 'Two-factor sign-in is now off.';
            } catch (Throwable $e) {
                $errorMsg = 'Could not turn off two-factor sign-in. Please try again.';
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['action']) && isset($pdo) && $pdo instanceof PDO && $matchCol) {
    // "Update Password" only changes the password; "Save Changes" saves everything.
    $mode     = (($_POST['mode'] ?? 'profile') === 'password') ? 'password' : 'profile';

    $newName  = trim($_POST['name'] ?? '');
    $newEmail = trim($_POST['email'] ?? '');
    $newPass  = trim($_POST['password'] ?? '');
    $newUser  = trim($_POST['username'] ?? '');

    if ($mode === 'password') {
        $newName = $newEmail = $newUser = '';
    }

    $setParts = [];
    $params   = [':val' => $matchVal];

    // Check everything first: if anything is wrong, nothing is saved.
    $blocked  = false;
    $renameTo = null;

    $confirmPass = trim((string)($_POST['confirm_password'] ?? ''));
    $currentPass = (string)($_POST['current_password'] ?? '');
    if ($newPass !== '' || $confirmPass !== '') {
        if (!$passCol) {
            $errorMsg = 'Passwords cannot be changed on this account.';
            $blocked  = true;
        } elseif ($currentPass === '') {
            $errorMsg = 'Enter your current password to set a new one.';
            $blocked  = true;
        } elseif ($newPass !== $confirmPass) {
            $errorMsg = 'The two passwords do not match.';
            $blocked  = true;
        } elseif (strlen($newPass) < 8 || strlen($newPass) > 72) {
            $errorMsg = 'The new password must be 8 to 72 characters.';
            $blocked  = true;
        } elseif (!preg_match('/[A-Z]/', $newPass) || !preg_match('/[0-9]/', $newPass)) {
            $errorMsg = 'The new password needs at least one uppercase letter and one number.';
            $blocked  = true;
        } elseif (!vs_profile_current_password_ok($pdo, $passCol, $matchCol, $matchVal, $currentPass)) {
            $errorMsg = 'Your current password is not correct.';
            $blocked  = true;
        }
    }

    if (!$blocked && $unameCol && $newUser !== '' && $avatarUser !== '' && $newUser !== $avatarUser) {
        $problem = vs_profile_check_username($pdo, $newUser, $avatarUser, $unameCol, $matchCol, $matchVal);
        if ($problem !== '') {
            $errorMsg = $problem;
            $blocked  = true;
        } else {
            $renameTo = $newUser;
            $setParts[] = "`$unameCol` = :uname";
            $params[':uname'] = $renameTo;
        }
    }

    $curMail      = '';
    $emailChanged = false;
    $isOwnerNow   = false;
    $emailRequest = null;
    if (!$blocked && $emailCol && $newEmail !== '') {
        try {
            $st = $pdo->prepare("SELECT `$emailCol` FROM `users` WHERE `$matchCol` = :val LIMIT 1");
            $st->execute([':val' => $matchVal]);
            $curMail = trim((string)$st->fetchColumn());
        } catch (Throwable $e) {
        }
        $emailChanged = strcasecmp($curMail, $newEmail) !== 0;
        if ($emailChanged && $passCol) {
            if ($currentPass === '') {
                $errorMsg = 'Enter your current password to change your email.';
                $blocked  = true;
            } elseif (!vs_profile_current_password_ok($pdo, $passCol, $matchCol, $matchVal, $currentPass)) {
                $errorMsg = 'Your current password is not correct.';
                $blocked  = true;
            }
        }
    }

    if (!$blocked && $emailCol && $newEmail !== '') {
        $ownerMail  = strtolower(VS_OWNER_EMAIL);
        $isOwnerNow = vs_is_owner($pdo);
        $emailLower = strtolower($newEmail);
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            $errorMsg = 'That email address is not valid.';
            $blocked  = true;
        } elseif ($isOwnerNow && $emailLower !== $ownerMail) {
            $errorMsg = 'The owner email cannot be changed.';
            $blocked  = true;
        } elseif (!$isOwnerNow && $emailLower === $ownerMail) {
            $errorMsg = 'That email belongs to the owner.';
            $blocked  = true;
        } else {
            try {
                $st = $pdo->prepare(
                    'SELECT 1 FROM `users` WHERE LOWER(TRIM(' . vs_q($emailCol) . ')) = ? AND ' . vs_q($matchCol) . ' <> ? LIMIT 1'
                );
                $st->execute([$emailLower, $matchVal]);
                if ($st->fetchColumn()) {
                    $errorMsg = 'That email is already used by another account.';
                    $blocked  = true;
                }
            } catch (Throwable $e) {
                // the database lock still protects the owner email
            }
        }
    }

    // Phone number and About Me (only when the users table has those columns)
    $newPhone = null;
    $newAbout = null;
    if (!$blocked && $mode === 'profile') {
        if ($phoneCol && isset($_POST['phone'])) {
            $newPhone = trim((string)$_POST['phone']);
            if (!preg_match('/^[0-9+()\-\s.]{0,30}$/', $newPhone)) {
                $errorMsg = 'The phone number can only contain digits, spaces and + ( ) - .';
                $blocked  = true;
            }
        }
        if ($bioCol && isset($_POST['about'])) {
            $newAbout = mb_substr(trim((string)$_POST['about']), 0, 300);
        }
    }

    if ($nameCol && $newName !== '') {
        $setParts[] = "`$nameCol` = :name";
        $params[':name'] = $newName;
    }
    if ($emailCol && $newEmail !== '') {
        if (!$blocked && $emailChanged && !$isOwnerNow) {
            $emailRequest = $newEmail; // the owner has to approve this one
        } else {
            $setParts[] = "`$emailCol` = :email";
            $params[':email'] = $newEmail;
        }
    }
    if ($passCol && $newPass !== '') {
        $setParts[] = "`$passCol` = :password";
        $params[':password'] = password_hash($newPass, PASSWORD_DEFAULT);
    }
    if ($newPhone !== null) {
        $setParts[] = "`$phoneCol` = :phone";
        $params[':phone'] = $newPhone;
    }
    if ($newAbout !== null) {
        $setParts[] = "`$bioCol` = :about";
        $params[':about'] = $newAbout;
    }


    $avatarSaved = false;
    if (!$blocked && $mode === 'profile' && !empty($_FILES['avatar']['name']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
        $saveError = $avatarUser !== '' ? avatar_save($avatarUser, $_FILES['avatar']) : 'Your account name could not be found.';
        if ($saveError === '') {
            $avatarSaved = true;
            if ($avatarCol) {
                $setParts[] = "`$avatarCol` = :avatar";
                $params[':avatar'] = 'uploads/avatars/' . basename(avatar_path($avatarUser));
            }
            $adminAvatarPath = avatar_url($avatarUser);
        } else {
            $errorMsg = $saveError;
        }
    }

    $requestSent = false;
    if (!$blocked && $emailRequest !== null) {
        try {
            if (!vs_profile_email_requests_table($pdo)) {
                throw new RuntimeException('no request table');
            }
            $refVal = ($renameTo !== null && $matchCol === $unameCol) ? $renameTo : $matchVal;
            $pdo->prepare("UPDATE `email_change_requests` SET `status` = 'cancelled', `decided_at` = NOW() WHERE `ref_col` = :c AND `ref_val` = :v AND `status` = 'pending'")
                ->execute([':c' => $matchCol, ':v' => (string)$refVal]);
            $pdo->prepare("INSERT INTO `email_change_requests` (`ref_col`, `ref_val`, `username`, `old_email`, `new_email`) VALUES (:c, :v, :u, :o, :n)")
                ->execute([':c' => $matchCol, ':v' => (string)$refVal, ':u' => $avatarUser, ':o' => $curMail, ':n' => $emailRequest]);
            $requestSent = true;
        } catch (Throwable $e) {
            $errorMsg = 'Could not send your new email to the owner. Please try again.';
            $blocked  = true;
        }
    }

    if ($blocked) {
        // $errorMsg already says why; nothing was changed.
    } elseif (!empty($setParts)) {
        try {
            $sql = "UPDATE `users` SET " . implode(', ', $setParts) . " WHERE `$matchCol` = :val";
            $pdo->beginTransaction();
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($renameTo !== null) {
                vs_profile_rename_everywhere($pdo, $avatarUser, $renameTo);
            }
            $pdo->commit();

            if ($nameCol && $newName !== '') {
                $adminDisplayName = $newName;
                $_SESSION['AdminSession'] = $newName;
            }

            $successMsg = ($mode === 'password') ? 'Password updated successfully.' : 'Profile updated successfully.';

            if ($renameTo !== null) {
                // Move the profile picture to the new name and keep the session in sync.
                $oldKey = md5(mb_strtolower($avatarUser));
                $newKey = md5(mb_strtolower($renameTo));
                $movedFile = '';
                if ($oldKey !== $newKey) {
                    foreach (['jpg', 'png', 'webp', 'gif'] as $ext) {
                        $from = __DIR__ . '/../uploads/avatars/' . $oldKey . '.' . $ext;
                        $to   = __DIR__ . '/../uploads/avatars/' . $newKey . '.' . $ext;
                        if (is_file($from) && @rename($from, $to)) {
                            $movedFile = $newKey . '.' . $ext;
                        }
                    }
                }

                $newMatchVal = ($matchCol === $unameCol) ? $renameTo : $matchVal;
                if ($avatarCol && $movedFile !== '') {
                    try {
                        $up = $pdo->prepare("UPDATE `users` SET `$avatarCol` = :avatar WHERE `$matchCol` = :val");
                        $up->execute([':avatar' => 'uploads/avatars/' . $movedFile, ':val' => $newMatchVal]);
                    } catch (Throwable $e) {
                        // the picture file is moved; the database copy is optional
                    }
                }

                $matchVal = $newMatchVal;
                $_SESSION['username'] = $renameTo;
                if ($matchCol === $unameCol || strcasecmp((string)($_SESSION['AdminSession'] ?? ''), $avatarUser) === 0) {
                    $_SESSION['AdminSession'] = $renameTo;
                }
                $avatarUser = $renameTo;
                $adminAvatarPath = avatar_url($avatarUser);
                $successMsg = 'Profile updated successfully. Your user name is now "' . $renameTo . '".';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMsg = 'Could not update profile. Please try again.';
        }
    } elseif ($avatarSaved) {
        $successMsg = 'Profile updated successfully.';
    } elseif ($requestSent) {
        // the message is added below
    } elseif ($errorMsg === '') {
        $errorMsg = ($mode === 'password') ? 'Enter your current password and a new password.' : 'No changes submitted.';
    }
    if ($requestSent) {
        $successMsg = trim($successMsg . ' Your new email was sent to the owner. It changes once the owner allows it.');
    }
}

$currentEmail = '';
if (isset($pdo) && $pdo instanceof PDO && $matchCol && $emailCol) {
    try {
        $stmt = $pdo->prepare("SELECT `$emailCol` FROM `users` WHERE `$matchCol` = :val LIMIT 1");
        $stmt->execute([':val' => $matchVal]);
        $currentEmail = $stmt->fetchColumn() ?: '';
    } catch (Throwable $e) {
      
    }
}


// Account info (best effort: shows a dash when the column does not exist)
$acct = ['id' => '', 'role' => '', 'joined' => '', 'last' => '', 'phone' => '', 'about' => ''];
$statusLabel = 'Active';
$statusOk    = true;
$twoFaOn     = false;
$signIns     = [];
if (isset($pdo) && $pdo instanceof PDO && $matchCol && !empty($uCols)) {
    try {
        $st = $pdo->prepare("SELECT * FROM `users` WHERE `$matchCol` = :val LIMIT 1");
        $st->execute([':val' => $matchVal]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $pickCol = static function (array $names) use ($uCols) { return vs_pick($uCols, $names); };
        $idC = $pickCol(['id', 'user_id']);
        $roleC = $pickCol(['role', 'user_role', 'usertype', 'user_type', 'account_type']);
        $joinC = $pickCol(['created_at', 'joined_at', 'registered_at', 'date_joined', 'created_on', 'reg_date']);
        $lastC = $pickCol(['last_login', 'last_active', 'last_seen']);
        $statC = $pickCol(['status', 'account_status', 'is_active', 'active']);
        $twoFaOn = !empty($row['totp_enabled']);
        $acct['id'] = $idC && isset($row[$idC]) ? '#' . $row[$idC] : '';
        $acct['role'] = $roleC && isset($row[$roleC]) ? ucfirst(strtolower((string)$row[$roleC])) : '';
        $acct['joined'] = $joinC && !empty($row[$joinC]) ? date('M d, Y', strtotime((string)$row[$joinC])) : '';
        $acct['last'] = $lastC && !empty($row[$lastC]) ? date('M j, Y H:i', strtotime((string)$row[$lastC])) : '';
        $acct['phone'] = $phoneCol && isset($row[$phoneCol]) ? (string)$row[$phoneCol] : '';
        $acct['about'] = $bioCol && isset($row[$bioCol]) ? (string)$row[$bioCol] : '';
        if ($statC && isset($row[$statC]) && $row[$statC] !== '') {
            $sv = strtolower(trim((string)$row[$statC]));
            if (in_array($sv, ['0', 'no', 'inactive', 'disabled', 'banned', 'suspended', 'blocked'], true)) {
                $statusLabel = ($sv === '0' || $sv === 'no') ? 'Inactive' : ucfirst($sv);
                $statusOk    = false;
            } else {
                $statusLabel = ($sv === '1' || $sv === 'yes') ? 'Active' : ucfirst($sv);
            }
        }
        if (function_exists('vs_is_owner') && vs_is_owner($pdo)) {
            $acct['role'] = 'Owner';
        }
        if ($acct['last'] === '' && $avatarUser !== '') {
            // fall back to the sign-in log from the account-safety feature, if it is installed
            try {
                $ls = $pdo->prepare('SELECT created_at FROM login_activity WHERE username = :u AND success = 1 ORDER BY id DESC LIMIT 1');
                $ls->execute([':u' => $avatarUser]);
                $lt = $ls->fetchColumn();
                if ($lt) {
                    $acct['last'] = date('M j, Y H:i', strtotime((string)$lt));
                }
            } catch (Throwable $e) {
                // no sign-in log table: leave it empty
            }
        }
    } catch (Throwable $e) {
        // leave the fields with dashes
    }
}

if (isset($pdo) && $pdo instanceof PDO && $avatarUser !== '') {
    try {
        $q = $pdo->prepare('SELECT * FROM login_activity WHERE username = :u ORDER BY id DESC LIMIT 6');
        $q->execute([':u' => $avatarUser]);
        $signIns = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        // no sign-in log table: the list stays empty
    }
}
$pendingSecret = $twoFaOn ? '' : (string)($_SESSION['vp_totp_pending'] ?? '');

$isOwnerView   = isset($pdo) && $pdo instanceof PDO && function_exists('vs_is_owner') && vs_is_owner($pdo);
$myEmailReq    = null;
$emailRequests = [];
if (isset($pdo) && $pdo instanceof PDO && $matchCol && vs_profile_email_requests_table($pdo)) {
    try {
        $q = $pdo->prepare("SELECT * FROM `email_change_requests` WHERE `ref_col` = :c AND `ref_val` = :v AND (`status` = 'pending' OR (`status` = 'denied' AND `decided_at` > (NOW() - INTERVAL 7 DAY))) ORDER BY `id` DESC LIMIT 1");
        $q->execute([':c' => $matchCol, ':v' => (string)$matchVal]);
        $myEmailReq = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($isOwnerView) {
            $emailRequests = $pdo->query("SELECT * FROM `email_change_requests` WHERE `status` = 'pending' ORDER BY `id` DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
    } catch (Throwable $e) {
        // no request table: nothing to show
    }
}

require_once __DIR__ . '/header.php';

$h = static function ($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
};
?>

<style>
  /* ---------- VibeStream "My Profile" (red neon) ---------- */
  .vp{--vp-red:#ff1f1f;--vp-red-d:#c40000;--vp-line:rgba(255,40,40,.5);--vp-line-soft:rgba(255,40,40,.28);--vp-field:rgba(255,255,255,.035);--vp-text:#f4eeee;--vp-dim:rgba(244,238,238,.62);--vp-strong:#fff;--vp-placeholder:rgba(255,255,255,.42);--vp-chip:rgba(255,255,255,.04);--vp-tick:rgba(255,255,255,.25);--vp-gap:#120000;color:var(--vp-text)}
  html[data-theme="light"] .vp{--vp-red:#e01515;--vp-line:rgba(210,20,20,.55);--vp-line-soft:rgba(210,20,20,.3);--vp-field:#fff;--vp-text:#241414;--vp-dim:rgba(36,20,20,.62);--vp-strong:#1b0c0c;--vp-placeholder:rgba(36,20,20,.42);--vp-chip:rgba(36,20,20,.05);--vp-tick:rgba(36,20,20,.22);--vp-gap:#fff}
  html[data-theme="light"] .vp .vp-ring{box-shadow:0 6px 26px rgba(200,0,0,.28)}
  html[data-theme="light"] .vp .vp-card{background:linear-gradient(180deg,rgba(255,20,20,.05),rgba(255,255,255,.6));box-shadow:0 8px 28px rgba(180,0,0,.1)}
  html[data-theme="light"] .vp .vp-mini,html[data-theme="light"] .vp .vp-info-item,html[data-theme="light"] .vp .vp-req,html[data-theme="light"] .vp .vp-sec-box{background:#fff}
  html[data-theme="light"] .vp .vp-input:focus{box-shadow:0 0 0 3px rgba(224,21,21,.18)}
  html[data-theme="light"] .vp .vp-badge.ok,html[data-theme="light"] .vp .vp-alert.ok,html[data-theme="light"] .vp .vp-active strong,html[data-theme="light"] .vp .vp-active>i{color:#0f7a45}
  html[data-theme="light"] .vp .vp-badge.bad,html[data-theme="light"] .vp .vp-alert.bad{color:#b00020}
  html[data-theme="light"] .vp .vp-modal-box{background:#fff}
  .vp *{box-sizing:border-box}
  .vp-btn:disabled{opacity:.4;cursor:not-allowed;filter:none;box-shadow:none}

  .vp-head{display:flex;align-items:center;gap:18px;margin-bottom:22px}
  .vp-head-icon{width:68px;height:68px;border-radius:16px;display:grid;place-items:center;font-size:34px;color:#fff;
    background:linear-gradient(160deg,#d80d0d,#6d0000);border:1px solid var(--vp-line);box-shadow:0 0 22px rgba(255,20,20,.35),inset 0 1px 0 rgba(255,255,255,.18)}
  .vp-head h1{margin:0;font-size:2rem;font-weight:800;letter-spacing:-.01em;color:var(--vp-strong)}
  .vp-head h1 span{color:var(--vp-red)}
  .vp-head p{margin:2px 0 0;color:var(--vp-dim)}

  .vp-top{display:grid;grid-template-columns:290px minmax(0,1fr);gap:30px;align-items:start}

  /* avatar */
  .vp-avatar{display:flex;flex-direction:column;align-items:center;gap:14px}
  .vp-ring{position:relative;width:262px;height:262px;border-radius:50%;padding:5px;
    background:conic-gradient(from 210deg,#ff2a2a,#8a0000 35%,#ff2a2a 70%,#b00000);
    box-shadow:0 0 34px rgba(255,20,20,.5),0 0 90px rgba(255,20,20,.18)}
  .vp-ring img{width:100%;height:100%;border-radius:50%;object-fit:cover;border:4px solid var(--vp-gap);display:block;background:#1a0000}
  .vp-edit{position:absolute;right:6px;bottom:10px;width:50px;height:50px;border-radius:50%;border:3px solid var(--vp-gap);
    background:linear-gradient(160deg,#ff2a2a,#c40000);color:#fff;font-size:20px;display:grid;place-items:center;cursor:pointer;box-shadow:0 0 16px rgba(255,20,20,.55)}
  .vp-photo-btn{display:inline-flex;align-items:center;justify-content:center;gap:10px;width:252px;padding:12px 16px;border-radius:12px;
    background:rgba(255,20,20,.07);border:1px solid var(--vp-red);color:var(--vp-strong);font-weight:700;cursor:pointer}
  .vp-photo-btn:hover,.vp-edit:hover{filter:brightness(1.15)}
  .vp-hint{font-size:.8rem;color:var(--vp-dim)}

  /* fields */
  .vp-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 26px}
  .vp-field.full{grid-column:1/-1}
  .vp-label{display:flex;align-items:center;gap:10px;margin:0 0 8px;font-weight:600;color:var(--vp-strong)}
  .vp-label i{font-size:20px;color:var(--vp-strong);opacity:.95}
  .vp-label .vp-badge{margin-left:auto}
  .vp-input{width:100%;min-height:54px;padding:12px 18px;border-radius:12px;background:var(--vp-field);color:var(--vp-strong);font:inherit;font-size:1.05rem;
    border:1px solid var(--vp-line);outline:0;transition:border-color .15s,box-shadow .15s}
  .vp-input::placeholder{color:var(--vp-placeholder)}
  .vp-input:focus{border-color:var(--vp-red);box-shadow:0 0 0 3px rgba(255,31,31,.2),0 0 18px rgba(255,31,31,.25)}
  .vp-input[readonly],.vp-input:disabled{opacity:.8;cursor:default}
  .vp-input:disabled{border-style:dashed}
  textarea.vp-input{min-height:84px;resize:vertical;line-height:1.4}
  .vp-note{margin-top:6px;font-size:.78rem;color:var(--vp-dim)}
  .vp-status{display:flex;align-items:center;min-height:54px;padding:0 14px;border-radius:12px;background:var(--vp-field);border:1px solid var(--vp-line)}
  .vp-pill{display:inline-flex;align-items:center;gap:8px;padding:6px 14px;border-radius:999px;font-weight:600;background:#12843f;color:#fff}
  .vp-pill.off{background:#7a1c1c}
  .vp-badge{font-size:.75rem;font-weight:700;padding:2px 10px;border-radius:6px}
  .vp-badge.ok{background:rgba(39,199,122,.2);color:#35d98c}
  .vp-badge.bad{background:rgba(255,31,31,.2);color:#ff6b6b}

  /* password card */
  .vp-card{margin-top:26px;padding:22px 26px 26px;border-radius:16px;border:1px solid var(--vp-line);
    background:linear-gradient(180deg,rgba(255,20,20,.07),rgba(255,20,20,.02));box-shadow:0 0 30px rgba(255,20,20,.12),inset 0 0 40px rgba(255,20,20,.04)}
  .vp-card-head{display:flex;align-items:center;gap:18px;margin-bottom:18px}
  .vp-card-head>i{font-size:40px;color:var(--vp-red)}
  .vp-card-head h2{margin:0;font-size:1.6rem;font-weight:800;color:var(--vp-strong)}
  .vp-card-head h2 span{color:var(--vp-red)}
  .vp-card-head p{margin:0;color:var(--vp-dim)}
  .vp-pw-grid{display:grid;grid-template-columns:minmax(0,1fr) 390px;gap:26px;align-items:start}
  .vp-pw-row{display:grid;grid-template-columns:230px minmax(0,1fr);gap:10px;align-items:center;margin-bottom:10px}
  .vp-pw-row label{display:flex;align-items:center;gap:14px;margin:0;padding:10px 14px;border-radius:10px;font-weight:600;color:var(--vp-strong);background:var(--vp-chip)}
  .vp-pw-row label i{font-size:20px}
  .vp-pw{position:relative}
  .vp-pw .vp-input{padding-right:48px;min-height:48px;font-size:1rem}
  .vp-eye{position:absolute;top:50%;right:12px;transform:translateY(-50%);background:none;border:0;padding:4px;line-height:1;color:var(--vp-strong);opacity:.75;cursor:pointer}
  .vp-eye:hover{opacity:1}
  .vp-req{padding:18px 22px;border-radius:14px;border:1px solid var(--vp-line-soft);background:rgba(255,20,20,.04)}
  .vp-req h3{margin:0 0 10px;font-size:1.05rem;font-weight:700;color:var(--vp-strong)}
  .vp-req ul{list-style:none;margin:0;padding:0}
  .vp-req li{display:flex;align-items:center;gap:12px;padding:5px 0;color:var(--vp-dim);transition:color .15s}
  .vp-req li i{font-size:20px;color:var(--vp-tick);transition:color .15s}
  .vp-req li.met{color:var(--vp-strong)}
  .vp-req li.met i{color:var(--vp-red)}
  .vp-actions{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;margin-top:18px}
  .vp-btn{display:inline-flex;align-items:center;justify-content:center;gap:10px;min-width:250px;padding:13px 24px;border-radius:10px;border:1px solid #ff5050;color:#fff;font-size:1.05rem;font-weight:700;cursor:pointer;
    background:linear-gradient(180deg,#e01212,#a30000);box-shadow:0 0 18px rgba(255,20,20,.35)}
  .vp-btn:hover{filter:brightness(1.12)}
  .vp-btn:focus-visible,.vp-photo-btn:focus-visible,.vp-edit:focus-visible,.vp-eye:focus-visible{outline:2px solid #fff;outline-offset:2px}
  .vp-alert{margin-bottom:14px;padding:12px 16px;border-radius:12px;font-weight:600}
  .vp-alert.ok{background:rgba(39,199,122,.14);border:1px solid rgba(39,199,122,.5);color:#6ff0b0}
  .vp-alert.bad{background:rgba(255,31,31,.14);border:1px solid rgba(255,60,60,.6);color:#ff9a9a}
  .vp-extra{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;margin-top:22px}
  .vp-mini{display:flex;gap:14px;align-items:flex-start;padding:16px 18px;border-radius:14px;border:1px solid var(--vp-line-soft);background:rgba(255,20,20,.04)}
  .vp-mini>i{font-size:28px;color:var(--vp-red)}
  .vp-mini h3{margin:0 0 2px;font-size:1rem;font-weight:700;color:var(--vp-strong)}
  .vp-mini p{margin:0 0 10px;font-size:.82rem;color:var(--vp-dim)}
  .vp-mini-btn{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:8px;border:1px solid var(--vp-red);background:transparent;color:var(--vp-strong);font-size:.85rem;font-weight:600;text-decoration:none;cursor:pointer}
  .vp-mini-btn:hover{background:rgba(255,31,31,.15);color:var(--vp-strong)}
  .vp-info{margin-top:16px;display:grid;grid-template-columns:repeat(4,minmax(0,1fr)) minmax(0,1.3fr);gap:16px;align-items:stretch}
  .vp-info-item{display:flex;align-items:center;gap:12px;padding:14px 16px;border-radius:14px;border:1px solid var(--vp-line-soft);background:rgba(255,20,20,.04)}
  .vp-info-item>i{font-size:22px;color:var(--vp-red)}
  .vp-info-item small{display:block;color:var(--vp-dim)}
  .vp-info-item strong{display:block;font-weight:700;color:var(--vp-strong)}
  .vp-active{display:flex;gap:14px;align-items:center;padding:14px 18px;border-radius:14px;background:rgba(39,199,122,.12);border:1px solid rgba(39,199,122,.45)}
  .vp-active>i{font-size:30px;color:#35d98c}
  .vp-active strong{display:block;color:#35d98c}
  .vp-active span{font-size:.85rem;color:var(--vp-dim)}
  @media (max-width:1100px){.vp-info{grid-template-columns:repeat(2,minmax(0,1fr))}.vp-active{grid-column:1/-1}}
  .vp-note-warn{color:var(--vp-strong)}
  .vp-note-warn i{color:var(--vp-red)}
  .vp-req-actions{display:flex;gap:8px;align-items:center}
  .vp-req-actions form{margin:0}
  .vp-sec-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}
  .vp-sec-box{padding:18px 20px;border-radius:14px;border:1px solid var(--vp-line-soft);background:rgba(255,20,20,.04)}
  .vp-sec-box h3{margin:0 0 6px;font-size:1.05rem;font-weight:700;color:var(--vp-strong);display:flex;align-items:center;gap:10px}
  .vp-sec-box p{margin:0 0 12px;color:var(--vp-dim);font-size:.9rem}
  .vp-sec-box .vp-input{min-height:46px;font-size:1rem;margin-bottom:10px}
  .vp-sec-box .vp-btn{min-width:0;width:100%}
  .vp-key{font-family:ui-monospace,Consolas,monospace;font-size:1.05rem;letter-spacing:.12em;padding:10px 14px;border-radius:10px;background:var(--vp-field);border:1px dashed var(--vp-line);word-break:break-all;user-select:all;margin-bottom:10px;color:var(--vp-strong)}
  .vp-log{list-style:none;margin:0 0 14px;padding:0}
  .vp-log li{display:flex;justify-content:space-between;gap:10px;padding:8px 0;border-bottom:1px solid var(--vp-line-soft);font-size:.9rem;color:var(--vp-strong)}
  .vp-log li:last-child{border-bottom:0}
  .vp-log small{display:block;color:var(--vp-dim)}
  .vp-link-btn{background:none;border:0;padding:0;color:var(--vp-dim);text-decoration:underline;cursor:pointer;font-size:.85rem}
  .vp-modal{position:fixed;inset:0;z-index:2000;display:grid;place-items:center;background:rgba(0,0,0,.78);padding:16px}
  .vp-modal[hidden]{display:none}
  .vp-modal-box{width:min(380px,100%);padding:20px;border-radius:16px;background:#0b0000;border:1px solid var(--vp-line);box-shadow:0 0 40px rgba(255,20,20,.3);color:var(--vp-text)}
  .vp-modal-box h3{margin:0 0 12px;font-size:1.15rem;font-weight:700;color:var(--vp-strong)}
  .vp-crop{display:block;width:100%;aspect-ratio:1/1;border-radius:12px;touch-action:none;cursor:grab;background:#000}
  .vp-crop:focus-visible{outline:2px solid #fff;outline-offset:2px}
  .vp-zoom{display:flex;align-items:center;gap:10px;margin:12px 0;font-size:.85rem;color:var(--vp-dim)}
  .vp-zoom input{flex:1;accent-color:#ff1f1f}
  .vp-modal-actions{display:flex;justify-content:flex-end;gap:10px}
  .vp-modal-actions .vp-btn{min-width:0;padding:10px 20px}
  @media (max-width:900px){.vp-sec-grid{grid-template-columns:1fr}}
  .vp-sr{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}

  @media (max-width:1100px){.vp-pw-grid{grid-template-columns:1fr}}
  @media (max-width:900px){.vp-top{grid-template-columns:1fr}.vp-photo-btn{width:262px}}
  @media (max-width:640px){
    .vp-fields{grid-template-columns:1fr}
    .vp-pw-row{grid-template-columns:1fr;gap:6px}
    .vp-btn{width:100%}
    .vp-head h1{font-size:1.6rem}
  }
</style>

<main class="admin-content p-3 p-lg-4">
 <div class="vp">
  <div class="vp-head">
    <span class="vp-head-icon"><i class="bi bi-person-fill" aria-hidden="true"></i></span>
    <div>
      <h1>My <span>Profile</span></h1>
      <p>View and update your profile information</p>
    </div>
  </div>

  <?php if ($successMsg): ?>
    <div class="vp-alert ok" role="alert"><?php echo $h($successMsg); ?></div>
  <?php endif; ?>
  <?php if ($errorMsg): ?>
    <div class="vp-alert bad" role="alert"><?php echo $h($errorMsg); ?></div>
  <?php endif; ?>
  <div id="avatarAlert"></div>

  <!-- the picture chooser belongs to the form below -->
  <input class="d-none" type="file" id="avatar" name="avatar" form="profileForm" accept=".jpg,.jpeg,.png,.webp">

  <form method="post" enctype="multipart/form-data" id="profileForm" autocomplete="off">
    <!-- first submit button in the form: it is what the Enter key uses, so Enter saves the profile -->
    <button type="submit" name="mode" value="profile" class="vp-sr" tabindex="-1" aria-hidden="true">Save</button>

    <div class="vp-top">
      <!-- Avatar -->
      <div class="vp-avatar">
        <div class="vp-ring">
          <img src="<?php echo $h($adminAvatarPath); ?>" alt="Your profile picture" id="avatarPreview">
          <button type="button" class="vp-edit" data-pick-avatar aria-label="Change profile photo"><i class="bi bi-pencil-fill" aria-hidden="true"></i></button>
        </div>
        <button type="button" class="vp-photo-btn" data-pick-avatar><i class="bi bi-camera-fill" aria-hidden="true"></i>Change Photo</button>
        <span class="vp-hint">JPG, PNG (Max 10MB, cropped to a square)</span>
      </div>

      <!-- Fields -->
      <div class="vp-fields">
        <div class="vp-field">
          <label for="name" class="vp-label"><i class="bi bi-person-fill" aria-hidden="true"></i>Full Name</label>
          <input type="text" class="vp-input" id="name" name="name" value="<?php echo $h($adminDisplayName); ?>" placeholder="Full name">
        </div>

        <div class="vp-field">
          <label for="email" class="vp-label"><i class="bi bi-envelope-fill" aria-hidden="true"></i>Email Address</label>
          <?php if ($emailCol): ?>
            <input type="email" class="vp-input" id="email" name="email" value="<?php echo $h($currentEmail); ?>" placeholder="you@example.com">
            <?php if ($myEmailReq && $myEmailReq['status'] === 'pending'): ?>
              <div class="vp-note vp-note-warn"><i class="bi bi-hourglass-split" aria-hidden="true"></i> Waiting for the owner to approve <strong><?php echo $h($myEmailReq['new_email']); ?></strong>.
                <button type="submit" form="emailReqForm" class="vp-link-btn">Cancel request</button></div>
            <?php elseif ($myEmailReq): ?>
              <div class="vp-note vp-note-warn"><i class="bi bi-x-circle-fill" aria-hidden="true"></i> The owner did not allow the change to <strong><?php echo $h($myEmailReq['new_email']); ?></strong>.</div>
            <?php endif; ?>
            <?php if (!$isOwnerView): ?>
              <div class="vp-note">A new email has to be approved by the owner. You also need your current password (in the Change Password box).</div>
            <?php endif; ?>
          <?php else: ?>
            <input type="email" class="vp-input" id="email" value="" placeholder="Not available" disabled>
          <?php endif; ?>
        </div>

        <div class="vp-field">
          <div class="d-flex justify-content-between align-items-center">
            <label for="username" class="vp-label"><i class="bi bi-at" aria-hidden="true"></i>User Name</label>
            <span class="vp-badge" id="unameState" hidden></span>
          </div>
          <?php if ($unameCol): ?>
            <input type="text" class="vp-input" id="username" name="username" value="<?php echo $h($avatarUser); ?>" placeholder="User name" autocomplete="off" maxlength="30">
            <div class="vp-note">3 - 30 characters (letters, numbers, . - _). Changing it also renames your videos, Shorts, comments and profile picture.</div>
          <?php else: ?>
            <input type="text" class="vp-input" id="username" value="<?php echo $h($avatarUser); ?>" disabled>
          <?php endif; ?>
        </div>

        <div class="vp-field">
          <label for="phone" class="vp-label"><i class="bi bi-telephone-fill" aria-hidden="true"></i>Phone Number</label>
          <?php if ($phoneCol): ?>
            <input type="tel" class="vp-input" id="phone" name="phone" value="<?php echo $h($acct['phone']); ?>" placeholder="+92 300 1234567" maxlength="30">
          <?php else: ?>
            <input type="tel" class="vp-input" id="phone" value="" placeholder="Not available" disabled>
            <div class="vp-note">Add a <code>phone</code> column to the users table to save this.</div>
          <?php endif; ?>
        </div>

        <div class="vp-field">
          <label class="vp-label"><i class="bi bi-person-badge-fill" aria-hidden="true"></i>Role</label>
          <input type="text" class="vp-input" value="<?php echo $acct['role'] !== '' ? $h($acct['role']) : '-'; ?>" readonly aria-label="Role">
        </div>

        <div class="vp-field">
          <label class="vp-label"><i class="bi bi-patch-check-fill" aria-hidden="true"></i>Status</label>
          <div class="vp-status">
            <span class="vp-pill<?php echo $statusOk ? '' : ' off'; ?>"><i class="bi <?php echo $statusOk ? 'bi-check-circle-fill' : 'bi-x-circle-fill'; ?>" aria-hidden="true"></i><?php echo $h($statusLabel); ?></span>
          </div>
        </div>

        <div class="vp-field">
          <label class="vp-label"><i class="bi bi-calendar3" aria-hidden="true"></i>Join Date</label>
          <input type="text" class="vp-input" value="<?php echo $acct['joined'] !== '' ? $h($acct['joined']) : '-'; ?>" readonly aria-label="Join date">
        </div>

        <div class="vp-field">
          <label class="vp-label"><i class="bi bi-clock-history" aria-hidden="true"></i>Last Login</label>
          <input type="text" class="vp-input" value="<?php echo $acct['last'] !== '' ? $h($acct['last']) : '-'; ?>" readonly aria-label="Last login">
        </div>

        <div class="vp-field full">
          <label for="about" class="vp-label"><i class="bi bi-shield-fill-check" aria-hidden="true"></i>About Me</label>
          <?php if ($bioCol): ?>
            <textarea class="vp-input" id="about" name="about" rows="2" maxlength="300" placeholder="Write a short line about yourself"><?php echo $h($acct['about']); ?></textarea>
          <?php else: ?>
            <textarea class="vp-input" id="about" rows="2" placeholder="Not available" disabled></textarea>
            <div class="vp-note">Add an <code>about</code> column to the users table to save this.</div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Change password -->
    <?php if ($passCol): ?>
    <section class="vp-card" id="passwordCard" aria-label="Change password">
      <div class="vp-card-head">
        <i class="bi bi-lock-fill" aria-hidden="true"></i>
        <div>
          <h2>Change <span>Password</span></h2>
          <p>Update your account password for better security</p>
        </div>
      </div>

      <div class="vp-pw-grid">
        <div>
          <div class="vp-pw-row">
            <label for="current_password"><i class="bi bi-lock-fill" aria-hidden="true"></i>Current Password</label>
            <div class="vp-pw">
              <input type="password" class="vp-input" id="current_password" name="current_password" placeholder="Enter your current password" autocomplete="current-password" maxlength="72">
              <button type="button" class="vp-eye" data-eye="current_password" aria-label="Show password" tabindex="-1"><i class="bi bi-eye" aria-hidden="true"></i></button>
            </div>
          </div>
          <div class="vp-pw-row">
            <label for="password"><i class="bi bi-lock-fill" aria-hidden="true"></i>New Password</label>
            <div class="vp-pw">
              <input type="password" class="vp-input" id="password" name="password" placeholder="Enter new password" autocomplete="new-password" maxlength="72">
              <button type="button" class="vp-eye" data-eye="password" aria-label="Show password" tabindex="-1"><i class="bi bi-eye" aria-hidden="true"></i></button>
            </div>
          </div>
          <div class="vp-pw-row">
            <label for="confirm_password"><i class="bi bi-lock-fill" aria-hidden="true"></i>Confirm Password</label>
            <div class="vp-pw">
              <input type="password" class="vp-input" id="confirm_password" name="confirm_password" placeholder="Confirm new password" autocomplete="new-password" maxlength="72">
              <button type="button" class="vp-eye" data-eye="confirm_password" aria-label="Show password" tabindex="-1"><i class="bi bi-eye" aria-hidden="true"></i></button>
            </div>
          </div>
        </div>

        <div class="vp-req">
          <h3>Password Requirements:</h3>
          <ul id="pwReq">
            <li data-req="len"><i class="bi bi-check-lg" aria-hidden="true"></i>At least 8 characters</li>
            <li data-req="upper"><i class="bi bi-check-lg" aria-hidden="true"></i>Include one uppercase letter</li>
            <li data-req="num"><i class="bi bi-check-lg" aria-hidden="true"></i>Include one number</li>
            <li data-req="match"><i class="bi bi-check-lg" aria-hidden="true"></i>Both passwords match</li>
          </ul>
        </div>
      </div>

      <div class="vp-actions">
        <button type="submit" name="mode" value="password" class="vp-btn"><i class="bi bi-lock-fill" aria-hidden="true"></i>Update Password</button>
        <button type="submit" name="mode" value="profile" class="vp-btn"><i class="bi bi-save-fill" aria-hidden="true"></i>Save Changes</button>
      </div>
    </section>
    <?php else: ?>
    <div class="vp-actions">
      <span></span>
      <button type="submit" name="mode" value="profile" class="vp-btn"><i class="bi bi-save-fill" aria-hidden="true"></i>Save Changes</button>
    </div>
    <?php endif; ?>
  </form>

  <form id="emailReqForm" method="post" hidden>
    <input type="hidden" name="action" value="email_cancel">
    <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
  </form>

  <?php if ($isOwnerView): ?>
  <section class="vp-card" aria-label="Email change requests">
    <div class="vp-card-head">
      <i class="bi bi-envelope-check-fill" aria-hidden="true"></i>
      <div>
        <h2>Email change <span>Requests</span></h2>
        <p>Admins ask you before their email address changes</p>
      </div>
    </div>
    <?php if ($emailRequests): ?>
      <ul class="vp-log">
        <?php foreach ($emailRequests as $req): ?>
          <li>
            <span><strong><?php echo $h($req['username'] !== '' ? $req['username'] : 'Admin'); ?></strong>
              <small><?php echo $h($req['old_email']); ?> &rarr; <?php echo $h($req['new_email']); ?> &middot; <?php echo $h(date('M j, Y H:i', strtotime((string)$req['created_at']))); ?></small></span>
            <span class="vp-req-actions">
              <form method="post">
                <input type="hidden" name="action" value="email_approve">
                <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="request_id" value="<?php echo (int)$req['id']; ?>">
                <button type="submit" class="vp-mini-btn"><i class="bi bi-check-lg" aria-hidden="true"></i> Allow</button>
              </form>
              <form method="post">
                <input type="hidden" name="action" value="email_deny">
                <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="request_id" value="<?php echo (int)$req['id']; ?>">
                <button type="submit" class="vp-mini-btn"><i class="bi bi-x-lg" aria-hidden="true"></i> Deny</button>
              </form>
            </span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <p class="vp-note">No requests waiting.</p>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="vp-card" aria-label="Account security">
    <div class="vp-card-head">
      <i class="bi bi-shield-lock-fill" aria-hidden="true"></i>
      <div>
        <h2>Account <span>Security</span></h2>
        <p>Two-factor sign-in and the devices that use your account</p>
      </div>
    </div>
    <div class="vp-sec-grid">
      <div class="vp-sec-box">
        <h3><i class="bi bi-phone-fill" aria-hidden="true"></i>Two-factor sign-in
          <span class="vp-badge <?php echo $twoFaOn ? 'ok' : 'bad'; ?>"><?php echo $twoFaOn ? 'On' : 'Off'; ?></span></h3>
        <?php if ($twoFaOn): ?>
          <p>A 6-digit code from your authenticator app is asked at sign-in. To turn it off, confirm with your password and a current code.</p>
          <form method="post" autocomplete="off">
            <input type="hidden" name="action" value="totp_disable">
            <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
            <input type="password" class="vp-input" name="current_password" placeholder="Current password" autocomplete="current-password" maxlength="72" required>
            <input type="text" class="vp-input" name="code" placeholder="6-digit code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
            <button type="submit" class="vp-btn"><i class="bi bi-x-circle-fill" aria-hidden="true"></i>Turn Off</button>
          </form>
        <?php elseif ($pendingSecret !== ''): ?>
          <p>1. In your authenticator app choose "Enter a setup key" and type this key (or tap the link on your phone).<br>2. Type the 6-digit code the app shows.</p>
          <div class="vp-key"><?php echo $h(trim(chunk_split($pendingSecret, 4, ' '))); ?></div>
          <p><a class="vp-link-btn" href="otpauth://totp/<?php echo rawurlencode('VibeStream:' . $avatarUser); ?>?secret=<?php echo $h($pendingSecret); ?>&amp;issuer=VibeStream">Open in my authenticator app</a></p>
          <form method="post" autocomplete="off">
            <input type="hidden" name="action" value="totp_confirm">
            <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
            <input type="text" class="vp-input" name="code" placeholder="6-digit code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
            <button type="submit" class="vp-btn"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Verify and Turn On</button>
          </form>
          <form method="post" class="mt-2">
            <input type="hidden" name="action" value="totp_cancel">
            <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
            <button type="submit" class="vp-link-btn">Cancel set-up</button>
          </form>
        <?php else: ?>
          <p>Add a second step to sign-in with a code from an authenticator app such as Google Authenticator or Microsoft Authenticator.</p>
          <form method="post">
            <input type="hidden" name="action" value="totp_start">
            <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
            <button type="submit" class="vp-btn"><i class="bi bi-shield-plus" aria-hidden="true"></i>Set Up Two-Factor</button>
          </form>
        <?php endif; ?>
      </div>

      <div class="vp-sec-box">
        <h3><i class="bi bi-laptop" aria-hidden="true"></i>Sign-in activity</h3>
        <?php if ($signIns): ?>
          <ul class="vp-log">
            <?php foreach ($signIns as $log):
                $ip   = (string)($log['ip'] ?? $log['ip_address'] ?? $log['ip_addr'] ?? '');
                $dev  = vs_profile_ua_label((string)($log['user_agent'] ?? $log['agent'] ?? $log['device'] ?? ''));
                $when = !empty($log['created_at']) ? date('M j, Y H:i', strtotime((string)$log['created_at'])) : '';
                $ok   = !isset($log['success']) || (int)$log['success'] === 1;
                $meta = trim($dev . ($dev !== '' && $ip !== '' ? ' · ' : '') . $ip);
            ?>
              <li>
                <span><?php echo $h($when !== '' ? $when : 'Sign-in'); ?><?php if ($meta !== ''): ?><small><?php echo $h($meta); ?></small><?php endif; ?></span>
                <span class="vp-badge <?php echo $ok ? 'ok' : 'bad'; ?>"><?php echo $ok ? 'Signed in' : 'Failed'; ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p>No sign-in history to show yet.</p>
        <?php endif; ?>
        <form method="post">
          <input type="hidden" name="action" value="signout_others">
          <input type="hidden" name="csrf" value="<?php echo $h($csrf); ?>">
          <button type="submit" class="vp-btn"><i class="bi bi-box-arrow-right" aria-hidden="true"></i>Sign Out Other Devices</button>
        </form>
      </div>
    </div>
  </section>

  <div class="vp-extra">
    <div class="vp-mini"><i class="bi bi-shield-check" aria-hidden="true"></i>
      <div><h3>Security</h3><p>Keep your account secure with a strong password.</p>
        <button type="button" class="vp-mini-btn" id="goPassword">Change Password <i class="bi bi-chevron-right" aria-hidden="true"></i></button></div></div>
    <div class="vp-mini"><i class="bi bi-image" aria-hidden="true"></i>
      <div><h3>Avatar</h3><p>Update your profile picture.</p>
        <button type="button" class="vp-mini-btn" data-pick-avatar>Change Avatar <i class="bi bi-chevron-right" aria-hidden="true"></i></button></div></div>
    <?php if (isset($pdo) && $pdo instanceof PDO && function_exists('vs_is_owner') && vs_is_owner($pdo)): ?>
    <div class="vp-mini"><i class="bi bi-gear-fill" aria-hidden="true"></i>
      <div><h3>Account Settings</h3><p>Manage your account preferences.</p>
        <a class="vp-mini-btn" href="../profile.php">View Settings <i class="bi bi-chevron-right" aria-hidden="true"></i></a></div></div>
    <?php endif; ?>
  </div>

  <div class="vp-info" aria-label="Account info">
    <div class="vp-info-item"><i class="bi bi-person-circle" aria-hidden="true"></i><div><small>User ID</small><strong><?php echo $acct['id'] !== '' ? $h($acct['id']) : '&mdash;'; ?></strong></div></div>
    <div class="vp-info-item"><i class="bi bi-person-badge" aria-hidden="true"></i><div><small>Role</small><strong><?php echo $acct['role'] !== '' ? $h($acct['role']) : '&mdash;'; ?></strong></div></div>
    <div class="vp-info-item"><i class="bi bi-calendar3" aria-hidden="true"></i><div><small>Joined</small><strong><?php echo $acct['joined'] !== '' ? $h($acct['joined']) : '&mdash;'; ?></strong></div></div>
    <div class="vp-info-item"><i class="bi bi-clock-history" aria-hidden="true"></i><div><small>Last Login</small><strong><?php echo $acct['last'] !== '' ? $h($acct['last']) : '&mdash;'; ?></strong></div></div>
    <div class="vp-active">
      <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
      <div>
        <strong><?php echo $successMsg ? 'Profile updated!' : 'Your account is active'; ?></strong>
        <span><?php echo $successMsg ? 'Your changes were saved.' : 'Keep your password strong and your e-mail up to date.'; ?></span>
      </div>
    </div>
  </div>
  <div class="vp-modal" id="cropModal" hidden role="dialog" aria-modal="true" aria-label="Crop your photo">
    <div class="vp-modal-box">
      <h3>Crop your photo</h3>
      <canvas class="vp-crop" id="cropCanvas" width="320" height="320" tabindex="0" aria-label="Drag to move the photo, arrow keys also work"></canvas>
      <label class="vp-zoom">Zoom <input type="range" id="cropZoom" min="1" max="3" step="0.01" value="1"></label>
      <div class="vp-modal-actions">
        <button type="button" class="vp-mini-btn" id="cropCancel">Cancel</button>
        <button type="button" class="vp-btn" id="cropOk">Use Photo</button>
      </div>
    </div>
  </div>
 </div>
</main>
    </div>
  </div>

  <script>
    (function () {
      var avatarInput = document.getElementById('avatar');
      var avatarPreview = document.getElementById('avatarPreview');
      var sidebarAvatar = document.getElementById('sidebarAvatar');
      var navbarAvatar = document.getElementById('navbarAvatar');
      var avatarAlert = document.getElementById('avatarAlert');

      function setAllAvatars(src) {
        if (avatarPreview) avatarPreview.src = src;
        if (sidebarAvatar) sidebarAvatar.src = src;
        if (navbarAvatar) navbarAvatar.src = src;
      }

      function showAvatarMessage(text, isError) {
        if (!avatarAlert) return;
        avatarAlert.innerHTML =
          '<div class="vp-alert ' + (isError ? 'bad' : 'ok') + '" role="alert">' +
          text.replace(/[<>&]/g, function (c) { return { '<': '&lt;', '>': '&gt;', '&': '&amp;' }[c]; }) +
          '</div>';
      }

      document.querySelectorAll('[data-pick-avatar]').forEach(function (b) {
        b.addEventListener('click', function () { if (avatarInput) avatarInput.click(); });
      });

      function upload(blob) {
        var fd = new FormData();
        fd.append('action', 'update_avatar');
        fd.append('avatar', blob, 'avatar.jpg');
        return fetch(window.location.href, { method: 'POST', body: fd })
          .then(function (res) { return res.json(); })
          .then(function (data) {
            if (data.ok) {
              setAllAvatars(data.path + '?t=' + Date.now());
              showAvatarMessage('Profile updated successfully.', false);
            } else {
              showAvatarMessage(data.error || 'Could not save avatar.', true);
            }
          })
          .catch(function () {
            showAvatarMessage('Could not save avatar. Please check your connection and try again.', true);
          });
      }

      // ---- square crop (drag to move, slider or arrow keys)
      var modal = document.getElementById('cropModal'), canvas = document.getElementById('cropCanvas'),
          zoom = document.getElementById('cropZoom'), okBtn = document.getElementById('cropOk'), cancelBtn = document.getElementById('cropCancel');
      if (!avatarInput || !modal || !canvas) return;
      var ctx = canvas.getContext('2d'), SIZE = 320, img = null, base = 1, ox = 0, oy = 0, drag = null, objectUrl = null;

      function scale() { return base * parseFloat(zoom.value); }
      function clamp() {
        var s = scale(), mx = Math.max(0, (img.width * s - SIZE) / 2), my = Math.max(0, (img.height * s - SIZE) / 2);
        ox = Math.min(mx, Math.max(-mx, ox));
        oy = Math.min(my, Math.max(-my, oy));
      }
      function paint(g, size, guide) {
        var k = size / SIZE, s = scale() * k, w = img.width * s, h = img.height * s;
        g.fillStyle = '#000';
        g.fillRect(0, 0, size, size);
        g.drawImage(img, size / 2 + ox * k - w / 2, size / 2 + oy * k - h / 2, w, h);
        if (guide) {
          g.beginPath();
          g.rect(0, 0, size, size);
          g.arc(size / 2, size / 2, size / 2 - 2, 0, Math.PI * 2, true);
          g.fillStyle = 'rgba(0,0,0,.6)';
          g.fill('evenodd');
          g.beginPath();
          g.arc(size / 2, size / 2, size / 2 - 2, 0, Math.PI * 2);
          g.strokeStyle = '#ff2a2a';
          g.lineWidth = 2;
          g.stroke();
        }
      }
      function redraw() { if (img) { clamp(); paint(ctx, SIZE, true); } }

      function closeCrop() {
        modal.hidden = true;
        if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
        img = null;
        avatarInput.value = '';
      }
      function openCrop(file) {
        objectUrl = URL.createObjectURL(file);
        var im = new Image();
        im.onload = function () {
          img = im;
          base = Math.max(SIZE / im.width, SIZE / im.height);
          zoom.value = 1; ox = 0; oy = 0;
          modal.hidden = false;
          redraw();
          canvas.focus();
        };
        im.onerror = function () {
          showAvatarMessage('That file could not be read as a picture.', true);
          closeCrop();
        };
        im.src = objectUrl;
      }

      avatarInput.addEventListener('change', function () {
        var file = avatarInput.files && avatarInput.files[0];
        if (!file) return;
        if (!file.type.startsWith('image/')) { avatarInput.value = ''; return; }
        if (file.size > 10 * 1024 * 1024) {
          showAvatarMessage('That picture is larger than 10MB. Choose a smaller JPG or PNG.', true);
          avatarInput.value = '';
          return;
        }
        openCrop(file);
      });

      canvas.addEventListener('pointerdown', function (e) {
        if (!img) return;
        drag = { x: e.clientX, y: e.clientY, ox: ox, oy: oy };
        canvas.setPointerCapture(e.pointerId);
      });
      canvas.addEventListener('pointermove', function (e) {
        if (!drag) return;
        var k = SIZE / canvas.getBoundingClientRect().width;
        ox = drag.ox + (e.clientX - drag.x) * k;
        oy = drag.oy + (e.clientY - drag.y) * k;
        redraw();
      });
      ['pointerup', 'pointercancel'].forEach(function (t) { canvas.addEventListener(t, function () { drag = null; }); });
      canvas.addEventListener('keydown', function (e) {
        var d = { ArrowLeft: [-10, 0], ArrowRight: [10, 0], ArrowUp: [0, -10], ArrowDown: [0, 10] }[e.key];
        if (!d || !img) return;
        e.preventDefault();
        ox += d[0]; oy += d[1];
        redraw();
      });
      zoom.addEventListener('input', redraw);
      cancelBtn.addEventListener('click', closeCrop);
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closeCrop(); });

      okBtn.addEventListener('click', function () {
        if (!img) return;
        var out = document.createElement('canvas');
        out.width = out.height = 512;
        paint(out.getContext('2d'), 512, false);
        okBtn.disabled = true;
        out.toBlob(function (blob) {
          if (!blob) { okBtn.disabled = false; showAvatarMessage('Could not prepare the picture.', true); return; }
          upload(blob).then(function () { okBtn.disabled = false; closeCrop(); });
        }, 'image/jpeg', 0.9);
      });
    })();

    // Show / hide password buttons
    document.querySelectorAll('[data-eye]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var input = document.getElementById(btn.getAttribute('data-eye'));
        var icon = btn.querySelector('i');
        if (!input) return;
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        icon.classList.toggle('bi-eye-slash', show);
        icon.classList.toggle('bi-eye', !show);
      });
    });

    // Buttons stay greyed out until there is something to save
    (function () {
      var form = document.getElementById('profileForm');
      if (!form) return;
      var fields = ['name', 'email', 'username', 'phone', 'about'].map(function (id) { return document.getElementById(id); })
        .filter(function (el) { return el && !el.disabled; });
      var start = fields.map(function (el) { return el.value; });
      var pwIds = ['current_password', 'password', 'confirm_password'];
      var saveBtns = form.querySelectorAll('.vp-btn[value="profile"]');
      var pwBtns = form.querySelectorAll('.vp-btn[value="password"]');
      function typed(id) { var el = document.getElementById(id); return !!(el && el.value !== ''); }
      function refresh() {
        var changed = fields.some(function (el, i) { return el.value !== start[i]; });
        var pwTyped = pwIds.some(typed);
        saveBtns.forEach(function (b) { b.disabled = !(changed || pwTyped); });
        pwBtns.forEach(function (b) { b.disabled = !pwTyped; });
      }
      form.addEventListener('input', refresh);
      refresh();
    })();

    // "Change Password" shortcut
    (function () {
      var go = document.getElementById('goPassword'), cur = document.getElementById('current_password');
      if (go && cur) go.addEventListener('click', function () { cur.scrollIntoView({ behavior: 'smooth', block: 'center' }); cur.focus(); });
      else if (go) go.hidden = true;
    })();

    // Password requirements tick off as you type
    (function () {
      var pw = document.getElementById('password'), cf = document.getElementById('confirm_password'), list = document.getElementById('pwReq');
      if (!pw || !cf || !list) return;
      function mark(key, ok) {
        var li = list.querySelector('[data-req="' + key + '"]');
        if (li) li.classList.toggle('met', ok);
      }
      function check() {
        var v = pw.value;
        mark('len', v.length >= 8);
        mark('upper', /[A-Z]/.test(v));
        mark('num', /[0-9]/.test(v));
        mark('match', v !== '' && v === cf.value);
      }
      pw.addEventListener('input', check);
      cf.addEventListener('input', check);
      check();
    })();

    // Live "Available" check for the user name
    (function () {
      var input = document.getElementById('username'), badge = document.getElementById('unameState'), timer = null;
      if (!input || !badge || input.disabled) return;
      function show(ok, text) {
        badge.hidden = false;
        badge.className = 'vp-badge ' + (ok ? 'ok' : 'bad');
        badge.textContent = text;
      }
      input.addEventListener('input', function () {
        clearTimeout(timer);
        var value = input.value.trim();
        if (value === '') { badge.hidden = true; return; }
        timer = setTimeout(function () {
          var fd = new FormData();
          fd.append('action', 'check_username');
          fd.append('username', value);
          fetch(window.location.href, { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (d) {
              if (value !== input.value.trim()) return;
              if (d.same) { badge.hidden = true; return; }
              show(!!d.ok, d.ok ? 'Available' : (d.message || 'Not available'));
            })
            .catch(function () { badge.hidden = true; });
        }, 400);
      });
    })();
  </script>

  <script src="./assets/js/bootstrap.bundle.min.js"></script>
  <script src="./assets/js/main.js"></script>
</body>
</html>