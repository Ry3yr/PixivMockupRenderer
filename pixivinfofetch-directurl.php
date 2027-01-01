<?php
/**
 * Export Pixiv user artworks to CSV — web only
 * Fields: imagename, id, publish_date, tags, likes, bookmarks, views, user_id, irl_filename
 *
 * Usage:
 *   http://yourhost/pixiv_export.php?link=https://www.pixiv.net/users/115969453&irl_filename=my_file.jpg
 *   http://yourhost/pixiv_export.php?link=https://www.pixiv.net/en/users/115969453&irl_filename=my_file.jpg
 *   http://yourhost/pixiv_export.php?link=115969453&irl_filename=my_file.jpg
 *   http://yourhost/pixiv_export.php?link=https://www.pixiv.net/artworks/123456789&irl_filename=my_file.jpg
 *
 * Optional params:
 *   limit=N       — only fetch the first N artworks (user mode only)
 *   download=1    — force CSV download instead of inline display
 */

set_time_limit(0);

/**
 * Extract a numeric ID from a Pixiv link or a raw numeric string.
 * Supports:
 *   - https://www.pixiv.net/users/123456
 *   - https://www.pixiv.net/en/users/123456
 *   - https://www.pixiv.net/artworks/123456
 *   - https://www.pixiv.net/en/artworks/123456
 *   - 123456
 *
 * Returns ['type' => 'user'|'artwork', 'id' => '123456'] or null.
 */
function parsePixivLink($input) {
    $input = trim($input);

    // Raw numeric ID → assume user
    if (preg_match('/^\d+$/', $input)) {
        return ['type' => 'user', 'id' => $input];
    }

    // User profile URL
    if (preg_match('#pixiv\.net/(?:[a-z]{2}/)?users/(\d+)#i', $input, $m)) {
        return ['type' => 'user', 'id' => $m[1]];
    }

    // Artwork URL
    if (preg_match('#pixiv\.net/(?:[a-z]{2}/)?artworks/(\d+)#i', $input, $m)) {
        return ['type' => 'artwork', 'id' => $m[1]];
    }

    return null;
}

function getArtworkIds($userId) {
    $apiUrl = "https://www.pixiv.net/ajax/user/{$userId}/profile/all?useid={$userId}";

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $apiUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
            'Referer: https://www.pixiv.net/'
        ]
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    $ids = [];

    foreach (['illusts', 'manga'] as $type) {
        if (isset($data['body'][$type]) && is_array($data['body'][$type])) {
            $ids = array_merge($ids, array_keys($data['body'][$type]));
        }
    }

    return empty($ids) ? null : $ids;
}

function getArtworkDetail($artId) {
    $detailUrl = "https://www.pixiv.net/ajax/illust/{$artId}";

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $detailUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
            'Referer: https://www.pixiv.net/'
        ]
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);

    $detail = json_decode($resp, true);
    return $detail['body'] ?? null;
}

function buildRow($body, $userId, $artId, $irlFilename) {
    $tags = [];

    if (isset($body['tags']) && is_array($body['tags'])) {
        $rawTags = [];
        if (isset($body['tags']['tags']) && is_array($body['tags']['tags'])) {
            $rawTags = $body['tags']['tags'];
        } else {
            $rawTags = $body['tags'];
        }

        foreach ($rawTags as $tag) {
            $tags[] = is_array($tag) ? ($tag['tag'] ?? '') : $tag;
        }
    }

    return [
        $body['title'] ?? '',           // imagename
        $body['id'] ?? $artId,          // id
        $body['createDate'] ?? '',      // publish_date
        implode('; ', $tags),           // tags
        $body['likeCount'] ?? 0,        // likes
        $body['bookmarkCount'] ?? 0,    // bookmarks
        $body['viewCount'] ?? 0,        // views
        $body['userId'] ?? $userId,     // user_id
        $irlFilename,                   // irl_filename
    ];
}

// ---------- Read querystring params ----------
$link = $_GET['link'] ?? '';
if ($link === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    die("Missing required 'link' parameter. Provide a Pixiv user/artwork URL or a numeric user ID.\n");
}

$parsed = parsePixivLink($link);
if ($parsed === null) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    die("Invalid 'link' parameter. Must be a Pixiv user URL, artwork URL, or numeric ID.\n");
}

$linkType = $parsed['type'];
$targetId = $parsed['id'];

$irlFilename = $_GET['irl_filename'] ?? '';
if ($irlFilename === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    die("Missing required 'irl_filename' parameter.\n");
}

$limit = null;
if (isset($_GET['limit']) && $_GET['limit'] !== '') {
    if (!preg_match('/^\d+$/', $_GET['limit'])) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        die("Invalid limit parameter. Must be numeric.\n");
    }
    $limit = (int)$_GET['limit'];
}

$download = true;
if (isset($_GET['download']) && $_GET['download'] === '0') {
    $download = false;
}

// ---------- Fetch artwork list ----------
$artworkIds = [];

if ($linkType === 'artwork') {
    // Single artwork link — just that one
    $artworkIds = [$targetId];
} else {
    // User profile link — fetch all their artworks
    $artworkIds = getArtworkIds($targetId);
    if ($artworkIds === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        die("No artworks found for user {$targetId}.\n");
    }
    if ($limit !== null) {
        $artworkIds = array_slice($artworkIds, 0, $limit);
    }
}

// ---------- Build CSV into memory ----------
$csv = fopen('php://memory', 'w+');
fputcsv($csv, ['imagename', 'id', 'publish_date', 'tags', 'likes', 'bookmarks', 'views', 'user_id', 'irl_filename']);

foreach ($artworkIds as $artId) {
    $body = getArtworkDetail($artId);
    if ($body === null) {
        continue;
    }
    fputcsv($csv, buildRow($body, $targetId, $artId, $irlFilename));
    usleep(500000);
}

rewind($csv);
$csvContent = stream_get_contents($csv);
fclose($csv);

$filename = "pixiv_{$targetId}_" . date('Ymd_His') . ".csv";

// ---------- If download=1: send as attachment ----------
if ($download) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($csvContent));
    echo $csvContent;
    exit;
}

// ---------- Inline-only mode: render as HTML ----------
header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Pixiv CSV</title>';
echo '<style>body{font-family:monospace;padding:20px;}pre{background:#f5f5f5;padding:12px;border-radius:6px;overflow:auto;white-space:pre-wrap;word-break:break-word;}a.btn{display:inline-block;margin-bottom:12px;padding:8px 14px;background:#4CAF50;color:#fff;text-decoration:none;border-radius:4px;}</style>';
echo '</head><body>';
$query = 'link=' . urlencode($link) . '&irl_filename=' . urlencode($irlFilename) . ($limit !== null ? '&limit=' . $limit : '') . '&download=1';
echo '<a class="btn" href="?' . htmlspecialchars($query) . '">Download CSV</a>';
echo '<h3>Pixiv CSV — ' . htmlspecialchars($linkType) . ' ' . htmlspecialchars($targetId) . ' — irl_filename: ' . htmlspecialchars($irlFilename) . ($limit !== null ? " (limit {$limit})" : '') . '</h3>';
echo '<pre>' . htmlspecialchars($csvContent) . '</pre>';
echo '</body></html>';
?>