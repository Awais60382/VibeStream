<?php
/*
 * icon-tools.php  (put it in the adminpanel folder)
 * Helpers for the Site Icons page: auto-fix uploads, bulk upload, logo versions,
 * light-theme logo, favicon / phone icons, backup ZIP and the change log.
 * It also has two small functions the website can use (see the Tools tab):
 *   vs_icon_tools_head_tags()   and   vs_icon_tools_logo_html()
 */

if (!function_exists('vs_itools_state')) {

    function vs_itools_file(): string { return __DIR__ . '/data/icon-tools.json'; }

    function vs_itools_defaults(array $d): array {
        $d += ['autofix' => true, 'logo_light' => '', 'favicon' => '', 'touch' => '', 'icon192' => '', 'icon512' => '',
               'logo_history' => [], 'changelog' => [], 'seasons' => [], 'season_active' => '', 'season_base' => ''];
        foreach (['logo_history', 'changelog', 'seasons'] as $k) { if (!is_array($d[$k])) $d[$k] = []; }
        return $d;
    }

    function vs_itools_state(): array {
        $f = vs_itools_file();
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
        return vs_itools_defaults(is_array($d) ? $d : []);
    }

    function vs_itools_update(callable $change): bool {
        $dir = __DIR__ . '/data';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return false;
        $deny = $dir . '/.htaccess';
        if (!is_file($deny)) @file_put_contents($deny, "Require all denied\n", LOCK_EX);
        $h = @fopen(vs_itools_file(), 'c+');
        if ($h === false) return false;
        try {
            if (!flock($h, LOCK_EX)) return false;
            rewind($h);
            $raw = stream_get_contents($h);
            $st = ($raw === false || trim($raw) === '') ? [] : json_decode($raw, true);
            if (!is_array($st)) return false;               // never overwrite a file we cannot read
            $new = $change(vs_itools_defaults($st));
            if (!is_array($new)) return false;
            $json = json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false || !ftruncate($h, 0) || !rewind($h)) return false;
            return fwrite($h, $json . PHP_EOL) !== false && fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /* ---------------------------------------------------------------- change log */
    function vs_itools_log(string $actor, string $action, string $target = ''): void {
        try {
            vs_itools_update(function (array $st) use ($actor, $action, $target): array {
                array_unshift($st['changelog'], ['at' => date('Y-m-d H:i:s'), 'who' => mb_substr($actor, 0, 100),
                                                 'action' => mb_substr($action, 0, 60), 'target' => mb_substr($target, 0, 120)]);
                $st['changelog'] = array_slice($st['changelog'], 0, 300);
                return $st;
            });
        } catch (Throwable $e) {
            error_log('icon-tools log failed: ' . $e->getMessage());
        }
    }

    /* ---------------------------------------------------------------- logo versions */
    function vs_itools_logo_note(string $path, string $actor, string $action): void {
        $path = trim($path);
        if ($path === '') return;
        vs_itools_update(function (array $st) use ($path, $actor, $action): array {
            $h = array_values(array_filter($st['logo_history'], fn($x) => is_array($x) && ($x['path'] ?? '') !== $path));
            array_unshift($h, ['id' => bin2hex(random_bytes(6)), 'path' => $path, 'at' => date('Y-m-d H:i:s'),
                               'by' => mb_substr($actor, 0, 100), 'action' => $action]);
            $st['logo_history'] = array_slice($h, 0, 12);
            return $st;
        });
    }

    function vs_itools_seed_logo(string $currentPath): void {
        if ($currentPath === '' || vs_itools_state()['logo_history']) return;
        vs_itools_logo_note($currentPath, '', 'Original');
    }

    // Returns the relative logo path for a history id, or '' when it is not allowed / no longer exists.
    function vs_itools_logo_path_by_id(string $id): string {
        foreach (vs_itools_state()['logo_history'] as $x) {
            if (!is_array($x) || ($x['id'] ?? '') !== $id) continue;
            $p = (string)($x['path'] ?? '');
            $okPath = strpos($p, 'uploads/site-branding/') === 0 || (defined('VS_DEFAULT_LOGO_PATH') && $p === VS_DEFAULT_LOGO_PATH);
            if ($okPath && strpos($p, '..') === false && is_file(__DIR__ . '/../' . $p)) return $p;
        }
        return '';
    }

    /* ---------------------------------------------------------------- auto-fix uploads */
    // Makes an uploaded image square (transparent padding), converts it to PNG and keeps its size inside
    // [$minSide, $maxSide] (0 = no limit). The temporary upload file is rewritten in place, so the normal
    // upload checks (is_uploaded_file, image size, PNG) still pass. SVG and unreadable files are left alone.
    function vs_itools_autofix(array &$file, int $minSide, int $maxSide, bool $forcePng): void {
        if (!vs_itools_state()['autofix']) return;
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) return;
        if ((int)($file['error'] ?? -1) !== UPLOAD_ERR_OK) return;
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) return;
        $info = @getimagesize($tmp);
        if (!$info) return;
        $type = (int)$info[2];
        if (!in_array($type, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) return;
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < 1 || $h < 1) return;
        $side = max($w, $h);
        $target = $side;
        if ($minSide > 0 && $target < $minSide) $target = $minSide;
        if ($maxSide > 0 && $target > $maxSide) $target = $maxSide;
        $needSquare = $w !== $h;
        $needPng = $forcePng && $type !== IMAGETYPE_PNG;
        $needScale = $target !== $side;
        if (!$needSquare && !$needPng && !$needScale) return;
        $raw = @file_get_contents($tmp);
        if ($raw === false || strlen($raw) > 25 * 1024 * 1024) return;
        $src = @imagecreatefromstring($raw);
        if (!$src) return;
        $dst = imagecreatetruecolor($target, $target);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        $scale = $target / $side;
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        imagecopyresampled($dst, $src, intdiv($target - $nw, 2), intdiv($target - $nh, 2), 0, 0, $nw, $nh, $w, $h);
        $ok = @imagepng($dst, $tmp, 9);
        imagedestroy($src);
        imagedestroy($dst);
        if ($ok) {
            clearstatcache(true, $tmp);
            $file['size'] = (int)@filesize($tmp);
            $file['type'] = 'image/png';
            $file['name'] = preg_replace('/\.[A-Za-z0-9]+$/', '', (string)($file['name'] ?? 'icon')) . '.png';
        }
    }

    /* ---------------------------------------------------------------- light logo / favicon / phone icons */
    function vs_itools_variant_rules(): array {
        return [
            'logo_light' => ['label' => 'Light-theme logo',  'min' => 128, 'max' => 2048, 'bytes' => 4 * 1048576],
            'favicon'    => ['label' => 'Favicon',           'min' => 32,  'max' => 512,  'bytes' => 1048576],
            'touch'      => ['label' => 'Apple touch icon',  'min' => 180, 'max' => 1024, 'bytes' => 2 * 1048576],
            'icon192'    => ['label' => 'Android icon (192)', 'min' => 192, 'max' => 1024, 'bytes' => 2 * 1048576],
            'icon512'    => ['label' => 'Android icon (512)', 'min' => 512, 'max' => 2048, 'bytes' => 4 * 1048576],
        ];
    }

    function vs_itools_save_variant(string $kind, array $file): string {
        $rules = vs_itools_variant_rules();
        if (!isset($rules[$kind])) throw new RuntimeException('Unknown icon type.');
        $r = $rules[$kind];
        vs_itools_autofix($file, $r['min'], $r['max'], true);
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose a file first.');
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('The upload failed. Please try again.');
        if ((int)($file['size'] ?? 0) > $r['bytes']) throw new RuntimeException('That file is too large for the ' . strtolower($r['label']) . '.');
        $info = @getimagesize($tmp);
        if (!$info || (int)$info[2] !== IMAGETYPE_PNG) throw new RuntimeException('The ' . strtolower($r['label']) . ' must be a PNG image.');
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w !== $h || $w < $r['min'] || $w > $r['max']) {
            throw new RuntimeException('The ' . strtolower($r['label']) . ' must be square, between ' . $r['min'] . ' and ' . $r['max'] . ' pixels.');
        }
        $dir = __DIR__ . '/../uploads/site-branding';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('Could not create the uploads/site-branding folder.');
        $filename = $kind . '-' . bin2hex(random_bytes(8)) . '.png';
        $dest = $dir . '/' . $filename;
        if (!@move_uploaded_file($tmp, $dest)) throw new RuntimeException('Could not save the file. Check folder permissions.');
        @chmod($dest, 0644);
        $rel = 'uploads/site-branding/' . $filename;
        $old = '';
        $saved = vs_itools_update(function (array $st) use ($kind, $rel, &$old): array {
            $old = (string)$st[$kind];
            $st[$kind] = $rel;
            return $st;
        });
        if (!$saved) {
            @unlink($dest);
            throw new RuntimeException('Could not save the settings. Check folder permissions.');
        }
        if ($old !== '' && strpos($old, 'uploads/site-branding/') === 0 && strpos($old, '..') === false) @unlink(__DIR__ . '/../' . $old);
        return $r['label'] . ' updated.';
    }

    function vs_itools_remove_variant(string $kind): string {
        $rules = vs_itools_variant_rules();
        if (!isset($rules[$kind])) throw new RuntimeException('Unknown icon type.');
        $old = '';
        $saved = vs_itools_update(function (array $st) use ($kind, &$old): array {
            $old = (string)$st[$kind];
            $st[$kind] = '';
            return $st;
        });
        if (!$saved) throw new RuntimeException('Could not save the settings. Check folder permissions.');
        if ($old !== '' && strpos($old, 'uploads/site-branding/') === 0 && strpos($old, '..') === false) @unlink(__DIR__ . '/../' . $old);
        return $rules[$kind]['label'] . ' removed.';
    }

    /* ---------------------------------------------------------------- bulk upload */
    // Files are matched to icons by name (dashboard.png -> the "Dashboard" icon). Returns a summary message.
    function vs_itools_bulk(string $scope, array $files, bool $keep): string {
        $norm = fn($s) => preg_replace('/[^a-z0-9]+/', '', mb_strtolower((string)$s));
        $map = [];
        if ($scope === 'admin' || $scope === 'site') {
            foreach ((vs_si_items()[$scope] ?? []) as $key => $def) { $map[$norm($key)] = (string)$key; $map[$norm($def[0] ?? '')] = (string)$key; }
        } elseif ($scope === 'ui') {
            foreach (vs_ui_icon_all_names() as $k => $label) { $map[$norm($k)] = (string)$k; $map[$norm($label)] = (string)$k; }
        } elseif ($scope === 'cat') {
            foreach ((function_exists('vs_default_categories') ? vs_default_categories() : []) as $c) { $map[$norm($c)] = (string)$c; }
        } else {
            throw new RuntimeException('Choose where the icons belong first.');
        }
        $names = $files['name'] ?? null;
        if (!is_array($names) || !$names) throw new RuntimeException('Choose at least one file.');
        if (count($names) > 60) throw new RuntimeException('Please upload at most 60 files at a time.');
        $ok = 0;
        $unmatched = [];
        $failed = [];
        foreach ($names as $i => $fname) {
            $one = ['name' => (string)$fname, 'type' => (string)($files['type'][$i] ?? ''), 'tmp_name' => (string)($files['tmp_name'][$i] ?? ''),
                    'error' => (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE), 'size' => (int)($files['size'][$i] ?? 0)];
            if ($one['error'] === UPLOAD_ERR_NO_FILE) continue;
            $key = $map[$norm(pathinfo($one['name'], PATHINFO_FILENAME))] ?? null;
            if ($key === null) { $unmatched[] = $one['name']; continue; }
            try {
                if ($scope === 'admin' || $scope === 'site') {
                    vs_itools_autofix($one, 24, 1024, true);
                    vs_si_set($scope, $key, $one, $keep);
                } elseif ($scope === 'ui') {
                    vs_itools_autofix($one, 0, 512, false);
                    vs_ui_icon_set($key, $one);
                } else {
                    vs_itools_autofix($one, 0, 512, false);
                    vs_cat_icon_set($key, $one);
                }
                $ok++;
            } catch (Throwable $e) {
                $failed[] = $one['name'];
            }
        }
        $msg = $ok > 0 ? 'Updated ' . $ok . ' icon' . ($ok === 1 ? '' : 's') . '.' : '';
        if ($unmatched) $msg .= ' Not matched (name each file like its icon): ' . implode(', ', array_slice($unmatched, 0, 8)) . (count($unmatched) > 8 ? '...' : '') . '.';
        if ($failed) $msg .= ' Could not save: ' . implode(', ', array_slice($failed, 0, 8)) . (count($failed) > 8 ? '...' : '') . '.';
        $msg = trim($msg);
        if ($ok === 0) throw new RuntimeException($msg !== '' ? $msg : 'No files were uploaded.');
        return $msg;
    }

    /* ---------------------------------------------------------------- backup ZIP */
    // $ctx: logo (relative path), si (scope => key => [file, mode]), ui (name => file), cats (names),
    //       csb (items), acsb (items). Returns [zipPath|null, error|null, skippedCount].
    function vs_itools_backup(array $ctx): array {
        if (!class_exists('ZipArchive')) return [null, 'The PHP zip extension is not enabled on this server.', 0];
        $root = realpath(__DIR__ . '/..');
        if (!$root) return [null, 'Could not find the site folder.', 0];
        $tmp = tempnam(sys_get_temp_dir(), 'vsicons');
        $zip = new ZipArchive();
        if ($tmp === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) return [null, 'Could not create the ZIP file.', 0];
        $manifest = [];
        $skipped = [];
        $used = [];
        $resolve = function (string $rel) use ($root): string {
            $rel = explode('?', $rel)[0];
            $rel = preg_replace('#^(\.\./)+#', '', $rel);
            $rel = ltrim((string)$rel, '/');
            if ($rel === '' || strpos($rel, '..') !== false) return '';
            $p = realpath($root . '/' . $rel);
            return ($p && is_file($p) && strpos($p, $root) === 0) ? $p : '';
        };
        $add = function (string $kind, string $key, string $rel, array $extra = []) use ($zip, &$manifest, &$skipped, &$used, $resolve): void {
            $p = $resolve($rel);
            if ($p === '') { $skipped[] = $kind . ': ' . $key; return; }
            $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
            $safe = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $key), '_') ?: 'item';
            $zp = $kind . '/' . $safe . '.' . $ext;
            for ($n = 2; isset($used[$zp]); $n++) $zp = $kind . '/' . $safe . '-' . $n . '.' . $ext;
            $used[$zp] = true;
            if ($zip->addFile($p, $zp)) $manifest[] = ['kind' => $kind, 'key' => $key, 'file' => $zp] + $extra;
            else $skipped[] = $kind . ': ' . $key;
        };
        if (($ctx['logo'] ?? '') !== '') $add('logo', 'logo', (string)$ctx['logo']);
        foreach (($ctx['si'] ?? []) as $scope => $entries) {
            foreach ((array)$entries as $key => $entry) {
                if (is_array($entry) && !empty($entry['file'])) $add($scope . '-sidebar-icons', (string)$key, (string)$entry['file'], ['scope' => $scope, 'mode' => $entry['mode'] ?? 'mask']);
            }
        }
        foreach (($ctx['ui'] ?? []) as $name => $file) { if ($file) $add('ui-icons', (string)$name, 'uploads/ui-icons/' . $file); }
        if (function_exists('vs_cat_icon_url')) {
            foreach (($ctx['cats'] ?? []) as $c) { $u = vs_cat_icon_url((string)$c); if (is_string($u) && $u !== '') $add('category-icons', (string)$c, $u); }
        }
        if (function_exists('vs_csb_icon_url')) {
            foreach (($ctx['csb'] ?? []) as $it) { if (!empty($it['icon'])) $add('custom-website-menu', (string)($it['label'] ?? $it['id'] ?? 'item'), (string)vs_csb_icon_url($it['icon'])); }
        }
        if (function_exists('vs_acsb_icon_url')) {
            foreach (($ctx['acsb'] ?? []) as $it) { if (!empty($it['icon'])) $add('custom-admin-menu', (string)($it['label'] ?? $it['id'] ?? 'item'), (string)vs_acsb_icon_url($it['icon'])); }
        }
        $st = vs_itools_state();
        foreach (array_keys(vs_itools_variant_rules()) as $k) { if ($st[$k] !== '') $add('theme-and-favicons', $k, (string)$st[$k]); }
        $zip->addFromString('manifest.json', json_encode(['created' => date('c'), 'files' => $manifest, 'skipped' => $skipped], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('README.txt', "VibeStream icon backup\n======================\nCreated: " . date('Y-m-d H:i:s') . "\n\n"
            . "Each folder holds the icons of one part of the site. manifest.json lists every file and what it was used for.\n"
            . "To bring an icon back, upload it again from the Site Icons page.\n"
            . ($skipped ? "\nNot included (file not found): " . implode(', ', $skipped) . "\n" : ''));
        $zip->close();
        return [$tmp, null, count($skipped)];
    }

    /* ---------------------------------------------------------------- helpers for the website */
    // Echo inside <head>. $prefix is '' on pages in the site root, '../' inside adminpanel.
    function vs_icon_tools_head_tags(string $prefix = ''): string {
        $st = vs_itools_state();
        $out = '';
        $url = function (string $rel) use ($prefix): string {
            return htmlspecialchars($prefix . $rel . '?v=' . (int)@filemtime(__DIR__ . '/../' . $rel), ENT_QUOTES, 'UTF-8');
        };
        if ($st['favicon'] !== '')  $out .= '<link rel="icon" type="image/png" href="' . $url($st['favicon']) . "\">\n";
        if ($st['touch'] !== '')    $out .= '<link rel="apple-touch-icon" href="' . $url($st['touch']) . "\">\n";
        if ($st['icon192'] !== '')  $out .= '<link rel="icon" type="image/png" sizes="192x192" href="' . $url($st['icon192']) . "\">\n";
        if ($st['icon512'] !== '')  $out .= '<link rel="icon" type="image/png" sizes="512x512" href="' . $url($st['icon512']) . "\">\n";
        return $out;
    }

    // Logo <img> for the website. With a light-theme logo it outputs both and CSS shows the right one
    // (the site switches theme with html[data-theme="light"|"dark"]).
    function vs_icon_tools_logo_html(string $darkLogoUrl, string $class = '', string $prefix = ''): string {
        $st = vs_itools_state();
        $cls = htmlspecialchars($class, ENT_QUOTES, 'UTF-8');
        $dark = htmlspecialchars($darkLogoUrl, ENT_QUOTES, 'UTF-8');
        if ($st['logo_light'] === '') return '<img class="' . $cls . '" src="' . $dark . '" alt="">';
        $light = htmlspecialchars($prefix . $st['logo_light'] . '?v=' . (int)@filemtime(__DIR__ . '/../' . $st['logo_light']), ENT_QUOTES, 'UTF-8');
        return '<style>.vs-logo-light{display:none}html[data-theme="light"] .vs-logo-dark{display:none}html[data-theme="light"] .vs-logo-light{display:inline-block}</style>'
            . '<img class="vs-logo-dark ' . $cls . '" src="' . $dark . '" alt="">'
            . '<img class="vs-logo-light ' . $cls . '" src="' . $light . '" alt="">';
    }
}

