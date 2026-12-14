<?php
// ShowPilot — live announcements worker (0.14.42).
//
// ShowPilot's Speak live makes a voice clip; the listener queues each one
// as a job file (plugindata/<repo>/announce/queue/*.json) and starts this
// script in the background. It plays them one at a time over the show:
//
//   1. Download the clip (44.1 kHz stereo WAV, already at the songs'
//      loudness) into plugindata/<repo>/announce/.
//   2. If a song is playing and would end before the announcement, wait for
//      the next song (so it's never cut off by a song change).
//   3. Dip the show's stream (slot 1) from its saved level to duck% of it in
//      small steps over fadeDownMs, with FPP's own "Set Slot Volume".
//   4. "Play Media" the clip on a free stream slot (2-5). FPP mixes the slots
//      itself (PipeWire); only slot 1 drives the show clock, so the lights
//      are untouched.
//   5. Wait for it to finish (or a Stop from ShowPilot), then bring slot 1
//      back to exactly its saved level over fadeUpMs. A shutdown handler puts
//      the level back even if this script dies part-way.
//   6. Report playing / done / skipped / failed to ShowPilot. "playing"
//      carries where in the song the voice starts (voiceAtMs), or from now
//      (voiceInMs) when nothing plays, so phones listening hear it in the
//      same place.
//
// Only on FPP 10.4+ (the listener checks before it says it can do this):
// from 10.4 a slot's volume multiplies with the song's Normalize gain, so
// dipping and restoring it never changes a song's level.
//
// No sudo, no pactl, nothing outside FPP's documented command API.
//
//   php announce.php            (started by the listener; exits when the queue is empty)

$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

const SPA_FPP = 'http://127.0.0.1';
const SPA_SHOW_SLOT = 1;
const SPA_STEP_MS = 50;          // dip/restore step
const SPA_PLAY_LEAD_MS = 250;    // from Play Media to hearing it (pipeline start)
const SPA_SONG_WAIT_EXTRA_S = 15;

function spa_log($m) { sp_log($m, 'announce'); }

function spa_dir() {
    $d = sp_data_dir() . '/announce';
    if (!is_dir($d)) { @mkdir($d, 0700); sp_fix_owner($d); }
    $q = $d . '/queue';
    if (!is_dir($q)) { @mkdir($q, 0700); sp_fix_owner($q); }
    return $d;
}

// ---------------------------------------------------------------- FPP
function spa_fpp_get($path, $timeout = 5) {
    $ctx = stream_context_create(array('http' => array('timeout' => $timeout, 'ignore_errors' => true)));
    $r = @file_get_contents(SPA_FPP . $path, false, $ctx);
    return $r === false ? null : $r;
}

function spa_cmd($command, array $args) {
    $ctx = stream_context_create(array('http' => array(
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => json_encode(array('command' => $command, 'args' => array_map('strval', $args))),
        'timeout' => 5, 'ignore_errors' => true,
    )));
    for ($i = 0; $i < 3; $i++) {
        $r = @file_get_contents(SPA_FPP . '/api/command', false, $ctx);
        if ($r !== false) return $r;
        usleep(200000);
    }
    return null;
}

function spa_status() {
    $r = spa_fpp_get('/api/system/status');
    return $r === null ? null : json_decode($r, true);
}

function spa_slots() {
    $r = spa_fpp_get('/api/command/Media%20Slot%20Status');
    $j = $r === null ? null : json_decode($r, true);
    return is_array($j) ? $j : null;
}

// The level the mixer saved for a slot (Audio page faders); 100 when unset.
function spa_saved_level($slot) {
    $r = spa_fpp_get('/api/pipewire/audio/stream/volumes');
    $j = $r === null ? null : json_decode($r, true);
    $v = is_array($j) && isset($j['slots'][(string)$slot]) ? $j['slots'][(string)$slot] : null;
    return is_int($v) && $v >= 0 && $v <= 100 ? $v : 100;
}

function spa_set_level($slot, $level) {
    spa_cmd('Set Slot Volume', array($slot, max(0, min(100, (int)round($level)))));
}

