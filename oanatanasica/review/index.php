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

// ---- a client's change request, answered by Claude while the PC is off (22 Dec 2026) ----
// packs/<video>.json comes from the PC (factory/client_pack.py), proposals/<video>.json from the Google script. Both are
// for Stefan, the PC and the script only: the client link never reads them.
$packs = "$data/packs";
$proposals = "$data/proposals";

function good_video($v) {
    return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,100}$/', $v) === 1;
}

function read_json($path) {
    $d = is_file($path) ? json_decode(file_get_contents($path), true) : null;
    return is_array($d) ? $d : null;
}

function save_json($path, $value) {
    $dir = dirname($path);
    $json = json_encode($value, JSON_UNESCAPED_UNICODE);
    if ($json === false || (!is_dir($dir) && !mkdir($dir, 0700, true))
        || file_put_contents("$path.tmp", $json) !== strlen($json) || !rename("$path.tmp", $path)) {
        stop(500, 'could not save');
    }
}

// the client's open Rework press on the version the board shows, or null
function open_press($data, $files, $video) {
    $row = (rows($data)['answers'] ?? [])["rework--$video"] ?? null;
    if (!$row || ($row['choice'] ?? '') !== 'rework' || !empty($row['picked'])) {
        return null;
    }
    foreach (read_json("$files/board.json")['videos'] ?? [] as $v) {
        if ((string)($v['video'] ?? '') === $video) {
            return ($row['build'] ?? '') !== '' && ($row['build'] ?? '') === ($v['build'] ?? '') ? $row : null;
        }
    }
    return null;
}

// the change this comment asked for is in the version on the board already (the rule of changeMade in board.html)
function change_made($c, $build) {
    $cut = (int)(explode('-', (string)$build)[1] ?? 0);
    $said = [$c['at'] ?? ''];
    foreach ($c['replies'] ?? [] as $r) {
        if (($r['by'] ?? '') === 'client') {
            $said[] = $r['at'] ?? '';
        }
    }
    foreach ($said as $at) {
        $t = strtotime((string)$at);
        if ($t === false || $t >= $cut) {
            return false;
        }
    }
    return true;
}

// the proposal that answers exactly this press, or null
function current_proposal($proposals, $video, $press) {
    $p = read_json("$proposals/$video.json");
    return $p && $press && ($p['build'] ?? '') === $press['build'] && ($p['press'] ?? '') === ($press['at'] ?? '') ? $p : null;
}

if (isset($_SERVER['HTTP_X_SCRIPT_KEY'])) {
    $hash = is_file("$data/script.sha256") ? trim(file_get_contents("$data/script.sha256")) : '';
    if ($hash === '' || !hash_equals($hash, hash('sha256', $_SERVER['HTTP_X_SCRIPT_KEY']))) {
        stop(403, 'bad key');
    }
    if ($api === 'requests') {              // change requests with a pack and no proposal yet
        $list = [];
        foreach (glob("$packs/*.json") ?: [] as $p) {
            $video = basename($p, '.json');
            $press = open_press($data, $files, $video);
            if ($press && !current_proposal($proposals, $video, $press)
                && (read_json($p)['build'] ?? '') === $press['build']) {
                $list[] = ['video' => $video, 'build' => $press['build'], 'press' => $press['at'] ?? ''];
            }
        }
        out(['requests' => $list]);
    }
    if ($api === 'request' || $api === 'propose') {
        $video = $_GET['video'] ?? '';
        $press = good_video($video) ? open_press($data, $files, $video) : null;
        if (!$press) {
            stop(404, 'no open request');
        }
        if ($api === 'request') {
            $s = rows($data);
            $board = read_json("$files/board.json") ?? [];
            $round = $board['round'] ?? '';
            foreach ($board['videos'] ?? [] as $v) {
                if ((string)($v['video'] ?? '') === $video && !empty($v['round'])) {
                    $round = $v['round'];
                }
            }
            $said = [];
            foreach ($s['comments'] ?? [] as $id => $c) {
                $of = (string)($c['video'] ?? '');
                if (($of === $video || $of === 'general') && ($c['round'] ?? '') === $round) {
                    $said[] = ['id' => (string)$id, 't' => $of === 'general' ? null : ($c['t'] ?? null), 'text' => $c['text'] ?? '',
                               'general' => $of === 'general', 'strokes' => $c['strokes'] ?? [],
                               'made' => $of !== 'general' && change_made($c, $press['build'])];
                }
            }
            $new = array_values(array_filter($said, fn($c) => !$c['made'] && !$c['general']));
            if ($new) {                // sent back without a new comment: the earlier ones are all there is to go by
                $said = array_values(array_filter($said, fn($c) => !$c['made']));
            }
            out(['pack' => read_json("$packs/$video.json"), 'press' => $press['at'] ?? '', 'comments' => $said]);
        }
        $in = json_decode((string)file_get_contents('php://input', false, null, 0, 300000), true);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_array($in) || !is_array($in['items'] ?? null)
            || ($in['press'] ?? null) !== ($press['at'] ?? '')) {
            stop(400, 'bad request');
        }
        save_json("$proposals/$video.json", ['video' => $video, 'build' => $press['build'], 'press' => $press['at'] ?? '',
            'state' => 'ready', 'made' => gmdate('c'), 'summary' => (string)($in['summary'] ?? ''),
            'problem' => (string)($in['problem'] ?? ''), 'items' => $in['items']]);
        out(['ok' => true]);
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
                $back = good_video($_GET['proposal'] ?? null) ? '?proposal=' . $_GET['proposal'] : '';
                header('Location: ' . wp_login_url(home_url('/clients/oanatanasica/review/' . $back)));
                exit;
            }
            stop(403, 'this board is for the administrator');
        }
    }
}