/* ====================================================================================================
 * Quality check, seasonal logos, unused logo files
 * ================================================================================================== */
if (!function_exists('vs_itools_quality')) {

    // Returns a list of short warnings (empty = looks fine). Each starts with "the image".
    function vs_itools_quality(string $path, bool $keepColours = true): array {
        $warn = [];
        if (!function_exists('imagecreatefromstring')) return $warn;
        $info = @getimagesize($path);
        if (!$info) return $warn;
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w < 1 || $h < 1) return $warn;
        if (max($w, $h) < 64) $warn[] = 'the image is very small (' . $w . ' x ' . $h . ' px) and may look blurry';
        $raw = @file_get_contents($path);
        $img = $raw === false ? false : @imagecreatefromstring($raw);
        if (!$img) return $warn;
        if (!imageistruecolor($img) && function_exists('imagepalettetotruecolor')) imagepalettetotruecolor($img);
        $step = max(1, (int)floor(max($w, $h) / 48));
        $n = 0;
        $opaque = 0;
        $lum = 0.0;
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $n++;
                $c = imagecolorat($img, $x, $y);
                if ((($c >> 24) & 127) > 63) continue;               // transparent pixel
                $opaque++;
                $lum += (0.2126 * (($c >> 16) & 255) + 0.7152 * (($c >> 8) & 255) + 0.0722 * ($c & 255)) / 255;
            }
        }
        imagedestroy($img);
        if ($n === 0) return $warn;
        $frac = $opaque / $n;
        if ($frac < 0.03) {
            $warn[] = 'the image looks almost empty (very few visible pixels)';
        } elseif ($frac > 0.98 && !$keepColours) {
            $warn[] = 'the image has no transparent background, so with the theme colour it shows as a solid block (use "Keep original colours")';
        }
        if ($keepColours && $opaque > 0) {
            $avg = $lum / $opaque;
            if ($avg > 0.88) $warn[] = 'the image is almost white and may be hard to see on the light theme';
            if ($avg < 0.12) $warn[] = 'the image is almost black and may be hard to see on the dark theme';
        }
        return $warn;
    }

    // Validates and stores a square PNG in uploads/site-branding. Returns the relative path.
    function vs_itools_store_png(array $file, int $min, int $max, int $bytes, string $prefix, string $label): string {
        vs_itools_autofix($file, $min, $max, true);
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose a file first.');
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('The upload failed. Please try again.');
        if ((int)($file['size'] ?? 0) > $bytes) throw new RuntimeException('That file is too large for the ' . $label . '.');
        $info = @getimagesize($tmp);
        if (!$info || (int)$info[2] !== IMAGETYPE_PNG) throw new RuntimeException('The ' . $label . ' must be a PNG image.');
        if ((int)$info[0] !== (int)$info[1] || (int)$info[0] < $min || (int)$info[0] > $max) {
            throw new RuntimeException('The ' . $label . ' must be square, between ' . $min . ' and ' . $max . ' pixels.');
        }
        $dir = __DIR__ . '/../uploads/site-branding';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('Could not create the uploads/site-branding folder.');
        $name = $prefix . '-' . bin2hex(random_bytes(8)) . '.png';
        if (!@move_uploaded_file($tmp, $dir . '/' . $name)) throw new RuntimeException('Could not save the file. Check folder permissions.');
        @chmod($dir . '/' . $name, 0644);
        return 'uploads/site-branding/' . $name;
    }

    function vs_itools_season_add(string $label, string $from, string $to, array $file): string {
        $label = trim(mb_substr($label, 0, 40));
        $re = '/^\d{4}-\d{2}-\d{2}$/';
        if ($label === '' || !preg_match($re, $from) || !preg_match($re, $to)) throw new RuntimeException('Enter a name, a start date and an end date.');
        if ($to < $from) throw new RuntimeException('The end date must be on or after the start date.');
        if (count(vs_itools_state()['seasons']) >= 12) throw new RuntimeException('You can keep at most 12 seasonal logos. Remove one first.');
        $rel = vs_itools_store_png($file, 128, 2048, 4 * 1048576, 'season', 'seasonal logo');
        $id = bin2hex(random_bytes(6));
        $ok = vs_itools_update(function (array $st) use ($id, $label, $from, $to, $rel): array {
            $st['seasons'][] = ['id' => $id, 'label' => $label, 'from' => $from, 'to' => $to, 'file' => $rel];
            return $st;
        });
        if (!$ok) {
            @unlink(__DIR__ . '/../' . $rel);
            throw new RuntimeException('Could not save the settings. Check folder permissions.');
        }
        try { vs_itools_apply_schedule(); } catch (Throwable $e) { error_log('season apply failed: ' . $e->getMessage()); }
        return 'Seasonal logo "' . $label . '" saved.';
    }

    function vs_itools_season_remove(string $id): string {
        $st = vs_itools_state();
        if ($st['season_active'] === $id) throw new RuntimeException('That season is active right now. Remove it after it ends, or change its dates by adding it again later.');
        $file = '';
        $found = false;
        $ok = vs_itools_update(function (array $s) use ($id, &$file, &$found): array {
            foreach ($s['seasons'] as $i => $x) {
                if (($x['id'] ?? '') === $id) { $file = (string)($x['file'] ?? ''); $found = true; unset($s['seasons'][$i]); }
            }
            $s['seasons'] = array_values($s['seasons']);
            return $s;
        });
        if (!$ok || !$found) throw new RuntimeException('Could not remove that seasonal logo.');
        if (strpos($file, 'uploads/site-branding/') === 0 && strpos($file, '..') === false) @unlink(__DIR__ . '/../' . $file);
        return 'Seasonal logo removed.';
    }

    // Idempotent: puts the seasonal logo in place on the first day of a season and brings the normal logo back
    // when it ends. Runs when the owner opens Site Icons; call it from a page the website loads on every visit
    // (after site-branding.php) to make it fully automatic.
    function vs_itools_apply_schedule(): void {
        if (!function_exists('vs_branding_state') || !function_exists('vs_branding_save_state')) return;
        $st = vs_itools_state();
        if (!$st['seasons'] && $st['season_active'] === '') return;
        $today = date('Y-m-d');
        $active = null;
        foreach ($st['seasons'] as $s) {
            if (($s['from'] ?? '') <= $today && $today <= ($s['to'] ?? '')) { $active = $s; break; }
        }
        $state = vs_branding_state();
        $cur = (string)($state['logo'] ?? '');
        if ($active && $st['season_active'] !== $active['id']) {
            if (!is_file(__DIR__ . '/../' . $active['file'])) return;
            $base = $st['season_active'] !== '' ? $st['season_base'] : $cur;
            $state['logo'] = $active['file'];
            $state['notification'] = ['message' => 'The site logo changed for the season "' . $active['label'] . '".', 'created_at' => date(DATE_ATOM)];
            vs_branding_save_state($state);
            vs_itools_update(function (array $x) use ($active, $base): array { $x['season_active'] = $active['id']; $x['season_base'] = $base; return $x; });
        } elseif (!$active && $st['season_active'] !== '') {
            $seasonFile = '';
            foreach ($st['seasons'] as $s) { if (($s['id'] ?? '') === $st['season_active']) $seasonFile = (string)$s['file']; }
            if ($seasonFile !== '' && $cur === $seasonFile && $st['season_base'] !== '') {
                $state['logo'] = $st['season_base'];
                $state['notification'] = ['message' => 'The season ended, so the normal site logo is back.', 'created_at' => date(DATE_ATOM)];
                vs_branding_save_state($state);
            }
            vs_itools_update(function (array $x): array { $x['season_active'] = ''; $x['season_base'] = ''; return $x; });
        }
    }

    // Old logo files (made by the logo / variant / season uploads) that no setting refers to any more.
    function vs_itools_unused_logos(string $currentLogoRel): array {
        $dir = __DIR__ . '/../uploads/site-branding';
        if (!is_dir($dir)) return [];
        $st = vs_itools_state();
        $ref = [$currentLogoRel => true, $st['season_base'] => true];
        foreach ($st['logo_history'] as $x) { if (is_array($x)) $ref[(string)($x['path'] ?? '')] = true; }
        foreach (['logo_light', 'favicon', 'touch', 'icon192', 'icon512'] as $k) { $ref[(string)$st[$k]] = true; }
        foreach ($st['seasons'] as $x) { if (is_array($x)) $ref[(string)($x['file'] ?? '')] = true; }
        $out = [];
        foreach ((array)glob($dir . '/*.png') as $f) {
            $b = basename($f);
            if (!preg_match('/^([0-9a-f]{32}|(logo_light|favicon|touch|icon192|icon512)-[0-9a-f]{16}|season-[0-9a-f]{16})\.png$/', $b)) continue;
            $rel = 'uploads/site-branding/' . $b;
            if (isset($ref[$rel]) || (int)@filemtime($f) > time() - 600) continue;   // in use, or uploaded in the last 10 minutes
            $out[] = $rel;
        }
        return $out;
    }

    function vs_itools_delete_unused_logos(string $currentLogoRel): int {
        $n = 0;
        foreach (vs_itools_unused_logos($currentLogoRel) as $rel) { if (@unlink(__DIR__ . '/../' . $rel)) $n++; }
        return $n;
    }
}