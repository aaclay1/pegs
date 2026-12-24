<?php
// Pegs and Jokers — rules engine (no database code in here).
//
// Board geometry, in the direction pegs travel (clockwise):
// every board has 18 track holes, numbered k = 0..17 in travel order.
//   k = 0   the shared corner hole (shared with the board before it)
//   k = 1,2 the two holes after it
//   k = 3   the hole right outside HOME (home entrance)
//   k = 4..7
//   k = 8   the hole right outside START (start exit)
//   k = 9..17, then the next board's k = 0 (the next shared hole)
// Seen by the player sitting at the board, that is right-to-left, which is
// Tony's layout read left-to-right: shared, 10 holes (10th = start exit),
// 5 holes (5th = home entrance), 3 holes (3rd = shared).
//
// A peg is ['s' => seat, 'a' => area, 'i' => index]
//   area 'S' = in Start (i = start hole 0..4)
//   area 'T' = on the track (i = global track hole 0..18*boards-1)
//   area 'H' = in Home (i = home hole 0..4, 4 is the deepest)

const PJ_BOARD_HOLES = 18;
const PJ_K_HOME = 3;
const PJ_K_START = 8;
const PJ_COLORS = [
    ['name' => 'Red',    'hex' => '#d93b3b'],
    ['name' => 'Blue',   'hex' => '#2f6fdb'],
    ['name' => 'Green',  'hex' => '#2e9e4f'],
    ['name' => 'Yellow', 'hex' => '#f2c230'],
    ['name' => 'White',  'hex' => '#f4f4f4'],
    ['name' => 'Black',  'hex' => '#1e1e1e'],
    ['name' => 'Grey',   'hex' => '#8c8c8c'],
    ['name' => 'Pink',   'hex' => '#ef7fb5'],
];
const PJ_OUT_RANKS = ['A', 'J', 'Q', 'K', 'JK'];
const PJ_RANK_VALUE = ['A' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7,
                       '8' => 8, '9' => 9, '10' => 10, 'J' => 11, 'Q' => 12, 'K' => 13];

// ---------------- setup ----------------

// $seatTypes: array of 'human' / 'bot', one per seat, seat 0 first.
// $teamMode: 'solo' | 'two' (two teams, every other seat) | 'pairs' (partners across the table)
function pj_new_state($seatTypes, $teamMode) {
    $n = count($seatTypes);
    if (!in_array($n, [2, 4, 6, 8], true)) throw new InvalidArgumentException('Seats must be 2, 4, 6 or 8');
    if ($n === 2) $teamMode = 'solo';
    if (!in_array($teamMode, ['solo', 'two', 'pairs'], true)) $teamMode = 'solo';
    $boards = max(4, $n);
    $seats = [];
    $botNum = 0;
    for ($s = 0; $s < $n; $s++) {
        $board = ($n === 2) ? $s * 2 : $s;           // 2 players sit on facing boards
        if ($teamMode === 'solo') $team = $s;
        elseif ($teamMode === 'two') $team = $s % 2;
        else $team = $s % intdiv($n, 2);             // partners straight across the table
        $isBot = ($seatTypes[$s] === 'bot');
        $seats[] = [
            'name' => $isBot ? ('Computer ' . (++$botNum)) : '',
            'token' => null,
            'bot' => $isBot,
            'joined' => $isBot,
            'board' => $board,
            'team' => $team,
            'hand' => [], 'played' => [], 'burn' => [],
        ];
    }
    return [
        'numSeats' => $n,
        'boards' => $boards,
        'teamMode' => $teamMode,
        'handSize' => $teamMode === 'solo' ? 7 : 3,
        'seats' => $seats,
        'pegs' => [],
        'draw' => [],
        'dealer' => 0,
        'turn' => 0,
        'status' => 'waiting',
        'winnerTeam' => null,
        'game' => 0,
        'log' => [],
        'lastMove' => null,
        'lastActionAt' => microtime(true),
        'version' => 1,
    ];
}

