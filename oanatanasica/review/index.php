<?php
// A client's permanent review board on upfilm.ro (source: factory/pages/site_board.php in upfilm-factory).
// Ways in: a signed-in WordPress administrator (the browser), the editing PC's key (X-Board-Key), and, on a board
// made for a client, a secret link (?k=...) which may only look, comment and press Rework / Accept.
// Videos and answers live outside public_html, so nothing is reachable without passing this file.

const CLIENT = 'oana-tanasica-client';
// the PC key's sha256, written in when the page is made; a key.sha256 in the data folder overrides it
const KEY_HASH = '006e2af6156b6e34ff574db0e3c6e530d7bb39eac96e4f7e5e6fd60cedbd6503';
$data = dirname(__DIR__, 4) . '/upfilm-boards/' . CLIENT;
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

function admin() {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/wp-load.php';
    return is_user_logged_in() && current_user_can('manage_options');
}

// the link's token, from the address the first time and from this folder's cookie afterwards
function linked($data) {
    $token = $_GET['k'] ?? $_COOKIE['upfilm_review'] ?? '';
    $hash = is_file("$data/link.sha256") ? trim(file_get_contents("$data/link.sha256")) : '';
    return is_string($token) && $token !== '' && $hash !== '' && hash_equals($hash, hash('sha256', $token)) ? $token : '';
}

// ---- the Google script (factory/pages/drive_copy.gs): accepted finals only, its own key, nothing else ----
$finals = "$data/finals";

function manifests($finals) {
    $list = [];
    foreach (glob("$finals/*.json") ?: [] as $p) {
        $m = json_decode(file_get_contents($p), true);
        if (is_array($m)) {
            $list[$m['video']] = $m;
        }
    }
    return $list;
}

// the manifest, when the client accepted exactly the cut the board shows and this file is
function accepted_final($data, $files, $m) {
    $row = (rows($data)['answers'] ?? [])['final--' . $m['video']] ?? null;
    $board = is_file("$files/board.json") ? json_decode(file_get_contents("$files/board.json"), true) : null;
    foreach ($board['videos'] ?? [] as $v) {
        if ((string)($v['video'] ?? '') === $m['video']) {
            return $row && ($row['choice'] ?? '') === 'ok' && ($row['build'] ?? '') === $m['build']
                && ($v['build'] ?? '') === $m['build'] && ($row['copied'] ?? '') !== $m['build'];
        }
    }
    return false;
}

function rows($data) {
    return is_file("$data/state.json") ? (json_decode(file_get_contents("$data/state.json"), true) ?: []) : [];
}

function drop_final($finals, $video) {
    $m = manifests($finals)[$video] ?? null;
    if ($m) {
        @unlink("$finals/{$m['part']}.mp4");
        @unlink("$finals/$video.json");
    }
}

if (isset($_SERVER['HTTP_X_SCRIPT_KEY'])) {
    $hash = is_file("$data/script.sha256") ? trim(file_get_contents("$data/script.sha256")) : '';
    if ($hash === '' || !hash_equals($hash, hash('sha256', $_SERVER['HTTP_X_SCRIPT_KEY']))) {
        stop(403, 'bad key');
    }
    $all = manifests($finals);
    if ($api === 'finals') {
        out(['finals' => array_values(array_filter($all, fn($m) => accepted_final($data, $files, $m)))]);
    }
    $m = $all[(string)($_GET['video'] ?? '')] ?? null;
    if (!$m || !accepted_final($data, $files, $m)) {
        stop(404, 'nothing accepted');
    }
    if ($api === 'finalget') {
        send("$finals/{$m['part']}.mp4");
    }
    if ($api === 'finalcopied' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['build'] ?? '') === $m['build']) {
        $lock = fopen("$data/state.lock", 'c');
        flock($lock, LOCK_EX);
        $s = rows($data);
        $s['answers']['final--' . $m['video']]['copied'] = $m['build'];
        $json = json_encode($s, JSON_UNESCAPED_UNICODE);
        if (file_put_contents("$data/state.tmp", $json) !== strlen($json) || !rename("$data/state.tmp", "$data/state.json")) {
            stop(500, 'could not save');
        }
        flock($lock, LOCK_UN);
        drop_final($finals, $m['video']);
        out(['ok' => true]);
    }
    stop(400, 'bad request');
}

$pc = false;
$client = false;
if (isset($_SERVER['HTTP_X_BOARD_KEY'])) {
    $hash = is_file("$data/key.sha256") ? trim(file_get_contents("$data/key.sha256"))
        : (preg_match('/^[0-9a-f]{64}$/', KEY_HASH) ? KEY_HASH : '');
    if ($hash === '' || !hash_equals($hash, hash('sha256', $_SERVER['HTTP_X_BOARD_KEY']))) {
        stop(403, 'bad key');
    }
    $pc = true;
} else {
    $token = linked($data);
    $signed = (bool)preg_grep('/^wordpress_logged_in_/', array_keys($_COOKIE));
    if ($signed && admin()) {
        // Stefan, signed in: the whole board, whatever address he used
    } elseif ($token !== '') {
        $client = true;
        if (isset($_GET['k'])) {
            setcookie('upfilm_review', $token, ['expires' => time() + 90 * 86400, 'secure' => true, 'httponly' => true,
                'samesite' => 'Lax', 'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/']);
        }
    } elseif (isset($_GET['k']) || isset($_COOKIE['upfilm_review'])) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Review</title><p style="font:16px system-ui;padding:24px">This review link is no longer valid. '
            . 'Ask UpFilm for the current one.</p>';
        exit;
    } else {
        if (!admin()) {
            if ($api !== '' || isset($_GET['f'])) {
                stop(401, 'signed out');
            }
            if (!is_user_logged_in()) {
                header('Location: ' . wp_login_url(home_url('/clients/' . 'oanatanasica/review/')));
                exit;
            }
            stop(403, 'this board is for the administrator');
        }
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
    return ['answers' => $s['answers'] ?? [], 'comments' => $s['comments'] ?? [], 'edits' => $s['edits'] ?? []];
}

