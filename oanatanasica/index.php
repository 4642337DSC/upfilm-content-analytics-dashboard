<?php
// A client's permanent review board on upfilm.ro (source: factory/pages/site_board.php in upfilm-factory).
// Two ways in: a signed-in WordPress administrator (the browser) or the editing PC's key (X-Board-Key).
// Videos and answers live outside public_html, so nothing is reachable without passing this file.

const CLIENT = 'oana-tanasica';
$data = dirname(__DIR__, 3) . '/upfilm-boards/' . CLIENT;
$files = "$data/files";
$api = $_GET['api'] ?? '';

function stop($code, $message) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message]);
    exit;
}

function out($value) {
    header('Content-Type: application/json');
    echo json_encode($value, JSON_UNESCAPED_UNICODE);
    exit;
}

function good_name($name) {
    return is_string($name) && preg_match('#^(frames/)?[A-Za-z0-9_-][A-Za-z0-9_.-]{0,100}\.(mp4|jpg|json|html)$#', $name)
        && strpos($name, '..') === false;
}

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store');
header('X-LiteSpeed-Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

$pc = false;
if (isset($_SERVER['HTTP_X_BOARD_KEY'])) {
    $hash = is_file("$data/key.sha256") ? trim(file_get_contents("$data/key.sha256")) : '';
    if ($hash === '' || !hash_equals($hash, hash('sha256', $_SERVER['HTTP_X_BOARD_KEY']))) {
        stop(403, 'bad key');
    }
    $pc = true;
} else {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/wp-load.php';
    if (!is_user_logged_in()) {
        if ($api !== '' || isset($_GET['f'])) {
            stop(401, 'signed out');
        }
        header('Location: ' . wp_login_url(home_url('/clients/' . basename(__DIR__) . '/')));
        exit;
    }
    if (!current_user_can('manage_options')) {
        stop(403, 'this board is for the administrator');
    }
}

// ---- the board's files ----
function send($path) {
    $types = ['mp4' => 'video/mp4', 'jpg' => 'image/jpeg', 'json' => 'application/json', 'html' => 'text/html; charset=utf-8'];
    $size = filesize($path);
    $from = 0;
    $to = $size - 1;
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: ' . $types[pathinfo($path, PATHINFO_EXTENSION)]);
    header('Accept-Ranges: bytes');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $from = max(0, $size - (int)$m[2]);
        } else {
            $from = (int)$m[1];
            if ($m[2] !== '') {
                $to = min($to, (int)$m[2]);
            }
        }
        if ($from > $to) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $from-$to/$size");
    }
    header('Content-Length: ' . ($to - $from + 1));
    $h = fopen($path, 'rb');
    fseek($h, $from);
    for ($left = $to - $from + 1; $left > 0 && !feof($h); $left -= strlen($chunk)) {
        $chunk = fread($h, min(262144, $left));
        echo $chunk;
        flush();
    }
    fclose($h);
    exit;
}

if (isset($_GET['f'])) {
    $name = $_GET['f'];
    if (!good_name($name) || !is_file("$files/$name")) {
        stop(404, 'no such file');
    }
    send("$files/$name");
}

if ($api === 'board') {
    if (!is_file("$files/board.json")) {
        out(['round' => '', 'videos' => []]);
    }
    send("$files/board.json");
}

// ---- answers and comments ----
function state($data) {
    $s = is_file("$data/state.json") ? json_decode(file_get_contents("$data/state.json"), true) : null;
    return ['answers' => $s['answers'] ?? [], 'comments' => $s['comments'] ?? []];
}

if ($api === 'state') {
    $s = state($data);
    out(['answers' => (object)$s['answers'], 'comments' => (object)$s['comments']]);
}

if ($api === 'write') {
    // the custom header cannot be sent by another site's form, so a press can only come from this page or the PC
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (!$pc && ($_SERVER['HTTP_X_BOARD_PAGE'] ?? '') !== '1')) {
        stop(400, 'bad request');
    }
    $body = file_get_contents('php://input', false, null, 0, 300001);
    $in = strlen($body) <= 300000 ? json_decode($body, true) : null;
    $c = $in['c'] ?? '';
    $id = $in['id'] ?? '';
    if (!in_array($c, ['answers', 'comments'], true) || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', (string)$id)
        || !array_key_exists('data', $in) || ($in['data'] !== null && !is_array($in['data']))) {
        stop(400, 'bad request');
    }
    if (!is_dir($data) && !mkdir($data, 0700, true)) {
        stop(500, 'cannot create the data folder');
    }
    $lock = fopen("$data/state.lock", 'c');
    flock($lock, LOCK_EX);
    $s = state($data);
    if ($c === 'answers' && empty($in['merge']) && isset($in['data']['choice'])) {   // a button: when, by the server's clock
        $in['data']['at'] = gmdate('c');
        file_put_contents("$data/clicks.log", json_encode(['id' => $id] + $in['data'], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    }
    if ($in['data'] === null) {
        unset($s[$c][$id]);
    } elseif (!empty($in['merge'])) {
        if (!isset($s[$c][$id])) {
            stop(404, 'no such row');
        }
        $s[$c][$id] = array_merge($s[$c][$id], $in['data']);
    } else {
        $s[$c][$id] = $in['data'];
    }
    $json = json_encode($s, JSON_UNESCAPED_UNICODE);
    if ($json === false || file_put_contents("$data/state.tmp", $json) !== strlen($json)
        || !rename("$data/state.tmp", "$data/state.json")) {
        stop(500, 'could not save');
    }
    flock($lock, LOCK_UN);
    out(['ok' => true]);
}

// ---- the PC only: publishing ----
if (in_array($api, ['files', 'upload', 'remove'], true)) {
    if (!$pc) {
        stop(403, 'for the editing PC');
    }
    if (!is_dir("$files/frames") && !mkdir("$files/frames", 0700, true)) {
        stop(500, 'cannot create the data folder');
    }
    if ($api === 'files') {
        $list = [];
        foreach (array_merge(glob("$files/*"), glob("$files/frames/*")) as $p) {
            $name = substr($p, strlen($files) + 1);
            if (is_file($p) && good_name($name)) {
                $list[$name] = sha1_file($p);
            }
        }
        out(['files' => (object)$list]);
    }
    $name = $_GET['name'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !good_name($name)) {
        stop(400, 'bad request');
    }
    if ($api === 'remove') {
        if (is_file("$files/$name")) {
            unlink("$files/$name");
        }
        out(['ok' => true]);
    }
    $in = fopen('php://input', 'rb');
    $part = fopen("$files/$name.part", 'wb');
    stream_copy_to_stream($in, $part);
    fclose($part);
    if (sha1_file("$files/$name.part") !== ($_SERVER['HTTP_X_SHA1'] ?? '')) {
        unlink("$files/$name.part");
        stop(400, 'the upload arrived incomplete');
    }
    rename("$files/$name.part", "$files/$name");
    out(['ok' => true]);
}

if ($api !== '') {
    stop(404, 'unknown request');
}

// ---- the page ----
if (is_file("$files/index.html")) {
    send("$files/index.html");
}
header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>Review board</title><p style="font:16px system-ui;padding:24px">Nothing to review yet.</p>';
