<?php
/**
 * Update Pixiv stats (likes, bookmarks, views) in an existing CSV
 * using in-place byte edits. No full rewrite, no re-quoting, no reordering.
 * Monotonic: values only go UP. Never reduced.
 * Cooldown: 15s since last CSV modification.
 * Lock: one updater at a time.
 */

// ini_set('display_errors', 1);
// ini_set('display_startup_errors', 1);
// error_reporting(E_ALL);

set_time_limit(0);

const COOLDOWN_SECONDS = 15;

function fetchArtworkStats($artId) {
    $url = "https://www.pixiv.net/ajax/illust/{$artId}";

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
            'Referer: https://www.pixiv.net/'
        ]
    ]);
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $httpCode !== 200) return null;

    $data = json_decode($resp, true);
    if (!is_array($data) || !empty($data['error'])) return null;

    $body = $data['body'] ?? null;
    if (!is_array($body)) return null;

    $hasLikes     = isset($body['likeCount'])     && is_numeric($body['likeCount']);
    $hasBookmarks = isset($body['bookmarkCount']) && is_numeric($body['bookmarkCount']);
    $hasViews     = isset($body['viewCount'])     && is_numeric($body['viewCount']);

    if (!$hasLikes && !$hasBookmarks && !$hasViews) return null;

    return [
        'likes'     => $hasLikes     ? (int)$body['likeCount']     : null,
        'bookmarks' => $hasBookmarks ? (int)$body['bookmarkCount'] : null,
        'views'     => $hasViews     ? (int)$body['viewCount']     : null,
    ];
}

function send429($waitSeconds, $message) {
    http_response_code(429);
    header('Content-Type: text/plain; charset=utf-8');
    header('Retry-After: ' . max(1, (int)$waitSeconds));
    die($message . "\n");
}

/**
 * Split a single CSV line into fields, returning [startByte, endByte) offsets
 * for each field *inside* the line (excluding the trailing delimiter).
 * Handles RFC-4180 quoting ("" escapes, quoted commas, quoted newlines are
 * expected NOT to occur because we split on physical lines, but quoted commas
 * and quoted quotes are handled).
 *
 * Returns array of ['start' => int, 'end' => int, 'quoted' => bool].
 */
function splitCsvLine($line) {
    $fields = [];
    $len = strlen($line);
    $i = 0;

    while ($i <= $len) {
        $start = $i;
        $quoted = false;

        // Skip nothing; field starts at $i
        if ($i < $len && $line[$i] === '"') {
            $quoted = true;
            $i++;
            // Scan to closing quote (handling "")
            while ($i < $len) {
                if ($line[$i] === '"') {
                    if ($i + 1 < $len && $line[$i + 1] === '"') {
                        $i += 2;
                        continue;
                    } else {
                        $i++; // consume closing quote
                        break;
                    }
                }
                $i++;
            }
            // Field ends here; any trailing content before comma is ignored/rare
            $end = $i;
        } else {
            while ($i < $len && $line[$i] !== ',') {
                $i++;
            }
            $end = $i;
        }

        $fields[] = ['start' => $start, 'end' => $end, 'quoted' => $quoted];

        if ($i < $len && $line[$i] === ',') {
            $i++; // consume comma and move to next field
            continue;
        }
        break;
    }

    return $fields;
}

/**
 * Read the raw field value from line given offsets (unquoting if needed).
 */
function readFieldValue($line, $field) {
    $raw = substr($line, $field['start'], $field['end'] - $field['start']);
    if (!$field['quoted']) return $raw;
    // Strip surrounding quotes and unescape "" -> "
    if (strlen($raw) >= 2 && $raw[0] === '"' && substr($raw, -1) === '"') {
        $inner = substr($raw, 1, -1);
        return str_replace('""', '"', $inner);
    }
    return $raw;
}

/**
 * Build the replacement text for a numeric field (no quoting needed).
 */
function numericFieldText($value) {
    return (string)(int)$value;
}

// ---------- Validate params ----------
$csvPath = $_GET['csv'] ?? '';
if ($csvPath === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    die("Missing required 'csv' parameter.\n");
}