// ---- Claude's proposal: Stefan reads, corrects and approves it; the PC picks the approved one up ----
if (isset($_GET['proposal']) || in_array($api, ['packput', 'proposals', 'proposalok', 'proposaltaken'], true)) {
    if ($client) {
        if ($api !== '') {
            stop(403, 'not through the link');
        }
        require_once $_SERVER['DOCUMENT_ROOT'] . '/wp-load.php';      // Stefan, signed out, with the client's link in this browser
        $back = good_video($_GET['proposal']) ? '?proposal=' . $_GET['proposal'] : '';
        header('Location: ' . wp_login_url(home_url('/clients/oanatanasica/review/' . $back)));
        exit;
    }
    if ($api === 'packput' || $api === 'proposaltaken' || $api === 'proposals') {
        if (!$pc) {
            stop(403, 'for the editing PC');
        }
        if ($api === 'proposals') {
            $list = [];
            foreach (glob("$proposals/*.json") ?: [] as $p) {
                $video = basename($p, '.json');
                $got = current_proposal($proposals, $video, open_press($data, $files, $video));
                if ($got) {
                    $list[] = $got;
                }
            }
            out(['proposals' => $list]);
        }
        $video = $_GET['video'] ?? '';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !good_video($video)) {
            stop(400, 'bad request');
        }
        if ($api === 'proposaltaken') {
            $p = read_json("$proposals/$video.json");
            if (!$p || ($p['state'] ?? '') !== 'approved' || ($p['press'] ?? '') !== ($_GET['press'] ?? null)) {
                stop(404, 'no such proposal');
            }
            save_json("$proposals/$video.json", ['state' => 'taken', 'taken' => gmdate('c')] + $p);
            out(['ok' => true]);
        }
        $body = (string)file_get_contents('php://input');
        $pack = json_decode($body, true);
        if (sha1($body) !== ($_SERVER['HTTP_X_SHA1'] ?? '') || !is_array($pack) || ($pack['video'] ?? null) !== $video) {
            stop(400, 'the upload arrived incomplete');
        }
        save_json("$packs/$video.json", $pack);
        $shown = array_map(fn($v) => (string)($v['video'] ?? ''), read_json("$files/board.json")['videos'] ?? []);
        foreach (glob("$packs/*.json") ?: [] as $old) {          // a video that left the board needs no pack any more
            if ($shown && basename($old, '.json') !== $video && !in_array(basename($old, '.json'), $shown, true)) {
                @unlink($old);
            }
        }
        out(['ok' => true]);
    }
    $video = (string)($_GET['proposal'] ?? $_GET['video'] ?? '');
    $p = good_video($video) ? current_proposal($proposals, $video, open_press($data, $files, $video)) : null;
    if ($api === 'proposalok') {
        // the custom header cannot be sent by another site's form
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_BOARD_PAGE'] ?? '') !== '1') {
            stop(400, 'bad request');
        }
        $in = json_decode((string)file_get_contents('php://input', false, null, 0, 300000), true);
        if (!$p || !is_array($in) || ($in['press'] ?? null) !== $p['press'] || ($p['state'] ?? '') !== 'ready') {
            stop(409, 'this request has changed: open the page again');
        }
        $mine = is_array($in['items'] ?? null) ? $in['items'] : [];
        $on = 0;
        foreach ($p['items'] as $i => $item) {
            $m = $mine[$item['comment_id']] ?? null;
            $text = is_array($m) ? trim((string)($m['text'] ?? '')) : '';
            $p['items'][$i]['on'] = is_array($m) && !empty($m['on']) && $text !== '';
            $p['items'][$i]['do'] = $text;
            $on += $p['items'][$i]['on'] ? 1 : 0;
        }
        $note = trim((string)($in['note'] ?? ''));
        if (!$on && $note === '') {
            stop(400, 'nothing is ticked');
        }
        save_json("$proposals/$video.json", ['state' => 'approved', 'approved' => gmdate('c'), 'note' => $note] + $p);
        out(['ok' => true]);
    }
    proposal_page($video, $p);
}