function spa_ramp($slot, $from, $to, $ms) {
    $steps = max(1, (int)floor($ms / SPA_STEP_MS));
    for ($i = 1; $i <= $steps; $i++) {
        spa_set_level($slot, $from + ($to - $from) * $i / $steps);
        if ($i < $steps) usleep(SPA_STEP_MS * 1000);
    }
}

// ---------------------------------------------------------------- ShowPilot
function spa_report($id, $status, $error = null, array $extra = array()) {
    $body = array('status' => $status) + $extra;
    if ($error !== null) $body['error'] = substr((string)$error, 0, 200);
    sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/announcements/' . $id . '/status', json_encode($body), 'application/json', 5);
}

function spa_download($id) {
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'GET', '/api/plugin/announcements/' . $id . '/audio', null, 'application/json', 20);
    if ($r === null || $r['status'] !== 200 || $r['body'] === null) throw new Exception('download failed (HTTP ' . ($r['status'] ?? 0) . ')');
    $b = $r['body'];
    if (strlen($b) < 64 || strlen($b) > 40 * 1024 * 1024 || substr($b, 0, 4) !== 'RIFF') throw new Exception('not a WAV clip');
    $file = spa_dir() . '/' . $id . '.wav';
    if (!sp_write_private_file($file, $b)) throw new Exception('could not save the clip');
    @chmod($file, 0644);   // fppd plays it
    return $file;
}

// ---------------------------------------------------------------- stop
// The listener writes announce/stop (ShowPilot's Stop, or a newer one that
// replaces this one); anything started before it is stopped.
// The file holds the time of the Stop (microtime) so a job queued in the
// same second right after it isn't stopped too.
function spa_stopped_since($t) {
    $v = @file_get_contents(spa_dir() . '/stop');
    return $v !== false && is_numeric(trim($v)) && (float)trim($v) >= (float)$t;
}

// ---------------------------------------------------------------- play one
$spaRestore = null;   // array(slot, level) while dipped
register_shutdown_function(function () {
    global $spaRestore;
    if ($spaRestore) { spa_set_level($spaRestore[0], $spaRestore[1]); spa_log('restored the show level after an unexpected stop'); }
});

function spa_free_slot() {
    $slots = spa_slots();
    if ($slots === null) return null;
    foreach ($slots as $s) {
        if (isset($s['slot']) && $s['slot'] >= 2 && ($s['status'] ?? '') !== 'playing') return (int)$s['slot'];
    }
    return null;
}

function spa_slot_playing($slot) {
    $slots = spa_slots();
    if ($slots === null) return false;
    foreach ($slots as $s) if ((int)($s['slot'] ?? 0) === $slot) return ($s['status'] ?? '') === 'playing';
    return false;
}

function spa_song_ms($st) {
    return ($st && isset($st['milliseconds_elapsed'])) ? (int)$st['milliseconds_elapsed'] : null;
}

