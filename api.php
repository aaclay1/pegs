<?php
// Pegs and Jokers Online - game API
// All requests: POST JSON to api.php?action=...
// The server is in charge: it holds every hand and checks every move.
// A player only ever receives their OWN cards.

header('Content-Type: application/json');
header('Cache-Control: no-store');
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(['error' => 'Server error: ' . get_class($e) . ': ' . $e->getMessage()]);
});
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        echo json_encode(['error' => 'Server error: ' . $err['message']]);
    }
});
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/engine.php';

// A computer waits until the last move has finished stepping across everyone's
// screen, then pauses this much more before it plays.
const BOT_PAUSE_SECONDS = 1.0;
const HOP_SECONDS = 0.17;        // matches HOP_MS in index.html

// How long the last move takes to show on screen (the hole-by-hole steps).
function last_move_seconds($st) {
    $lm = $st['lastMove'] ?? null;
    if (!$lm || !isset($lm['move']['k'])) return 0;
    $mv = $lm['move'];
    if ($mv['k'] === 'step') { $hops = 0; foreach ($mv['steps'] as $s) $hops += (int)$s[1]; }
    elseif ($mv['k'] === 'joker') $hops = 5;
    elseif ($mv['k'] === 'out') $hops = 3;
    else return 0;
    return ($hops + 6) * HOP_SECONDS;   // + a possible bump slide and the last frame
}
function bot_ready($st) {
    return microtime(true) - $st['lastActionAt'] >= last_move_seconds($st) + BOT_PAUSE_SECONDS;
}

// Makes the game table the first time the site runs, so importing schema.sql is optional.
function ensure_table() {
    $db = get_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
    $db->exec("CREATE TABLE IF NOT EXISTS pegs_games (
        room_code  VARCHAR(6) PRIMARY KEY,
        state      MEDIUMTEXT NOT NULL,
        version    INT NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function json_input() {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?: [];
}
function respond($data) { echo json_encode($data); exit; }
function fail($msg, $code = 400) {
    $db = get_db();
    if ($db->inTransaction()) $db->rollBack();
    http_response_code($code);
    respond(['error' => $msg]);
}
function room_code() {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 5; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
    return $code;
}
function clean_name($n, $slot) {
    $n = trim(preg_replace('/[^\p{L}\p{N} .\'-]/u', '', (string)$n));
    $n = mb_substr($n, 0, 20);
    return $n !== '' ? $n : 'Player ' . $slot;
}
function token() { return bin2hex(random_bytes(12)); }
// Names are matched without caring about capitals or extra spaces.
function name_key($n) { return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$n))); }
// The seat (other than $skip) that already uses this name, or null.
function seat_with_name($st, $name, $skip = -1) {
    $k = name_key($name);
    foreach ($st['seats'] as $s => $seat) {
        if ($s === $skip || !($seat['bot'] || $seat['joined'])) continue;
        if (name_key($seat['name']) === $k) return $s;
    }
    return null;
}