function pj_make_decks($numDecks) {
    $cards = [];
    for ($d = 0; $d < $numDecks; $d++) {
        foreach (['H', 'D', 'C', 'S'] as $suit)
            foreach (array_keys(PJ_RANK_VALUE) as $r) $cards[] = $r . $suit;
        $cards[] = 'JKR';
        $cards[] = 'JKB';
    }
    for ($i = count($cards) - 1; $i > 0; $i--) {       // Fisher-Yates with a secure random
        $j = random_int(0, $i);
        [$cards[$i], $cards[$j]] = [$cards[$j], $cards[$i]];
    }
    return $cards;
}

// Starts a game: pegs to Start, fresh shuffle, deal. The dealer moves one
// seat along for every new game after the first.
function pj_start_game(&$st) {
    $n = $st['numSeats'];
    if ($st['game'] > 0) $st['dealer'] = ($st['dealer'] + 1) % $n;
    $st['game']++;
    $st['draw'] = pj_make_decks($n === 8 ? 4 : 3);
    $st['pegs'] = [];
    for ($s = 0; $s < $n; $s++) {
        for ($i = 0; $i < 5; $i++) $st['pegs'][] = ['s' => $s, 'a' => 'S', 'i' => $i];
        $st['seats'][$s]['hand'] = [];
        $st['seats'][$s]['played'] = [];
        $st['seats'][$s]['burn'] = [];
    }
    for ($r = 0; $r < $st['handSize']; $r++)
        for ($k = 1; $k <= $n; $k++) {
            $s = ($st['dealer'] + $k) % $n;
            $st['seats'][$s]['hand'][] = array_pop($st['draw']);
        }
    $st['turn'] = ($st['dealer'] + 1) % $n;              // the player after the dealer starts
    $st['status'] = 'playing';
    $st['winnerTeam'] = null;
    $st['lastMove'] = null;
    $st['log'] = [];
    pj_log($st, 'Game ' . $st['game'] . ' dealt by ' . pj_seat_label($st, $st['dealer']) . '.');
    $st['lastActionAt'] = microtime(true);
}

// ---------------- helpers ----------------

function pj_card_rank($card) { return substr($card, 0, 2) === 'JK' ? 'JK' : substr($card, 0, -1); }
function pj_track_len($st) { return PJ_BOARD_HOLES * $st['boards']; }
function pj_board($st, $seat) { return $st['seats'][$seat]['board']; }
function pj_start_t($st, $seat) { return PJ_BOARD_HOLES * pj_board($st, $seat) + PJ_K_START; }
function pj_home_t($st, $seat) { return PJ_BOARD_HOLES * pj_board($st, $seat) + PJ_K_HOME; }
function pj_team($st, $seat) { return $st['seats'][$seat]['team']; }
function pj_color($st, $seat) { return PJ_COLORS[pj_board($st, $seat)]['name']; }
function pj_seat_label($st, $seat) {
    $name = $st['seats'][$seat]['name'] ?: ('Player ' . ($seat + 1));
    return $name . ' (' . pj_color($st, $seat) . ')';
}
// How far along a hole is for a seat, counting forward from its start exit.
// The home entrance is at L - 5.
function pj_progress($st, $seat, $t) {
    $L = pj_track_len($st);
    return (($t - pj_start_t($st, $seat)) % $L + $L) % $L;
}
function pj_track_occ($pegs, $t) {
    foreach ($pegs as $id => $p) if ($p['a'] === 'T' && $p['i'] === $t) return $id;
    return -1;
}
function pj_home_occ($pegs, $seat, $h) {
    foreach ($pegs as $id => $p) if ($p['a'] === 'H' && $p['s'] === $seat && $p['i'] === $h) return $id;
    return -1;
}
function pj_log(&$st, $text) {
    $st['log'][] = $text;
    if (count($st['log']) > 12) $st['log'] = array_slice($st['log'], -12);
}

