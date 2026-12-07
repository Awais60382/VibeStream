<?php
/**
 * youtube-api.php  (site root, next to live.php and live-api.php)
 * Small server-side helper for the YouTube Data API v3. The key is read from the
 * YOUTUBE_API_KEY environment variable or youtube-config.php and never reaches the browser.
 */

/** Remembers why the last YouTube call failed, so the UI can show a real reason. */
function vs_yt_error(?string $set = null): string
{
    static $last = '';
    if ($set !== null) {
        $last = $set;
    }
    return $last;
}

function vs_yt_key(): string
{
    $env = getenv('YOUTUBE_API_KEY');
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    $cfg = @include __DIR__ . '/youtube-config.php';
    return is_array($cfg) ? trim((string)($cfg['api_key'] ?? '')) : '';
}

function vs_yt_video_id(string $url): string
{
    if (preg_match('#(?:youtu\.be/|youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/|live/))([A-Za-z0-9_-]{11})#i', $url, $m)) {
        return $m[1];
    }
    return '';
}

/** GET a URL and decode JSON; null on any failure (reason via vs_yt_error()). */
function vs_yt_http(string $url): ?array
{
    $body = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false];
        // XAMPP on Windows often has no CA bundle: use a cacert.pem placed next to this file if there is one.
        if (is_file(__DIR__ . '/cacert.pem')) {
            $opts[CURLOPT_CAINFO] = __DIR__ . '/cacert.pem';
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            error_log('youtube-api.php curl: ' . $err);
            $hint = stripos($err, 'certificate') !== false
                ? ' (PHP has no CA certificate bundle: download cacert.pem from curl.se/docs/caextract.html, save it next to youtube-api.php or set curl.cainfo in php.ini, then restart Apache.)'
                : '';
            vs_yt_error('This server could not reach YouTube: ' . $err . $hint);
        }
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            vs_yt_error('This server could not reach YouTube. Enable the curl extension (extension=curl) or allow_url_fopen in php.ini and restart Apache.');
        }
    }
    if (!is_string($body) || $body === '') {
        if (vs_yt_error() === '') {
            vs_yt_error('YouTube returned an empty response.');
        }
        return null;
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        vs_yt_error('YouTube returned an unreadable response.');
        return null;
    }
    if (isset($data['error'])) {
        $msg = (string)($data['error']['message'] ?? 'API error');
        $reason = (string)($data['error']['errors'][0]['reason'] ?? '');
        error_log('youtube-api.php: ' . $msg);
        vs_yt_error('YouTube API said: ' . $msg . ($reason !== '' ? ' [' . $reason . ']' : ''));
        return null;
    }
    return $data;
}

/**
 * Details for one video / live stream, cached briefly to save API quota.
 * Returns title, description, channel, thumbnail, live_status (live|upcoming|none),
 * concurrent_viewers, views, likes, actual_start, scheduled_start; or null.
 */
function vs_yt_video_details(string $videoId, int $ttl = 45): ?array
{
    vs_yt_error('');
    if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $videoId)) {
        vs_yt_error('That is not a valid YouTube video ID.');
        return null;
    }
    $key = vs_yt_key();
    if ($key === '') {
        vs_yt_error('No YouTube API key found. Create youtube-config.php next to this file containing: <?php return ["api_key" => "YOUR_KEY"];');
        return null;
    }
    $dir = __DIR__ . '/cache/yt';
    $file = $dir . '/' . $videoId . '.json';
    if (is_file($file) && (time() - (int)@filemtime($file)) < $ttl) {
        $cached = json_decode((string)@file_get_contents($file), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $data = vs_yt_http(
        'https://www.googleapis.com/youtube/v3/videos?part=snippet,liveStreamingDetails,statistics&id='
        . rawurlencode($videoId) . '&key=' . rawurlencode($key)
    );
    if ($data === null) {
        return null;
    }
    $item = $data['items'][0] ?? null;
    if (!is_array($item)) {
        vs_yt_error('YouTube found no video with that ID. It may be private, deleted, or the live stream has not been created yet.');
        return null;
    }
    $sn = $item['snippet'] ?? [];
    $ld = $item['liveStreamingDetails'] ?? [];
    $st = $item['statistics'] ?? [];
    $thumbs = $sn['thumbnails'] ?? [];
    $thumb = (string)($thumbs['maxres']['url'] ?? $thumbs['high']['url'] ?? $thumbs['medium']['url'] ?? $thumbs['default']['url'] ?? '');
    $result = [
        'id' => $videoId,
        'title' => (string)($sn['title'] ?? ''),
        'description' => (string)($sn['description'] ?? ''),
        'channel' => (string)($sn['channelTitle'] ?? ''),
        'thumbnail' => $thumb,
        'live_status' => (string)($sn['liveBroadcastContent'] ?? 'none'),
        'concurrent_viewers' => isset($ld['concurrentViewers']) ? (int)$ld['concurrentViewers'] : null,
        'views' => isset($st['viewCount']) ? (int)$st['viewCount'] : null,
        'likes' => isset($st['likeCount']) ? (int)$st['likeCount'] : null,
        'actual_start' => (string)($ld['actualStartTime'] ?? ''),
        'scheduled_start' => (string)($ld['scheduledStartTime'] ?? ''),
    ];
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($file, json_encode($result), LOCK_EX);
    return $result;
}