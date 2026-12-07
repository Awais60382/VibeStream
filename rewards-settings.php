<?php
/**
 * Editable rewards settings (upload cap, daily quests, quest bonus), stored in backups/rewards-settings.json.
 * Put this file in the site root, next to premium-store.php. premium-store.php reads it (see the paste-in change).
 * Edit the values on the owner page: adminpanel/rewards-settings.php
 */

const VS_RS_DEFAULTS = [
    'upload_cap'  => 5,
    'quest_bonus' => 5,
    'quests' => [
        'watch'   => ['cap' => 3, 'points' => 2],
        'like'    => ['cap' => 3, 'points' => 1],
        'comment' => ['cap' => 1, 'points' => 3],
    ],
];

function vs_rewards_settings_file(): string
{
    return __DIR__ . '/backups/rewards-settings.json';
}

function vs_rs_int($value, int $min, int $max, int $default): int
{
    if (!is_numeric($value)) {
        return $default;
    }
    return max($min, min($max, (int)$value));
}

/** Current settings: the saved values, with every number kept inside a safe range (falls back to the defaults). */
function vs_rewards_settings(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $out = VS_RS_DEFAULTS;
    $file = vs_rewards_settings_file();
    $saved = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (is_array($saved)) {
        $out['upload_cap']  = vs_rs_int($saved['upload_cap'] ?? null, 1, 50, $out['upload_cap']);
        $out['quest_bonus'] = vs_rs_int($saved['quest_bonus'] ?? null, 0, 100, $out['quest_bonus']);
        foreach (VS_RS_DEFAULTS['quests'] as $name => $def) {
            $q = is_array($saved['quests'][$name] ?? null) ? $saved['quests'][$name] : [];
            $out['quests'][$name] = [
                'cap'    => vs_rs_int($q['cap'] ?? null, 1, 20, $def['cap']),
                'points' => vs_rs_int($q['points'] ?? null, 0, 50, $def['points']),
            ];
        }
    }
    $cache = $out;
    return $out;
}

/** Saves new settings. Returns an error message, or null on success. */
function vs_rewards_settings_save(array $input): ?string
{
    $new = [
        'upload_cap'  => vs_rs_int($input['upload_cap'] ?? null, 1, 50, VS_RS_DEFAULTS['upload_cap']),
        'quest_bonus' => vs_rs_int($input['quest_bonus'] ?? null, 0, 100, VS_RS_DEFAULTS['quest_bonus']),
        'quests'      => [],
    ];
    foreach (VS_RS_DEFAULTS['quests'] as $name => $def) {
        $new['quests'][$name] = [
            'cap'    => vs_rs_int($input[$name . '_cap'] ?? null, 1, 20, $def['cap']),
            'points' => vs_rs_int($input[$name . '_points'] ?? null, 0, 50, $def['points']),
        ];
    }
    $file = vs_rewards_settings_file();
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return 'Could not create the backups folder.';
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    if (@file_put_contents($file, json_encode($new, JSON_PRETTY_PRINT), LOCK_EX) === false) {
        return 'Could not save the settings file. Check that the backups folder is writable.';
    }
    return null;
}