// Seats whose pegs this seat may move: itself plus its teammates.
function pj_team_seats($st, $seat) {
    $out = [];
    foreach ($st['seats'] as $s => $info) if ($info['team'] === $st['seats'][$seat]['team']) $out[] = $s;
    return $out;
}
function pj_movable_pegs($st, $seat) {
    $seats = pj_team_seats($st, $seat);
    $ids = [];
    foreach ($st['pegs'] as $id => $p) if (in_array($p['s'], $seats, true)) $ids[] = $id;
    return $ids;
}

// ---------------- moving pegs (each returns new pegs, or null if illegal) ----------------

function pj_send_start($st, &$pegs, $q) {
    $seat = $pegs[$q]['s'];
    $used = [];
    foreach ($pegs as $id => $p) if ($id !== $q && $p['s'] === $seat && $p['a'] === 'S') $used[$p['i']] = true;
    for ($i = 0; $i < 5; $i++) if (!isset($used[$i])) { $pegs[$q] = ['s' => $seat, 'a' => 'S', 'i' => $i]; return true; }
    return false;
}

// A teammate's peg that gets landed on goes to the hole right outside its own Home.
// If an opponent sits there, that opponent goes back to Start.
// If one of the teammate's own team sits there, the move isn't allowed.
function pj_send_home_entry($st, &$pegs, $q) {
    $seat = $pegs[$q]['s'];
    $dest = pj_home_t($st, $seat);
    $o = pj_track_occ($pegs, $dest);
    if ($o === $q) return true;
    if ($o >= 0) {
        if (pj_team($st, $pegs[$o]['s']) === pj_team($st, $seat)) return false;
        pj_send_start($st, $pegs, $o);
    }
    $pegs[$q] = ['s' => $seat, 'a' => 'T', 'i' => $dest];
    return true;
}

// Put the (already lifted) peg $pid on track hole $dest, bumping whatever is there.
function pj_land($st, &$pegs, $pid, $dest) {
    $seat = $pegs[$pid]['s'];
    $o = pj_track_occ($pegs, $dest);
    if ($o >= 0) {
        $os = $pegs[$o]['s'];
        if ($os === $seat) return false;                        // can't land on your own peg
        if (pj_team($st, $os) === pj_team($st, $seat)) {
            if ($dest === pj_home_t($st, $os)) return false;    // partner outside their Home: only opponents may land there
            if (!pj_send_home_entry($st, $pegs, $o)) return false;
        } else {
            pj_send_start($st, $pegs, $o);                      // opponent goes back to Start
        }
    }
    $pegs[$pid] = ['s' => $seat, 'a' => 'T', 'i' => $dest];
    return true;
}

function pj_forward($st, $pegs, $pid, $n) {
    $p = $pegs[$pid];
    $seat = $p['s'];
    if ($p['a'] === 'H') {
        $h = $p['i'] + $n;
        if ($h > 4) return null;
        for ($k = $p['i'] + 1; $k <= $h; $k++) if (pj_home_occ($pegs, $seat, $k) >= 0) return null;
        $pegs[$pid]['i'] = $h;
        return $pegs;
    }
    if ($p['a'] !== 'T') return null;
    $L = pj_track_len($st);
    $t = $p['i'];
    $pr = pj_progress($st, $seat, $t);
    $H = $L - 5;
    if ($pr <= $H && $pr + $n > $H) {
        // The move goes past the home entrance, so it has to go into Home, by exact count.
        $h = $pr + $n - $H - 1;
        if ($h > 4) return null;
        for ($k = 1; $k <= $H - $pr; $k++) {
            $o = pj_track_occ($pegs, ($t + $k) % $L);
            if ($o >= 0 && $pegs[$o]['s'] === $seat) return null;
        }
        for ($k = 0; $k <= $h; $k++) if (pj_home_occ($pegs, $seat, $k) >= 0) return null;
        $pegs[$pid] = ['s' => $seat, 'a' => 'H', 'i' => $h];
        return $pegs;
    }
    for ($k = 1; $k < $n; $k++) {
        $o = pj_track_occ($pegs, ($t + $k) % $L);
        if ($o >= 0 && $pegs[$o]['s'] === $seat) return null;   // can't pass your own peg
    }
    $pegs[$pid]['a'] = 'X';
    if (!pj_land($st, $pegs, $pid, ($t + $n) % $L)) return null;
    return $pegs;
}