if (!empty($_SERVER['DOCUMENT_ROOT'])) {
    $docroot = rtrim($_SERVER['DOCUMENT_ROOT'], '/');
    if ($csvPath[0] !== '/') {
        $csvPath = $docroot . '/' . ltrim($csvPath, '/');
    } elseif (!is_file($csvPath)) {
        $alt = $docroot . '/' . ltrim($csvPath, '/');
        if (is_file($alt)) $csvPath = $alt;
    }
}

if (!preg_match('/\.csv$/i', $csvPath)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    die("'csv' must point to a .csv file.\n");
}
if (!is_file($csvPath) || !is_readable($csvPath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    die("CSV file not found or not readable: {$csvPath}\n");
}

// ---------- Concurrency lock ----------
$lockPath = $csvPath . '.lock';
$lockFh = @fopen($lockPath, 'c');
if ($lockFh === false) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    die("Could not open lock file: {$lockPath}\n");
}

if (!flock($lockFh, LOCK_EX | LOCK_NB)) {
    fclose($lockFh);
    send429(COOLDOWN_SECONDS, "Another update is already in progress. Try again shortly.");
}

// ---------- Cooldown check ----------
clearstatcache(true, $csvPath);
$mtime = @filemtime($csvPath);
if ($mtime !== false) {
    $age = time() - $mtime;
    if ($age >= 0 && $age < COOLDOWN_SECONDS) {
        $wait = COOLDOWN_SECONDS - $age;
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        send429($wait, "Cooldown active: CSV was modified {$age}s ago. Wait {$wait}s before retrying.");
    }
}

$singleId = null;
if (isset($_GET['id']) && $_GET['id'] !== '') {
    if (!preg_match('/^\d+$/', $_GET['id'])) {
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        die("Invalid 'id' parameter. Must be numeric.\n");
    }
    $singleId = $_GET['id'];
}

// ---------- Read the whole CSV as raw bytes ----------
$raw = file_get_contents($csvPath);
if ($raw === false) {
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    die("Could not read CSV: {$csvPath}\n");
}

