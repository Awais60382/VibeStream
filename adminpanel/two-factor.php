<?php
/**
 * Two-factor sign-in (time-based one-time codes, works with Google Authenticator,
 * Microsoft Authenticator, Authy, 1Password, ...).
 *
 * The profile page uses this to turn two-factor on and off.
 * To make the LOGIN page ask for the code, add this after the password is accepted:
 *
 *   require_once __DIR__ . '/two-factor.php';
 *   if (!empty($user['totp_enabled'])) {                       // $user = the users row that just passed the password check
 *       $_SESSION['vs_2fa_user'] = $user['id'];                // remember who is half signed in, do NOT set AdminID yet
 *       // show a "Enter the 6-digit code" form instead of finishing the login
 *   }
 *   // when that form is posted:
 *   //   if (vs_totp_verify($user['totp_secret'], $_POST['code'])) { ...finish the login... }
 */

if (!function_exists('vs_base32_encode')) {
    function vs_base32_encode(string $bin): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        $len = strlen($bin);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($bin[$i])), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $out;
    }
}

if (!function_exists('vs_base32_decode')) {
    function vs_base32_decode(string $b32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
        $bits = '';
        $len = strlen($b32);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(strpos($alphabet, $b32[$i])), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}

/** A new random secret (32 letters/digits). */
if (!function_exists('vs_totp_secret')) {
    function vs_totp_secret(): string
    {
        return vs_base32_encode(random_bytes(20));
    }
}

if (!function_exists('vs_totp_code')) {
    function vs_totp_code(string $secret, ?int $time = null, int $stepOffset = 0): string
    {
        $counter = intdiv($time ?? time(), 30) + $stepOffset;
        $hash = hash_hmac('sha1', pack('J', $counter), vs_base32_decode($secret), true);
        $pos = ord($hash[19]) & 0x0F;
        $value = unpack('N', substr($hash, $pos, 4))[1] & 0x7FFFFFFF;
        return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}

/** True when $code is the right 6-digit code now (one 30-second step either side is allowed for clock drift). */
if (!function_exists('vs_totp_verify')) {
    function vs_totp_verify(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if ($secret === '' || strlen($code) !== 6) {
            return false;
        }
        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(vs_totp_code($secret, null, $i), $code)) {
                return true;
            }
        }
        return false;
    }
}