function pj_backward($st, $pegs, $pid, $n) {
    $p = $pegs[$pid];
    if ($p['a'] !== 'T') return null;
    $seat = $p['s'];
    $L = pj_track_len($st);
    $t = $p['i'];
    for ($k = 1; $k < $n; $k++) {
        $o = pj_track_occ($pegs, (($t - $k) % $L + $L) % $L);
        if ($o >= 0 && $pegs[$o]['s'] === $seat) return null;
    }
    $pegs[$pid]['a'] = 'X';
    if (!pj_land($st, $pegs, $pid, (($t - $n) % $L + $L) % $L)) return null;
    return $pegs;
}

function pj_out($st, $pegs, $pid) {
    if ($pegs[$pid]['a'] !== 'S') return null;
    $pegs[$pid]['a'] = 'X';
    if (!pj_land($st, $pegs, $pid, pj_start_t($st, $pegs[$pid]['s']))) return null;
    return $pegs;
}

// Joker: your (or a partner's) peg from Start or the track jumps onto any other
// peg on the track. An opponent's peg goes to its Start, a teammate's peg goes to
// the hole right outside its Home. Pegs in Home can't be touched.
function pj_joker($st, $pegs, $src, $tgt) {
    if ($src === $tgt) return null;
    $ps = $pegs[$src];
    $pt = $pegs[$tgt];
    if (!in_array($ps['a'], ['S', 'T'], true) || $pt['a'] !== 'T') return null;
    $dest = $pt['i'];
    $pegs[$src]['a'] = 'X';
    if (pj_team($st, $pt['s']) === pj_team($st, $ps['s'])) {
        if ($dest === pj_home_t($st, $pt['s'])) return null;
        if (!pj_send_home_entry($st, $pegs, $tgt)) return null;
    } else {
        pj_send_start($st, $pegs, $tgt);
    }
    $pegs[$src] = ['s' => $ps['s'], 'a' => 'T', 'i' => $dest];
    return $pegs;
}

// Applies one move description. Returns new pegs or null.
//   ['k' => 'step', 'steps' => [[pegId, spaces, dir(1|-1)], ...]]
//   ['k' => 'out',  'p' => pegId]
//   ['k' => 'joker','p' => pegId, 't' => targetPegId]
function pj_apply($st, $pegs, $move) {
    if ($move['k'] === 'out') return pj_out($st, $pegs, $move['p']);
    if ($move['k'] === 'joker') return pj_joker($st, $pegs, $move['p'], $move['t']);
    foreach ($move['steps'] as [$pid, $n, $dir]) {
        $pegs = $dir > 0 ? pj_forward($st, $pegs, $pid, $n) : pj_backward($st, $pegs, $pid, $n);
        if ($pegs === null) return null;
    }
    return $pegs;
}

// ---------------- legal moves ----------------