if ($api === 'state') {
    $s = state($data);
    // Stefan's editor rows are for the PC and the owner only: the client link never sees them
    out(['answers' => (object)$s['answers'], 'comments' => (object)$s['comments'],
         'edits' => (object)($client ? [] : $s['edits'])]);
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
    if (!in_array($c, ['answers', 'comments', 'edits'], true) || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', (string)$id)
        || !array_key_exists('data', $in) || ($in['data'] !== null && !is_array($in['data']))) {
        stop(400, 'bad request');
    }
    if (!is_dir($data) && !mkdir($data, 0700, true)) {
        stop(500, 'cannot create the data folder');
    }
    $lock = fopen("$data/state.lock", 'c');
    flock($lock, LOCK_EX);
    $s = state($data);
    $old = $s[$c][$id] ?? null;
    if ($client && $c === 'edits') {
        stop(403, 'not through the link');      // the editor is Stefan's: a client only comments and presses
    }
    if ($client) {                  // through the link: own comments, and the two presses, nothing more
        if (!empty($in['merge'])) {
            stop(403, 'not through the link');
        }
        if ($c === 'comments') {
            if ($old !== null && ($old['by'] ?? '') !== 'client') {
                stop(403, 'not your comment');
            }
            if ($old === null && count($s['comments']) >= 2000) {
                stop(403, 'too many comments');
            }
        } else {
            $yt = preg_match('#^youtube--[A-Za-z0-9._-]{1,100}$#', $id) === 1;     // Upload to YouTube (long form, 20 Dec 2026)
            if (!($yt || preg_match('#^(final|rework)--[A-Za-z0-9._-]{1,100}$#', $id)) || $in['data'] === null
                || !in_array($in['data']['choice'] ?? null, $yt ? ['', 'upload'] : ['', 'ok', 'rework'], true)
                || ($yt && !empty($old['url']))) {                                    // once on YouTube, the row is the PC's
                stop(403, 'not through the link');
            }
            $in['data'] = array_intersect_key($in['data'], array_flip(['round', 'video', 'issue', 'choice', 'note', 'build', 'at']));
        }
        if ($in['data'] !== null) {
            $in['data']['by'] = 'client';
        }
    } elseif (!$pc && $c === 'comments' && $in['data'] !== null) {
        $in['data']['by'] = $old['by'] ?? 'owner';
    }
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

// ---- the PC only: the client link and publishing ----
if ($api === 'setlink') {
    $hash = trim((string)file_get_contents('php://input', false, null, 0, 200));
    if (!$pc || $_SERVER['REQUEST_METHOD'] !== 'POST' || !preg_match('/^[0-9a-f]{64}$/', $hash)) {
        stop(403, 'for the editing PC');
    }
    if ((!is_dir($data) && !mkdir($data, 0700, true)) || file_put_contents("$data/link.sha256", $hash) !== 64) {
        stop(500, 'could not save');
    }
    out(['ok' => true]);
}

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

if (in_array($api, ['setscriptkey', 'finalput', 'finaldone', 'finaldrop'], true)) {
    if (!$pc) {
        stop(403, 'for the editing PC');
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (!is_dir($finals) && !mkdir($finals, 0700, true))) {
        stop(400, 'bad request');
    }
    if ($api === 'setscriptkey') {
        $hash = trim((string)file_get_contents('php://input', false, null, 0, 200));
        if (!preg_match('/^[0-9a-f]{64}$/', $hash) || file_put_contents("$data/script.sha256", $hash) !== 64) {
            stop(500, 'could not save');
        }
        out(['ok' => true]);
    }
    $good = fn($s) => is_string($s) && preg_match('/^[A-Za-z0-9_-]{1,100}$/', $s) === 1;
    if ($api === 'finaldrop') {
        if ($good($_GET['video'] ?? null)) {
            drop_final($finals, $_GET['video']);
        }
        out(['ok' => true]);
    }
    if ($api === 'finalput') {
        $name = $_GET['name'] ?? '';
        if (!$good($name)) {
            stop(400, 'bad request');
        }
        $part = "$finals/$name.part";
        if (is_file("$finals/$name.mp4")) {
            out(['size' => filesize("$finals/$name.mp4")]);
        }
        clearstatcache();
        $size = is_file($part) ? filesize($part) : 0;
        if ((int)($_GET['offset'] ?? -1) === $size) {
            file_put_contents($part, file_get_contents('php://input'), FILE_APPEND);
            clearstatcache();
            $size = is_file($part) ? filesize($part) : 0;
        }
        out(['size' => $size]);
    }
    $m = json_decode((string)file_get_contents('php://input', false, null, 0, 5000), true);
    if (!$good($m['video'] ?? null) || !$good($m['part'] ?? null)) {
        stop(400, 'bad request');
    }
    $file = "$finals/{$m['part']}.mp4";
    if (!is_file($file)) {
        $part = "$finals/{$m['part']}.part";
        if (!is_file($part) || filesize($part) !== ($m['size'] ?? -1) || md5_file($part) !== ($m['md5'] ?? '')) {
            @unlink($part);
            stop(400, 'the upload arrived incomplete');
        }
        rename($part, $file);
    }
    $old = manifests($finals)[$m['video']] ?? null;
    if ($old && $old['part'] !== $m['part']) {
        @unlink("$finals/{$old['part']}.mp4");
    }
    file_put_contents("$finals/{$m['video']}.json", json_encode($m, JSON_UNESCAPED_UNICODE));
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