// Split into physical lines while preserving line endings.
// We'll re-emit the original raw bytes with only the target field spans replaced.
$lines = preg_split('/(\r\n|\n|\r)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE);
// $lines alternates: line, eol, line, eol, ... ; last element may be empty.

// Locate header line (first non-empty line)
$headerLineIdx = null;
for ($i = 0; $i < count($lines); $i++) {
    if ($lines[$i] !== '' && !preg_match('/^(\r\n|\n|\r)$/', $lines[$i])) {
        $headerLineIdx = $i;
        break;
    }
}
if ($headerLineIdx === null) {
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    die("CSV is empty.\n");
}

$headerLine = $lines[$headerLineIdx];
$headerFields = splitCsvLine($headerLine);
$headerNames = [];
foreach ($headerFields as $idx => $f) {
    $headerNames[$idx] = strtolower(trim(readFieldValue($headerLine, $f)));
}

$colIndex = [];
foreach ($headerNames as $idx => $name) {
    $colIndex[$name] = $idx;
}

foreach (['id', 'likes', 'bookmarks', 'views'] as $needed) {
    if (!isset($colIndex[$needed])) {
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        die("CSV is missing required column: {$needed}\n");
    }
}

// ---------- Pre-fetch stats ----------
$statsCache = []; // artId => stats|null

if ($singleId !== null) {
    $statsCache[$singleId] = fetchArtworkStats($singleId);
    if ($statsCache[$singleId] === null) {
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        http_response_code(502);
        header('Content-Type: text/plain; charset=utf-8');
        die("Failed to fetch stats for artwork {$singleId} (private/restricted/unavailable). CSV left unchanged.\n");
    }
}

// ---------- Walk data lines and collect in-place edits ----------
$updated = 0;
$skipped = 0;
$unchanged = 0;
$errors  = [];
$matchedAny = false;
$dataRecords = 0;
$lineCount = 0;

// We modify $lines[...] in place. Only the value substring inside the line changes.
for ($i = $headerLineIdx + 1; $i < count($lines); $i++) {
    $line = $lines[$i];
    if ($line === '' || preg_match('/^(\r\n|\n|\r)$/', $line)) {
        continue; // blank line or pure EOL
    }
    $lineCount++;
    $dataRecords++;

    $fields = splitCsvLine($line);
    if (count($fields) <= $colIndex['id']) {
        // Malformed line; leave untouched
        $skipped++;
        continue;
    }

    $idVal = trim(readFieldValue($line, $fields[$colIndex['id']]));
    if ($idVal === '' || !preg_match('/^\d+$/', $idVal)) {
        $skipped++;
        continue;
    }

    // Decide whether this line is a target
    $isTarget = false;
    if ($singleId !== null) {
        $isTarget = ($idVal === $singleId);
    } else {
        $isTarget = true;
    }
    if (!$isTarget) continue;

    // Get stats (single-id cached; full mode fetch per id)
    if (!isset($statsCache[$idVal])) {
        $statsCache[$idVal] = fetchArtworkStats($idVal);
        usleep(500000);
    }
    $stats = $statsCache[$idVal];
    if ($stats === null) {
        $errors[] = $idVal;
        $skipped++;
        continue;
    }

    // Collect edits as [offsetStartInLine, offsetEndInLine, replacementString]
    // and apply from right to left so earlier offsets stay valid.
    $edits = [];
    $anyChange = false;

    foreach (['likes', 'bookmarks', 'views'] as $col) {
        $newVal = $stats[$col];
        if ($newVal === null) continue;

        $colIdx = $colIndex[$col];
        if (!isset($fields[$colIdx])) continue;

        $field = $fields[$colIdx];
        $oldVal = trim(readFieldValue($line, $field));
        $oldNum = (int)$oldVal;
        $newNum = (int)$newVal;

        // Monotonic: only write if strictly greater
        if ($newNum > $oldNum) {
            $newText = numericFieldText($newNum);
            // If the original field was quoted, keep it quoted for consistency.
            if ($field['quoted']) {
                $newText = '"' . $newText . '"';
            }
            $edits[] = [$field['start'], $field['end'], $newText];
            $anyChange = true;
        }
    }

    if ($anyChange) {
        // Apply edits right-to-left
        usort($edits, function($a, $b) { return $b[0] <=> $a[0]; });
        foreach ($edits as $e) {
            $line = substr($line, 0, $e[0]) . $e[2] . substr($line, $e[1]);
        }
        $lines[$i] = $line;
        $updated++;
        $matchedAny = true;
    } else {
        $unchanged++;
        if ($singleId !== null) $matchedAny = true; // row found but no numeric increase
    }
}

if ($singleId !== null && !$matchedAny) {
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    die("No row in CSV matched id {$singleId}.\n");
}

// ---------- Reassemble raw bytes from $lines (unchanged except edited lines) ----------
$newRaw = implode('', $lines);

// Safety: record count must be identical
if ($dataRecords !== $lineCount) {
    // impossible by construction but guard
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    die("Internal count mismatch. Aborting.\n");
}

// If nothing changed, don't touch the file (except cooldown)
if ($updated > 0) {
    // Atomic write: write to .tmp then rename
    $tmpPath = $csvPath . '.tmp';
    $written = file_put_contents($tmpPath, $newRaw, LOCK_EX);
    if ($written === false) {
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        die("Could not write temp file: {$tmpPath}\n");
    }

    // Verify byte-for-byte: length must match (only digit substitutions expected;
    // but number width can change, so just verify it re-reads as same record count)
    $check = file_get_contents($tmpPath);
    if ($check === false || $check === '') {
        @unlink($tmpPath);
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        die("Temp file verification failed.\n");
    }

    // Quick structural check: number of physical lines must be identical
    $origLineCount = substr_count($raw, "\n");
    $newLineCount  = substr_count($check, "\n");
    if ($origLineCount !== $newLineCount) {
        @unlink($tmpPath);
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        die("Line count changed ({$origLineCount} -> {$newLineCount}). Aborting to protect CSV.\n");
    }

    if (!rename($tmpPath, $csvPath)) {
        @unlink($tmpPath);
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        die("Could not replace CSV: {$csvPath}\n");
    }
    @touch($csvPath);
}

flock($lockFh, LOCK_UN);
fclose($lockFh);

// ---------- Report ----------
header('Content-Type: text/plain; charset=utf-8');
echo "Updated: {$updated} row(s)\n";
echo "Unchanged: {$unchanged} row(s)\n";
echo "Skipped: {$skipped} row(s)\n";
echo "Data records scanned: {$dataRecords}\n";
if (!empty($errors)) {
    echo "Failed to fetch (" . count($errors) . "): " . implode(', ', $errors) . "\n";
}
echo "CSV written: {$csvPath}\n";