// Returns a list of ['move' => ..., 'pegs' => resulting pegs].
// $stopAtFirst: just answer "is there any move" quickly.
function pj_legal_moves($st, $seat, $card, $stopAtFirst = false) {
    $rank = pj_card_rank($card);
    $pegs = $st['pegs'];
    $mine = pj_movable_pegs($st, $seat);
    $out = [];
    $try = function ($move) use ($st, $pegs, &$out, $stopAtFirst) {
        $res = pj_apply($st, $pegs, $move);
        if ($res !== null) { $out[] = ['move' => $move, 'pegs' => $res]; return $stopAtFirst; }
        return false;
    };
    if (in_array($rank, PJ_OUT_RANKS, true)) {
        foreach ($mine as $pid) if ($pegs[$pid]['a'] === 'S') if ($try(['k' => 'out', 'p' => $pid])) return $out;
    }
    if ($rank === 'JK') {
        foreach ($mine as $src) {
            if (!in_array($pegs[$src]['a'], ['S', 'T'], true)) continue;
            foreach ($pegs as $tgt => $pt) {
                if ($pt['a'] !== 'T' || $tgt === $src) continue;
                if ($try(['k' => 'joker', 'p' => $src, 't' => $tgt])) return $out;
            }
        }
        return $out;
    }
    if ($rank === '7') {
        foreach ($mine as $a) if ($try(['k' => 'step', 'steps' => [[$a, 7, 1]]])) return $out;
        for ($x = 1; $x <= 6; $x++)
            foreach ($mine as $a) {
                if (!in_array($pegs[$a]['a'], ['T', 'H'], true)) continue;
                foreach ($mine as $b) {
                    if ($a === $b || !in_array($pegs[$b]['a'], ['T', 'H'], true)) continue;
                    if ($try(['k' => 'step', 'steps' => [[$a, $x, 1], [$b, 7 - $x, 1]]])) return $out;
                }
            }
        return $out;
    }
    if ($rank === '9') {
        for ($x = 1; $x <= 8; $x++)
            foreach ([1, -1] as $dir)
                foreach ($mine as $a) {
                    if (!in_array($pegs[$a]['a'], ['T', 'H'], true)) continue;
                    foreach ($mine as $b) {
                        if ($a === $b || !in_array($pegs[$b]['a'], ['T', 'H'], true)) continue;
                        if ($try(['k' => 'step', 'steps' => [[$a, $x, $dir], [$b, 9 - $x, -$dir]]])) return $out;
                    }
                }
        return $out;
    }
    if ($rank === '8') {
        foreach ($mine as $a) if ($try(['k' => 'step', 'steps' => [[$a, 8, -1]]])) return $out;
        return $out;
    }
    $n = PJ_RANK_VALUE[$rank];
    foreach ($mine as $a) if ($try(['k' => 'step', 'steps' => [[$a, $n, 1]]])) return $out;
    return $out;
}

function pj_has_move($st, $seat, $card) {
    return count(pj_legal_moves($st, $seat, $card, true)) > 0;
}
function pj_playable_flags($st, $seat) {
    $flags = [];
    foreach ($st['seats'][$seat]['hand'] as $card) $flags[] = pj_has_move($st, $seat, $card);
    return $flags;
}

function pj_same_move($a, $b) { return json_encode($a) === json_encode($b); }

// ---------------- turns ----------------

function pj_draw_card(&$st, $seat) {
    if (count($st['draw']) === 0) {
        // Draw pile is empty: collect every played card except each player's
        // last one laid down, and shuffle them into a new draw pile.
        $pile = [];
        foreach ($st['seats'] as $s => $info) {
            $played = $info['played'];
            if (count($played) > 1) {
                $pile = array_merge($pile, array_slice($played, 0, -1));
                $st['seats'][$s]['played'] = array_slice($played, -1);
            }
        }
        for ($i = count($pile) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$pile[$i], $pile[$j]] = [$pile[$j], $pile[$i]];
        }
        $st['draw'] = $pile;
        if (count($pile)) pj_log($st, 'Draw pile reshuffled.');
    }
    if (count($st['draw'])) $st['seats'][$seat]['hand'][] = array_pop($st['draw']);
}

function pj_clear_burn(&$st, $seat) {
    $burn = $st['seats'][$seat]['burn'];
    if ($burn) {
        $st['seats'][$seat]['played'] = array_merge($st['seats'][$seat]['played'], $burn);
        $st['seats'][$seat]['burn'] = [];
    }
}