function spa_play(array $job, $file, $startedAt) {
    global $spaRestore;
    $dur = max(0, (int)$job['durationMs']);
    $fd = max(0, min(3000, (int)$job['fadeDownMs']));
    $fu = max(0, min(5000, (int)$job['fadeUpMs']));
    $duck = max(0, min(100, (int)$job['duck']));
    $need = $fd + $dur + $fu + 500;

    // A song that would end first: say it over the start of the next one.
    $deadline = time() + 600;
    for (;;) {
        if (spa_stopped_since($startedAt)) return array('skipped', 'stopped from ShowPilot');
        if (time() > $deadline) return array('failed', 'the show never had room for it');
        $st = spa_status();
        $playing = $st && ($st['status_name'] ?? '') === 'playing';
        $left = $playing && isset($st['seconds_remaining']) ? (int)$st['seconds_remaining'] * 1000 : null;
        if ($playing && $left !== null && $left < $need) {
            $song = $st['current_song'] ?? '';
            spa_log("waiting for the next song (" . round($left / 1000) . " s left, needs " . round($need / 1000) . " s)");
            $until = time() + (int)ceil($left / 1000) + SPA_SONG_WAIT_EXTRA_S;
            while (time() < $until) {
                usleep(250000);
                if (spa_stopped_since($startedAt)) return array('skipped', 'stopped from ShowPilot');
                $s2 = spa_status();
                if (!$s2 || ($s2['status_name'] ?? '') !== 'playing' || ($s2['current_song'] ?? '') !== $song) break;
            }
            sleep(1);
            continue;
        }
        break;
    }

    $slot = spa_free_slot();
    if ($slot === null) return array('failed', 'no free stream slot (2-5) on FPP');
    spa_set_level($slot, 100);   // the voice at full; applies when it starts

    $st = spa_status();
    $overSong = $st && ($st['status_name'] ?? '') === 'playing';
    $level = spa_saved_level(SPA_SHOW_SLOT);
    if ($overSong && $duck < 100) {
        $spaRestore = array(SPA_SHOW_SLOT, $level);
        spa_ramp(SPA_SHOW_SLOT, $level, $level * $duck / 100, $fd);
    }
    $r = spa_cmd('Play Media', array($file, 1, 0, $slot));
    if ($r === null || stripos($r, 'Playing') === false) {
        if ($spaRestore) { spa_set_level(SPA_SHOW_SLOT, $level); $spaRestore = null; }
        return array('failed', 'FPP could not play it (' . trim(substr((string)$r, 0, 120)) . ')');
    }
    $songMs = $overSong ? spa_song_ms(spa_status()) : null;
    $extra = $songMs !== null ? array('voiceAtMs' => $songMs + SPA_PLAY_LEAD_MS) : array('voiceInMs' => SPA_PLAY_LEAD_MS);
    spa_report($job['id'], 'playing', null, $extra);
    spa_log("speaking on slot $slot" . ($spaRestore ? " (show dipped to $duck%)" : '') . ', ' . round($dur / 1000, 1) . ' s');

    // Started? Then until it ends, Stop, or well past its length.
    $t0 = microtime(true);
    $started = false;
    $cut = null;
    for (;;) {
        usleep(250000);
        if (spa_stopped_since($startedAt)) { spa_cmd('Stop Media Slot', array($slot)); $cut = 'stopped from ShowPilot'; break; }
        $on = spa_slot_playing($slot);
        if ($on) $started = true;
        $el = (microtime(true) - $t0) * 1000;
        if ($started && !$on) break;
        if (!$started && $el > 5000) { $cut = 'it never started on FPP'; break; }
        if ($el > $dur + 10000) { spa_cmd('Stop Media Slot', array($slot)); spa_log('still playing well past its length; stopped it'); break; }
    }

    if ($spaRestore) {
        $from = $level * $duck / 100;
        if ($cut) spa_set_level(SPA_SHOW_SLOT, $level); else spa_ramp(SPA_SHOW_SLOT, $from, $level, $fu);
        $spaRestore = null;
    }
    if ($cut === 'it never started on FPP') return array('failed', $cut);
    return $cut ? array('skipped', $cut) : array('done', null);
}

// ---------------------------------------------------------------- main
$lock = @fopen(spa_dir() . '/announce.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);   // one worker at a time

for (;;) {
    $jobs = glob(spa_dir() . '/queue/*.json');
    if (!$jobs) break;
    sort($jobs);
    $jf = $jobs[0];
    $job = json_decode((string)@file_get_contents($jf), true);
    @unlink($jf);
    if (!is_array($job) || !isset($job['id']) || !preg_match('/^[a-f0-9]{16}$/', $job['id'])) continue;
    $startedAt = isset($job['queuedAt']) ? (float)$job['queuedAt'] : time();
    if (spa_stopped_since($startedAt)) { spa_report($job['id'], 'skipped', 'stopped from ShowPilot'); continue; }
    $file = null;
    try {
        $file = spa_download($job['id']);
        list($status, $why) = spa_play($job, $file, $startedAt);
    } catch (Exception $e) {
        list($status, $why) = array('failed', $e->getMessage());
    }
    if ($status !== 'done') spa_log("\"{$job['id']}\" $status: $why");
    spa_report($job['id'], $status, $why);
    if ($file) @unlink($file);
}