function proposal_page($video, $p) {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $kinds = ['change' => 'Can be done', 'footage' => 'Needs other footage', 'question' => 'Unclear'];
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'");
    echo '<!DOCTYPE html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $e($video) . ': requested changes</title><style>'
        . ':root{color-scheme:light dark;--bg:#fff;--ink:#1a1a1a;--soft:#666;--line:#ddd;--box:#f6f6f4;--go:#1c6b48}'
        . '@media(prefers-color-scheme:dark){:root{--bg:#161616;--ink:#eee;--soft:#a5a5a5;--line:#383838;--box:#212121;--go:#2f8f63}}'
        . '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,sans-serif}'
        . 'main{max-width:680px;margin:0 auto;padding:24px 16px 48px}h1{font-size:22px;margin:0 0 4px}p{margin:0 0 12px}'
        . '.soft{color:var(--soft)}section{border-top:1px solid var(--line);padding:18px 0}blockquote{margin:0 0 10px;font-size:17px;'
        . 'overflow-wrap:anywhere}.k{font-size:14px;color:var(--soft);display:flex;gap:12px;align-items:center;margin-bottom:6px;flex-wrap:wrap}'
        . 'textarea{width:100%;font:inherit;color:inherit;background:var(--box);border:1px solid var(--line);border-radius:8px;padding:10px;'
        . 'resize:vertical;field-sizing:content;min-height:76px}label{display:inline-flex;gap:8px;align-items:center;min-height:44px}'
        . 'input[type=checkbox]{width:20px;height:20px}button{font:inherit;font-weight:600;color:#fff;background:var(--go);border:0;'
        . 'border-radius:8px;padding:13px 20px;min-height:48px;cursor:pointer}button:disabled{opacity:.5}'
        . ':focus-visible{outline:3px solid #5b9dff;outline-offset:2px}</style><main>';
    if (!$p) {
        echo '<h1>' . $e($video) . '</h1><p>There is no open proposal for this video. The client may have taken the request back, '
            . 'or a new version is already on the board.</p></main>';
        exit;
    }
    $state = $p['state'];
    echo '<h1>' . $e($video) . ': requested changes</h1><p class="soft">' . $e($p['summary']) . '</p>';
    if ($p['problem'] !== '') {
        echo '<p><strong>Claude could not prepare this one:</strong> ' . $e($p['problem']) . ' Write what to do yourself.</p>';
    }
    if ($state !== 'ready') {
        echo '<p><strong>' . ($state === 'taken' ? 'Approved, and your PC has it.' : 'Approved. Your PC takes it when it is on.') . '</strong></p>';
    }
    $off = $state === 'ready' ? '' : ' disabled';
    foreach ($p['items'] as $i => $item) {
        $t = isset($item['t']) ? sprintf('%d:%04.1f', intdiv((int)$item['t'], 60), fmod((float)$item['t'], 60)) : 'Whole video';
        $on = $item['on'] ?? ($item['kind'] !== 'question');
        echo '<section data-id="' . $e($item['comment_id']) . '"><blockquote>' . $e($item['asked'] !== '' ? $item['asked'] : '(a drawing, no text)')
            . '</blockquote><div class="k"><span>' . $e($t) . '</span><span>' . $e($kinds[$item['kind']] ?? '') . '</span></div>'
            . '<textarea aria-label="What to do"' . $off . '>' . $e($item['do'] ?? $item['proposal']) . '</textarea>'
            . '<label><input type="checkbox"' . ($on ? ' checked' : '') . $off . '> Make this change</label></section>';
    }
    echo '<section><p><label for="note">Anything else for Claude?</label></p><textarea id="note"' . $off . '>' . $e($p['note'] ?? '')
        . '</textarea></section>';
    if ($state === 'ready') {
        echo '<button id="ok">Approve these changes</button> <p class="soft" id="said" role="status" style="margin-top:12px">'
            . 'You see the finished video before the client does.</p><script>const P=' . json_encode(['video' => $video, 'press' => $p['press']],
                JSON_HEX_TAG | JSON_HEX_AMP) . ';const b=document.getElementById("ok"),s=document.getElementById("said");'
            . 'b.onclick=async()=>{const items={};document.querySelectorAll("section[data-id]").forEach(x=>{items[x.dataset.id]='
            . '{text:x.querySelector("textarea").value,on:x.querySelector("input").checked}});b.disabled=true;s.textContent="Saving...";'
            . 'try{const r=await fetch("?api=proposalok&video="+encodeURIComponent(P.video),{method:"POST",headers:{"Content-Type":'
            . '"application/json","X-Board-Page":"1"},body:JSON.stringify({press:P.press,items,note:document.getElementById("note").value})});'
            . 'const d=await r.json();if(!r.ok)throw new Error(d.error);location.reload()}catch(e){b.disabled=false;'
            . 's.textContent="Not saved: "+e.message}};</script>';
    }
    echo '</main></html>';
    exit;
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