function pj_check_winner(&$st) {
    $teams = [];
    foreach ($st['seats'] as $s => $info) $teams[$info['team']] = true;
    foreach (array_keys($teams) as $team) {
        $all = true;
        foreach ($st['pegs'] as $p) if (pj_team($st, $p['s']) === $team && $p['a'] !== 'H') { $all = false; break; }
        if ($all) {
            $st['status'] = 'finished';
            $st['winnerTeam'] = $team;
            $names = [];
            foreach ($st['seats'] as $s => $info) if ($info['team'] === $team) $names[] = pj_seat_label($st, $s);
            pj_log($st, implode(' and ', $names) . (count($names) > 1 ? ' win!' : ' wins!'));
            return true;
        }
    }
    return false;
}

function pj_finish_turn(&$st, $seat) {
    pj_draw_card($st, $seat);
    if (!pj_check_winner($st)) $st['turn'] = ($seat + 1) % $st['numSeats'];
    $st['lastActionAt'] = microtime(true);
    $st['version']++;
}

function pj_describe_move($st, $card, $move) {
    $pegColor = function ($pid) use ($st) { return pj_color($st, $st['pegs'][$pid]['s']); };
    $c = pj_card_rank($card);
    $cardName = $c === 'JK' ? 'Joker' : $c;
    if ($move['k'] === 'out') return "$cardName: brought a " . $pegColor($move['p']) . ' peg out';
    if ($move['k'] === 'joker') return "Joker: " . $pegColor($move['p']) . ' peg jumped onto a ' . $pegColor($move['t']) . ' peg';
    $parts = [];
    foreach ($move['steps'] as [$pid, $n, $dir]) $parts[] = $pegColor($pid) . ' ' . ($dir > 0 ? '' : 'back ') . $n;
    return "$cardName: " . implode(', ', $parts);
}

// Plays hand card $cardIdx for $seat with $move. Returns error text or null.
function pj_play(&$st, $seat, $cardIdx, $move) {
    if ($st['status'] !== 'playing') return 'The game is not in progress';
    if ($st['turn'] !== $seat) return "It's not your turn";
    $hand = $st['seats'][$seat]['hand'];
    if (!isset($hand[$cardIdx])) return 'That card is not in your hand';
    $card = $hand[$cardIdx];
    $result = null;
    foreach (pj_legal_moves($st, $seat, $card) as $m) {
        if (pj_same_move($m['move'], $move)) { $result = $m['pegs']; break; }
    }
    if ($result === null) return "That move isn't allowed";
    $desc = pj_describe_move($st, $card, $move);
    $before = $st['pegs'];
    $st['pegs'] = $result;
    array_splice($st['seats'][$seat]['hand'], $cardIdx, 1);
    $st['seats'][$seat]['played'][] = $card;
    if ($move['k'] === 'out') pj_clear_burn($st, $seat);   // an out card played: burn pile moves to the discard pile
    $st['lastMove'] = ['seat' => $seat, 'card' => $card, 'move' => $move, 'before' => pj_peg_positions($before)];
    pj_log($st, pj_seat_label($st, $seat) . ' played ' . $desc . '.');
    pj_finish_turn($st, $seat);
    return null;
}

function pj_peg_positions($pegs) {
    return array_map(function ($p) { return [$p['a'], $p['i']]; }, $pegs);
}

