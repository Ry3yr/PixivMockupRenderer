<?php
// Adds one CSV line under the header and saves the matching image.
// /artbackup is relative to the web root, as in the stats updater.
define('DEST', rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/artbackup');
define('CSV', DEST . '/pixiv_render/pixiv_matched.csv');
const COLS = 9;
const EXTS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

function add_entry(): string
{
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') throw new Exception('Cross-site request refused.');

    $line = trim($_POST['line'] ?? '');
    if ($line === '') throw new Exception('No line given (or the upload exceeded post_max_size).');
    if (preg_match('/[\r\n\0]/', $line)) throw new Exception('Paste a single line only.');
    if (!preg_match('//u', $line)) throw new Exception('Line is not valid UTF-8.');

    // Parsed only to check it. The original bytes are what get written.
    $fields = str_getcsv($line, ',', '"', '');
    if (count($fields) !== COLS) throw new Exception('Expected ' . COLS . ' fields, got ' . count($fields) . '.');

    $img = $_FILES['img'] ?? null;
    if (!$img || $img['error'] !== UPLOAD_ERR_OK) throw new Exception('Image upload failed, code ' . ($img['error'] ?? 'none') . '.');
    if (getimagesize($img['tmp_name']) === false) throw new Exception('That file is not an image.');

    // Save under irl_filename (last column). If it is empty, use the uploaded name and add it to the line.
    $name = $fields[COLS - 1];
    if ($name === '') {
        $name = $img['name'];
        if (strpbrk($name, ',"') !== false) throw new Exception('Rename the image: no commas or quotes.');
        $line .= $name;
    }
    if (preg_match('#[/\\\\\x00-\x1f]#', $name) || $name[0] === '.') throw new Exception('Bad filename.');
    if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), EXTS, true)) throw new Exception('Filename needs an image extension.');

    if (!is_file(CSV)) throw new Exception('CSV not found at ' . CSV);
    $lock = fopen(CSV . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new Exception('Could not lock the CSV.');

    $target = DEST . '/' . $name;
    if (file_exists($target)) throw new Exception("$name already exists, nothing changed.");

    $raw = file_get_contents(CSV);
    if ($raw === false) throw new Exception('Could not read the CSV.');
    $nl = strpos($raw, "\n");
    if ($nl === false) throw new Exception('CSV has no header line.');
    $eol = ($nl > 0 && $raw[$nl - 1] === "\r") ? "\r\n" : "\n";

    // Splice in hex: 2 hex chars per byte, cut right after the header's newline.
    $hex = bin2hex($raw);
    $cut = ($nl + 1) * 2;
    $new = hex2bin(substr($hex, 0, $cut) . bin2hex($line . $eol) . substr($hex, $cut));

    // Backup, write a temp file, save the image, then swap the CSV in.
    if (!copy(CSV, CSV . '.bak')) throw new Exception('Could not back up the CSV.');
    $tmp = CSV . '.tmp';
    if (file_put_contents($tmp, $new) !== strlen($new)) throw new Exception('Could not write the temp CSV.');
    chmod($tmp, fileperms(CSV) & 0777);

    if (!move_uploaded_file($img['tmp_name'], $target)) throw new Exception('Could not save the image.');
    if (!rename($tmp, CSV)) {
        unlink($target);
        throw new Exception('Could not replace the CSV.');
    }
    return "Added $name";
}

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try { $msg = add_entry(); }
    catch (Exception $e) { http_response_code(400); $msg = 'Error: ' . $e->getMessage(); }
}
?>
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Add art</title>
<p><?= htmlspecialchars($msg) ?></p>
<form method="post" enctype="multipart/form-data" accept-charset="utf-8">
  <p><textarea name="line" rows="4" style="width:100%" required placeholder="imagename,id,publish_date,tags,likes,bookmarks,views,user_id,irl_filename"></textarea></p>
  <p><input type="file" name="img" accept="image/*" required></p>
  <button>Add</button>
</form>