// ---------- load / save ----------
function load_game($room, $lock = false) {
    $db = get_db();
    $sql = 'SELECT state FROM pegs_games WHERE room_code = ?';
    if ($lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $sql .= ' FOR UPDATE';
    $stmt = $db->prepare($sql);
    $stmt->execute([$room]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) fail('Game not found. Check the code.', 404);
    return json_decode($row['state'], true);
}
function save_game($room, $st) {
    get_db()->prepare('UPDATE pegs_games SET state = ?, version = ? WHERE room_code = ?')
        ->execute([json_encode($st), $st['version'], $room]);
}
function identify($st, $token) {
    if ($token) foreach ($st['seats'] as $s => $seat) if (!$seat['bot'] && $seat['token'] === $token) return $s;
    fail('You are not seated in this game', 403);
}
function begin() { get_db()->beginTransaction(); }
function commit() { get_db()->commit(); }

// ---------- what one player is allowed to see ----------
function build_view($room, $st, $me) {
    $myTeam = $st['seats'][$me]['team'];
    $seats = [];
    foreach ($st['seats'] as $s => $seat) {
        $home = 0;
        foreach ($st['pegs'] as $p) if ($p['s'] === $s && $p['a'] === 'H') $home++;
        $color = PJ_COLORS[$seat['board']];
        $seats[] = [
            'seat' => $s,
            'name' => $seat['name'] ?: ('Seat ' . ($s + 1)),
            'bot' => $seat['bot'],
            'joined' => $seat['joined'],
            'board' => $seat['board'],
            'team' => $seat['team'],
            'color' => $color['name'],
            'hex' => $color['hex'],
            'isMe' => $s === $me,
            'isPartner' => $s !== $me && $seat['team'] === $myTeam,
            'handCount' => count($seat['hand']),
            'topPlayed' => $seat['played'] ? end($seat['played']) : null,
            'burnCount' => count($seat['burn']),
            'homeCount' => $home,
        ];
    }
    $isMyTurn = $st['status'] === 'playing' && $st['turn'] === $me;
    $playable = $isMyTurn ? pj_playable_flags($st, $me) : [];
    $pegs = [];
    foreach ($st['pegs'] as $id => $p) $pegs[] = ['id' => $id, 's' => $p['s'], 'a' => $p['a'], 'i' => $p['i']];
    $lm = $st['lastMove'];
    return [
        'room' => $room,
        'me' => $me,
        'status' => $st['status'],
        'numSeats' => $st['numSeats'],
        'boards' => $st['boards'],
        'teamMode' => $st['teamMode'],
        'handSize' => $st['handSize'],
        'colors' => PJ_COLORS,
        'boardColors' => array_map(function ($b) { return PJ_COLORS[$b]; }, range(0, $st['boards'] - 1)),
        'seats' => $seats,
        'pegs' => $pegs,
        'hand' => $st['seats'][$me]['hand'],
        'playable' => $playable,
        'mustBurn' => $isMyTurn && !in_array(true, $playable, true),
        'dealer' => $st['dealer'],
        'turn' => $st['turn'],
        'isMyTurn' => $isMyTurn,
        'drawCount' => count($st['draw']),
        'log' => $st['log'],
        'lastMove' => $lm ? ['seat' => $lm['seat'], 'card' => $lm['card'], 'move' => $lm['move'], 'before' => $lm['before']] : null,
        'winnerTeam' => $st['winnerTeam'],
        // seconds until a computer whose turn it is will play, so pages can check right then
        'botIn' => ($st['status'] === 'playing' && $st['seats'][$st['turn']]['bot'])
            ? max(0, round($st['lastActionAt'] + last_move_seconds($st) + BOT_PAUSE_SECONDS - microtime(true), 2)) : null,
        'game' => $st['game'],
        'version' => $st['version'],
    ];
}

// ---------- computer players ----------
// Called on every poll: if it's a computer's turn and it has waited long enough, it plays.
function maybe_bot_turn($room) {
    $st = load_game($room);
    if ($st['status'] !== 'playing' || !$st['seats'][$st['turn']]['bot']) return $st;
    if (!bot_ready($st)) return $st;
    begin();
    $st = load_game($room, true);   // re-read under lock so two pollers can't both move
    if ($st['status'] === 'playing' && $st['seats'][$st['turn']]['bot']
        && bot_ready($st)) {
        $err = pj_bot_turn($st, $st['turn']);
        if ($err === null) save_game($room, $st);
    }
    commit();
    return $st;
}

// ================= ROUTES =================
$action = $_GET['action'] ?? '';
if ($action === 'create') ensure_table();
$in = json_input();
$room = strtoupper(trim((string)($in['room'] ?? '')));
$tok = (string)($in['token'] ?? '');

if ($action === 'create') {
    $types = $in['seats'] ?? ['human', 'human'];
    if (!is_array($types) || !in_array(count($types), [2, 4, 6, 8], true)) fail('Pick 2, 4, 6 or 8 seats');
    $types = array_map(function ($t) { return $t === 'bot' ? 'bot' : 'human'; }, array_values($types));
    $types[0] = 'human';                       // the person creating the game sits in seat 1
    $st = pj_new_state($types, (string)($in['teamMode'] ?? 'solo'));
    $myTok = token();
    $st['seats'][0]['token'] = $myTok;
    $st['seats'][0]['name'] = clean_name($in['name'] ?? '', 1);
    $st['seats'][0]['joined'] = true;
    if (!in_array('human', array_slice($types, 1), true)) pj_start_game($st);   // only computers to wait for
    $db = get_db();
    do {
        $code = room_code();
        $exists = $db->prepare('SELECT 1 FROM pegs_games WHERE room_code = ?');
        $exists->execute([$code]);
    } while ($exists->fetch());
    $db->prepare('INSERT INTO pegs_games (room_code, state, version) VALUES (?, ?, ?)')
       ->execute([$code, json_encode($st), $st['version']]);
    respond(['room' => $code, 'token' => $myTok, 'seat' => 0]);
}

if ($action === 'join') {
    if (!$room) fail('Enter the game code');
    begin();
    $st = load_game($room, true);
    $typed = trim((string)($in['name'] ?? ''));
    // Same name as a person already in this game: put them back in their own seat.
    if ($typed !== '') {
        $same = seat_with_name($st, clean_name($typed, 0));
        if ($same !== null) {
            if ($st['seats'][$same]['bot']) fail('A computer player has that name. Pick another name.');
            commit();
            respond(['room' => $room, 'token' => $st['seats'][$same]['token'], 'seat' => $same, 'rejoined' => true]);
        }
    }
    $slot = null;
    foreach ($st['seats'] as $s => $seat) if (!$seat['bot'] && !$seat['joined']) { $slot = $s; break; }
    if ($slot === null) fail('That game is already full. To get back into your seat, type your name exactly as it shows in the game.');
    $newTok = token();
    $st['seats'][$slot]['token'] = $newTok;
    $st['seats'][$slot]['name'] = clean_name($in['name'] ?? '', $slot + 1);
    if (seat_with_name($st, $st['seats'][$slot]['name'], $slot) !== null) $st['seats'][$slot]['name'] .= ' ' . ($slot + 1);
    $st['seats'][$slot]['joined'] = true;
    $st['version']++;
    $allIn = true;
    foreach ($st['seats'] as $seat) if (!$seat['joined']) $allIn = false;
    if ($allIn) pj_start_game($st);            // everyone is here: deal
    save_game($room, $st);
    commit();
    respond(['room' => $room, 'token' => $newTok, 'seat' => $slot]);
}

if ($action === 'state') {
    $st = maybe_bot_turn($room);
    $me = identify($st, $tok);
    respond(build_view($room, $st, $me));
}

if ($action === 'moves') {
    $st = load_game($room);
    $me = identify($st, $tok);
    if ($st['status'] !== 'playing' || $st['turn'] !== $me) fail("It's not your turn");
    $idx = (int)($in['card'] ?? -1);
    $hand = $st['seats'][$me]['hand'];
    if (!isset($hand[$idx])) fail('That card is not in your hand');
    $moves = array_map(function ($m) { return $m['move']; }, pj_legal_moves($st, $me, $hand[$idx]));
    respond(['card' => $idx, 'moves' => $moves]);
}

if ($action === 'play' || $action === 'burn') {
    begin();
    $st = load_game($room, true);
    $me = identify($st, $tok);
    $idx = (int)($in['card'] ?? -1);
    if ($action === 'play') {
        $move = $in['move'] ?? null;
        if (!is_array($move) || !isset($move['k'])) fail('No move given');
        // normalise numbers so the move compares cleanly with the server's list
        if ($move['k'] === 'step') {
            $move = ['k' => 'step', 'steps' => array_map(function ($s) { return [(int)$s[0], (int)$s[1], (int)$s[2]]; }, (array)($move['steps'] ?? []))];
        } elseif ($move['k'] === 'out') {
            $move = ['k' => 'out', 'p' => (int)($move['p'] ?? -1)];
        } else {
            $move = ['k' => 'joker', 'p' => (int)($move['p'] ?? -1), 't' => (int)($move['t'] ?? -1)];
        }
        $err = pj_play($st, $me, $idx, $move);
    } else {
        $err = pj_burn($st, $me, $idx);
    }
    if ($err !== null) fail($err);
    save_game($room, $st);
    commit();
    respond(build_view($room, $st, $me));
}

if ($action === 'rename') {
    begin();
    $st = load_game($room, true);
    $me = identify($st, $tok);
    if (trim((string)($in['name'] ?? '')) === '') fail('Type a name');
    $name = clean_name($in['name'], $me + 1);
    $old = $st['seats'][$me]['name'];
    if ($name !== $old) {
        if (seat_with_name($st, $name, $me) !== null) fail('Someone in this game already has that name');
        $st['seats'][$me]['name'] = $name;
        pj_log($st, $old . ' is now ' . $name . '.');
        $st['version']++;
        save_game($room, $st);
    }
    commit();
    respond(build_view($room, $st, $me));
}

if ($action === 'reset') {
    begin();
    $st = load_game($room, true);
    $me = identify($st, $tok);
    if ($st['status'] === 'waiting') fail('Everyone has to join before a game can start');
    pj_start_game($st);                         // dealer moves to the next seat
    pj_log($st, pj_seat_label($st, $me) . ' started a new game.');
    $st['version']++;
    save_game($room, $st);
    commit();
    respond(build_view($room, $st, $me));
}

fail('Unknown action');