// Burns hand card $cardIdx. Only allowed when no card in hand has a legal move.
// The 5th burned card counts as an out card.
function pj_burn(&$st, $seat, $cardIdx) {
    if ($st['status'] !== 'playing') return 'The game is not in progress';
    if ($st['turn'] !== $seat) return "It's not your turn";
    $hand = $st['seats'][$seat]['hand'];
    if (!isset($hand[$cardIdx])) return 'That card is not in your hand';
    foreach ($hand as $c) if (pj_has_move($st, $seat, $c)) return 'You have a card you can play, so you can\'t burn';
    $card = $hand[$cardIdx];
    array_splice($st['seats'][$seat]['hand'], $cardIdx, 1);
    $st['seats'][$seat]['burn'][] = $card;
    $label = pj_seat_label($st, $seat);
    $before = $st['pegs'];
    $text = $label . ' burned a card (' . count($st['seats'][$seat]['burn']) . ' of 5).';
    $outMove = null;
    if (count($st['seats'][$seat]['burn']) >= 5) {
        // Fifth burn = an out card. Own pegs first, then a partner's.
        $order = array_merge([$seat], array_values(array_diff(pj_team_seats($st, $seat), [$seat])));
        foreach ($order as $s) {
            foreach ($st['pegs'] as $pid => $p) {
                if ($p['s'] !== $s || $p['a'] !== 'S') continue;
                $res = pj_out($st, $st['pegs'], $pid);
                if ($res !== null) { $outMove = ['k' => 'out', 'p' => $pid]; $st['pegs'] = $res; break 2; }
            }
        }
        $text = $label . ' burned a 5th card' . ($outMove ? ', which brought a ' . pj_color($st, $st['pegs'][$outMove['p']]['s']) . ' peg out.' : ' (no peg could come out).');
        pj_clear_burn($st, $seat);
    }
    $st['lastMove'] = ['seat' => $seat, 'card' => $card, 'move' => $outMove ?: ['k' => 'burn'], 'before' => pj_peg_positions($before)];
    pj_log($st, $text);
    pj_finish_turn($st, $seat);
    return null;
}

// ---------------- computer players ----------------

function pj_peg_value($st, $p) {
    if ($p['a'] === 'S') return 0;
    if ($p['a'] === 'H') return 1000 + $p['i'] * 3;
    $L = pj_track_len($st);
    $pr = pj_progress($st, $p['s'], $p['i']);
    if ($pr <= $L - 5) return 60 + $pr;
    return 60 + ($pr - $L);       // past Home but behind Start: has to go around again
}
function pj_position_score($st, $pegs, $seat) {
    $team = pj_team($st, $seat);
    $score = 0;
    foreach ($pegs as $p) {
        $v = pj_peg_value($st, $p);
        $score += (pj_team($st, $p['s']) === $team) ? $v : -0.7 * $v;
    }
    return $score;
}

// Takes one whole turn for a computer seat.
function pj_bot_turn(&$st, $seat) {
    $hand = $st['seats'][$seat]['hand'];
    $best = null; $bestScore = -INF;
    foreach ($hand as $idx => $card) {
        $rank = pj_card_rank($card);
        // Keep Jokers and out cards a bit longer when they're only used as a plain move.
        $cardCost = ['JK' => 25, 'K' => 6, 'Q' => 6, 'J' => 6, 'A' => 6, '7' => 4, '8' => 3, '9' => 3][$rank] ?? 0;
        foreach (pj_legal_moves($st, $seat, $card) as $m) {
            $score = pj_position_score($st, $m['pegs'], $seat) - $cardCost + random_int(0, 100) / 1000;
            if ($score > $bestScore) { $bestScore = $score; $best = [$idx, $m['move']]; }
        }
    }
    if ($best) return pj_play($st, $seat, $best[0], $best[1]);
    // No move: burn the least useful card.
    $keep = ['JK' => 100, 'K' => 50, 'Q' => 50, 'J' => 50, 'A' => 50, '7' => 40, '8' => 35, '9' => 30];
    $burnIdx = 0; $low = INF;
    foreach ($hand as $idx => $card) {
        $v = $keep[pj_card_rank($card)] ?? 10;
        if ($v < $low) { $low = $v; $burnIdx = $idx; }
    }
    return pj_burn($st, $seat, $burnIdx);
}
