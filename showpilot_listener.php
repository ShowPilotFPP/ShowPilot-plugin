<?php
// ============================================================
// ShowPilot FPP Plugin — Listener
// Runs as a background service on FPP. Polls FPP status and
// ShowPilot server; queues sequences when viewers vote/request.
// ============================================================

// Plugin version is defined in version.php — DO NOT hardcode here.
// See that file for why we centralized it. Including with require_once
// (not include_once) so a missing version file is a hard error rather
// than silently running with $PLUGIN_VERSION undefined.
require_once __DIR__ . '/version.php';

// This script is a long-lived background daemon (spawned via postStart.sh
// with `setsid php ...`), never a web-accessible page. If a request somehow
// reaches it through the web server — direct URL hit, misconfigured routing,
// whatever — the `while (true)` polling loop further down would tie up a
// PHP-FPM/mod_php worker indefinitely. Bail out immediately for any SAPI
// other than CLI, before any of the FPP includes below run.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("ShowPilot listener runs as a background service only — not accessible via the web server.\n");
}

$skipJSsettings = true;
require_once __DIR__ . '/showpilot_common.php';
require_once __DIR__ . '/showpilot_sync.php';   // automatic sync record (0.14.35)

function logEntry($data) {
    sp_log($data);
}

function logEntry_verbose($data) {
    if (!empty($GLOBALS['cfg']['verboseLogging'])) {
        sp_log($data);
    }
}

// ============================================================
// Init defaults
// ============================================================

logEntry("Starting ShowPilot Blackbox v" . $PLUGIN_VERSION);

WriteSettingToFile("pluginVersion", urlencode($PLUGIN_VERSION), SP_SETTINGS_KEY);

// showToken is deliberately absent: it lives in plugindata/, not config/.
$defaults = array(
    'serverUrl'             => '',
    'remotePlaylist'        => '',
    'interruptSchedule'     => 'false',
    'requestFetchTime'      => '3',
    'additionalWaitTime'    => '0',
    'fppStatusCheckTime'    => '0.5',
    'heartbeatIntervalSec'  => '15',
    'verboseLogging'        => 'false',
    'listenerEnabled'       => 'true',
    'listenerRestarting'    => 'false',
);
$pluginSettings = sp_read_config();
foreach ($defaults as $key => $val) {
    if (sp_setting($pluginSettings, $key) === '') {
        WriteSettingToFile($key, urlencode($val), SP_SETTINGS_KEY);
    }
}

function loadRuntimeSettings() {
    $s = sp_read_config();
    if (empty($s)) return null;
    $rawUrl = rtrim(sp_setting($s, 'serverUrl'), '/');
    $serverUrl = sp_server_url($s);
    if ($rawUrl !== '' && $serverUrl === '') {
        logEntry("WARNING - ShowPilot Server URL '$rawUrl' is not a plain http(s) URL; ignoring it.");
    }
    return array(
        'serverUrl'            => $serverUrl,
        'showToken'            => sp_get_show_token(),
        'remotePlaylist'       => sp_setting($s, 'remotePlaylist'),
        'interruptSchedule'    => sp_setting($s, 'interruptSchedule') === 'true',
        'requestFetchTime'     => max(1, intval(sp_setting($s, 'requestFetchTime'))),
        'additionalWaitTime'   => max(0, intval(sp_setting($s, 'additionalWaitTime'))),
        'fppStatusCheckTime'   => max(0.5, floatval(sp_setting($s, 'fppStatusCheckTime'))),
        'heartbeatIntervalSec' => max(5, intval(sp_setting($s, 'heartbeatIntervalSec'))),
        'verboseLogging'       => sp_setting($s, 'verboseLogging') === 'true',
        'connectionMode'       => sp_setting($s, 'connectionMode', 'self'),
    );
}

$cfg = loadRuntimeSettings();
if ($cfg === null) {
    logEntry("FATAL - Unable to read plugin config. Exiting.");
    exit(1);
}

logEntry("ShowPilot Server URL: " . $cfg['serverUrl']);
logEntry("Remote Playlist: " . $cfg['remotePlaylist']);
logEntry("Interrupt Schedule: " . ($cfg['interruptSchedule'] ? 'yes' : 'no'));
logEntry("Request Fetch Time: " . $cfg['requestFetchTime'] . "s");
logEntry("FPP Status Check Time: " . $cfg['fppStatusCheckTime'] . "s");

if (empty($cfg['serverUrl']) || empty($cfg['showToken'])) {
    logEntry("WARNING - ShowPilot Server URL or Show Token is empty. Plugin will idle until configured.");
}

// ============================================================
// API helpers
// ============================================================

// Returns the decoded JSON body of a 2xx response, or null.
$spLastRttMs = null;   // round trip of the last good request (ofReportNext)

function ofHttp($method, $path, $body = null) {
    global $cfg, $spLastRttMs;

    $t0 = microtime(true);
    $r = sp_http($cfg['serverUrl'], $cfg['showToken'], $method, $path,
        $body === null ? null : json_encode($body));
    if ($r === null) return null;
    if ($r['body'] !== null && $r['status'] >= 200 && $r['status'] < 300) {
        $spLastRttMs = (int)round((microtime(true) - $t0) * 1000);
    }

    if ($r['body'] === null) {
        logEntry_verbose("ERROR - Request to $path failed");
        return null;
    }
    if ($r['status'] >= 300 && $r['status'] < 400) {
        logEntry("ERROR - ShowPilot server redirected $path (HTTP " . $r['status']
            . "). Enter the server's final URL (e.g. https://) as the ShowPilot Server URL.");
        return null;
    }
    if ($r['status'] < 200 || $r['status'] >= 300) {
        logEntry_verbose("ERROR - $path returned HTTP " . $r['status']);
        return null;
    }

    $decoded = json_decode($r['body']);
    if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        logEntry("ERROR - Invalid JSON from $path: " . json_last_error_msg());
        return null;
    }
    return $decoded;
}

// Get consolidated state from ShowPilot (mode, winning vote, next queued request)
// $peek: only the mode is wanted, so ask ShowPilot (v0.33.249+) not to hand
// anything out. Older servers ignore it and answer in full, as before.
function ofGetState($peek = false) {
    return ofHttp('GET', '/api/plugin/state' . ($peek ? '?peek=1' : ''));
}

// Tell ShowPilot what's currently playing
// $readAtMs (0.14.45): this Pi's clock when the status was read, as for
// positions, so ShowPilot (0.33.288-beta.19+) sets the song's start from the
// read time, not the arrival. A float: an epoch in ms overflows a 32-bit int.
function ofReportPlaying($sequenceName, $secondsPlayed = null, $readAtMs = null) {
    global $spLastRttMs;
    $payload = array('sequence' => $sequenceName);
    if ($secondsPlayed !== null) {
        $payload['seconds_played'] = $secondsPlayed;
    }
    if ($readAtMs !== null) $payload['at'] = round($readAtMs);
    if ($spLastRttMs !== null) $payload['rttMs'] = $spLastRttMs;
    return ofHttp('POST', '/api/plugin/playing', $payload);
}

// Tell ShowPilot the live FPP playback position. Called on every loop
// iteration (~2x/sec) so the server has near-real-time tracking of
// where FPP's audio output actually is. Phones use this as the
// authoritative anchor for playback sync, replacing extrapolation
// from a fixed track-start timestamp. This is what gives speaker-
// accurate sync — FPP's seconds_played reflects where its hardware
// audio output is, including buffer delay, so phones aligning to
// this number naturally match what the speakers are emitting.
//
// Designed to be cheap on both sides: small payload, fire-and-forget
// (we don't care about the response). If a request times out or the
// server is unreachable, we just skip it and try again next tick —
// no retry, no backoff, no logging spam. The next 500ms tick has
// fresher data anyway.
//
// $readAtMs (0.14.43+): this Pi's clock (epoch ms) when FPP's status was read.
// With rttMs (the last round trip), ShowPilot works out when the position was
// read in its own clock, so a slow or uneven trip over the internet (a hosted
// show) doesn't leave phones following a stale position. Older servers
// ignore both fields.
function ofReportPosition($sequenceName, $secondsPlayed, $readAtMs = null) {
    global $spLastRttMs;
    $body = array(
        'sequence' => $sequenceName,
        'position' => $secondsPlayed,
    );
    // A float, not (int): on 32-bit PHP (Raspbian on a Pi) an epoch in ms
    // (~1.8e12) overflows an int and the server rightly ignores it (0.14.44).
    if ($readAtMs !== null) $body['at'] = round($readAtMs);
    if ($spLastRttMs !== null) $body['rttMs'] = $spLastRttMs;
    return ofHttp('POST', '/api/plugin/position', $body);
}

// Tell ShowPilot what's scheduled next. $exact = true means the value comes
// from FPP's live play order (shuffle included) and is the truth -- an empty
// name then means "nothing knowable is next", so ShowPilot must not guess
// from playlist order. Older servers ignore the extra field.
function ofReportNext($sequenceName, $exact = false, $startsInMs = null, $returnPoint = false) {
    global $spLastRttMs;
    $body = array(
        'sequence' => $sequenceName,
        'exact'    => (bool)$exact,
    );
    // The schedule continues with this song once the requests are done (a
    // new playlist started under them at a changeover). Servers that don't
    // know the field ignore it.
    if ($returnPoint) $body['returnPoint'] = true;
    // When it starts (ShowPilot v0.33.284-master.8+; older servers ignore
    // it), with the last request's round trip so the server can allow for
    // the time this one takes to arrive.
    if ($startsInMs !== null) {
        $body['startsInMs'] = $startsInMs;
        if ($spLastRttMs !== null) $body['rttMs'] = $spLastRttMs;
    }
    return ofHttp('POST', '/api/plugin/next', $body);
}

// This FPP's own address on the network it reaches the internet through, or
// null (none, not a private one, or a hosted ShowPilot). "Connecting" a UDP
// socket only makes the system pick a route; nothing is sent.
function sp_lan_address() {
    global $cfg;
    if (($cfg['connectionMode'] ?? 'self') === 'hosted') return null;
    $s = @stream_socket_client('udp://192.0.2.1:9', $errno, $errstr, 1);
    if (!$s) return null;
    $name = @stream_socket_get_name($s, false);
    fclose($s);
    if (!is_string($name) || !preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $name, $m)) return null;
    $private = filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && !filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE);
    return $private ? $m[1] : null;
}

// Every private address of this FPP, $first first, at most 8. Containers' and
// VPNs' own networks are left out. Read again once a minute.
function sp_lan_addresses($first = null) {
    global $cfg;
    static $kept = null, $at = 0;
    if (($cfg['connectionMode'] ?? 'self') === 'hosted') return array();
    if ($kept === null || time() - $at >= 60) {
        $kept = sp_parse_addresses((string)@shell_exec('ip -4 -o addr show scope global 2>/dev/null'));
        $at = time();
    }
    return array_slice(array_values(array_unique(array_merge($first !== null ? array($first) : array(), $kept))), 0, 8);
}
function sp_parse_addresses($text) {
    $out = array();
    foreach (explode("\n", $text) as $line) {
        if (!preg_match('#^\d+:\s+(\S+)\s+inet (\d+\.\d+\.\d+\.\d+)/#', $line, $m)) continue;
        if (preg_match('/^(docker|br-|veth|tun|wg|tailscale)/', $m[1])) continue;
        if (filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE)) $out[] = $m[2];
    }
    return $out;
}

// Heartbeat
function ofHeartbeat() {
    global $PLUGIN_VERSION;
    $hb = array('pluginVersion' => $PLUGIN_VERSION);
    // What this FPP can do beyond the plugin API (0.14.42): 'announce' =
    // live announcements mixed over the show (scripts/announce.php).
    if (sp_announce_supported()) $hb['features'][] = 'announce';
    // 'files' (0.14.51, ShowPilot v0.33.291-beta.10+) = the audio daemon can
    // connect out to a ShowPilot that can't reach this FPP, for the live
    // position and for the Virtual Show's files. ShowPilot asks for it below.
    if (sp_link_supported()) $hb['features'][] = 'files';
    // Where this FPP is on the home network (0.14.49, ShowPilot
    // v0.33.291-beta.5+), for a Server URL that goes through a tunnel or
    // proxy: ShowPilot then only sees the proxy's address. Older servers
    // ignore it. A hosted ShowPilot couldn't use it, so it isn't sent there.
    $lan = sp_lan_address();
    if ($lan !== null) $hb['lanAddress'] = $lan;
    // All of them (0.14.50, ShowPilot v0.33.291-beta.6+): with a home and a
    // show network, ShowPilot may reach only one, and not always the one
    // above. It uses whichever answers.
    $all = sp_lan_addresses($lan);
    if ($all) $hb['lanAddresses'] = $all;
    $resp = ofHttp('POST', '/api/plugin/heartbeat', $hb);
    if ($resp !== null) {
        sp_update_notice($resp);
        // Show buttons (ShowPilot v0.33.278-master.12+): older servers don't
        // send the field, so the plugin never asks them for presses.
        sp_show_buttons_set(isset($resp->showButtons) && $resp->showButtons === true);
        // FPP Monitor (ShowPilot v0.33.278-master.13+): older servers don't ask.
        sp_fpp_monitor_set(isset($resp->fppMonitor) && $resp->fppMonitor === true);
        // Live announcements (ShowPilot v0.33.288-beta.13+): only asked for
        // when this FPP said it can do them.
        sp_announce_set(isset($resp->announce) && $resp->announce === true);
        // Only true when ShowPilot tried this FPP's addresses and got nowhere.
        sp_link_set(isset($resp->link) && $resp->link === true);
    }
    return $resp;
}

// Tells the audio daemon whether ShowPilot asked for its outgoing connections
// (see "Outbound link" in showpilot_audio.js): a file it looks for every few
// seconds, written only when the answer changes.
function sp_link_file() { return sp_data_dir() . '/linkWanted'; }
function sp_link_supported() {
    global $cfg;
    return ($cfg['connectionMode'] ?? 'self') !== 'hosted' && is_file(__DIR__ . '/showpilot_carry.js');
}
function sp_link_set($on) {
    static $was = null;
    $on = $on && sp_link_supported();
    if ($on === $was) return;
    if ($on) {
        if (@file_put_contents(sp_link_file(), "ShowPilot can't reach this FPP\n") === false) return;
        logEntry("[link] ShowPilot can't reach this FPP on the network, so this FPP connects to it instead");
    } else {
        if (is_file(sp_link_file())) @unlink(sp_link_file());
        if ($was) logEntry("[link] ShowPilot doesn't need this FPP to connect to it any more");
    }
    $was = $on;
}

// ============================================================
// Live announcements (v0.14.42+)
// ============================================================
// ShowPilot's Speak live: the show speakers say something over whatever is
// playing, with the song dipped underneath. While the heartbeat answer says
// announce: true, every loop tick asks GET /api/plugin/announcements →
//   { announcements: [ {id, durationMs, interrupt, duck, fadeDownMs, fadeUpMs, audio} ], stopSeq }
// Each one becomes a job file in plugindata/<repo>/announce/queue and
// scripts/announce.php (started in the background, one at a time) plays it
// with FPP's own stream-slot commands, so this loop is never held up. A
// changed stopSeq (Stop in ShowPilot, or a newer announcement that cuts in)
// writes announce/stop, which the worker checks.
//
// Only offered on FPP 10.4+ where "Media Slot Status" answers: from 10.4 a
// slot's volume multiplies with the song's own Normalize gain, so the dip
// and the return never change a song's level, and only slot 1 drives the
// show clock, so the lights are untouched.
$announceWanted = false;
$announceStopSeq = null;

function sp_announce_supported() {
    static $cache = array('at' => 0, 'ok' => false);
    if (time() - $cache['at'] < 600) return $cache['ok'];
    $first = $cache['at'] === 0;
    $cache['at'] = time();
    $major = function_exists('getFPPMajorVersion') ? (int)getFPPMajorVersion() : 0;
    $minor = function_exists('getFPPMinorVersion') ? (int)getFPPMinorVersion() : 0;
    $ok = $major > 10 || ($major === 10 && $minor >= 4);
    if ($ok) {
        $ctx = stream_context_create(array('http' => array('timeout' => 3, 'ignore_errors' => true)));
        $r = @file_get_contents('http://127.0.0.1/api/command/Media%20Slot%20Status', false, $ctx);
        $j = $r === false ? null : json_decode($r, true);
        $ok = is_array($j) && count($j) > 0;
    }
    if ($first || $ok !== $cache['ok']) {
        logEntry($ok ? "[announce] this FPP can play live announcements" : "[announce] live announcements need FPP 10.4 or newer with its media stream slots");
    }
    $cache['ok'] = $ok;
    return $ok;
}

function sp_announce_set($on) {
    global $announceWanted;
    if ($on === $announceWanted) return;
    $announceWanted = $on;
    logEntry($on ? "[announce] live announcements are on; checking for them" : "[announce] live announcements are off");
}

function sp_announce_dir() {
    $d = sp_data_dir() . '/announce';
    if (!is_dir($d)) { @mkdir($d, 0700); sp_fix_owner($d); }
    if (!is_dir($d . '/queue')) { @mkdir($d . '/queue', 0700); sp_fix_owner($d . '/queue'); }
    return $d;
}

function sp_announce_stop($why) {
    $d = sp_announce_dir();
    sp_write_private_file($d . '/stop', sprintf('%.6f', microtime(true)));
    foreach (glob($d . '/queue/*.json') ?: array() as $f) @unlink($f);
    logEntry("[announce] $why");
}

function sp_announce_tick() {
    global $announceWanted, $announceStopSeq;
    if (!$announceWanted) return;
    $resp = ofHttp('GET', '/api/plugin/announcements');
    if ($resp === null) return;
    if (isset($resp->announce) && $resp->announce === false) sp_announce_set(false);
    if (isset($resp->stopSeq) && is_int($resp->stopSeq)) {
        if ($announceStopSeq !== null && $resp->stopSeq !== $announceStopSeq) sp_announce_stop('stopped from ShowPilot');
        $announceStopSeq = $resp->stopSeq;
    }
    $d = sp_announce_dir();
    $list = (isset($resp->announcements) && is_array($resp->announcements)) ? $resp->announcements : array();
    foreach ($list as $a) {
        $id = (isset($a->id) && is_string($a->id)) ? $a->id : '';
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) continue;
        if (!empty($a->interrupt)) sp_announce_stop('a newer announcement cuts in');
        $now = microtime(true);
        $job = array(
            'id' => $id, 'queuedAt' => $now,
            'durationMs' => max(0, min(300000, intval($a->durationMs ?? 0))),
            'duck' => max(0, min(100, intval($a->duck ?? 25))),
            'fadeDownMs' => max(0, min(3000, intval($a->fadeDownMs ?? 500))),
            'fadeUpMs' => max(0, min(5000, intval($a->fadeUpMs ?? 1000))),
        );
        sp_write_private_file($d . '/queue/' . sprintf('%.6f', $now) . '-' . $id . '.json', json_encode($job));
    }
    // Start the worker when jobs wait and none is running (it holds the lock).
    // Checked every tick, so a job queued just as a worker was finishing
    // isn't left behind.
    if (!glob($d . '/queue/*.json')) return;
    $lock = @fopen($d . '/announce.lock', 'c');
    if ($lock === false) return;
    $free = flock($lock, LOCK_EX | LOCK_NB);
    if ($free) flock($lock, LOCK_UN);
    fclose($lock);
    if (!$free) return;
    @shell_exec('/usr/bin/setsid /usr/bin/php ' . escapeshellarg(__DIR__ . '/scripts/announce.php')
        . ' </dev/null >>' . escapeshellarg(sp_log_file()) . ' 2>&1 9<&- &');
}

// ============================================================
// Show buttons (v0.14.25+)
// ============================================================
// Visitors press buttons on the viewer page; ShowPilot queues each press and
// this plugin runs it in FPP. While the heartbeat says buttons are on, every
// loop tick (about twice a second, also while FPP is idle) asks ShowPilot
// for waiting presses: GET /api/plugin/show-buttons →
//   { presses: [ {id, command, args: [..]} ], showButtons: true|false }
// Only the commands below are ever run, whatever the server sends, and
// each runs through FPP's own POST /api/command (JSON, so names with spaces
// or slashes need no URL encoding). Custom Triggers use the same queue.
// FSEQ Effect Start (0.14.46+): a sequence (.fseq) played as an effect,
// args [sequence, loop, background]; ShowPilot v0.33.288-beta.20+ sends it
// for an effect named *.fseq.
$showButtonsWanted = false;
$SP_SHOW_BUTTON_COMMANDS = array('Effect Start', 'FSEQ Effect Start', 'Trigger Command Preset', 'Run Script');

function sp_show_buttons_set($on) {
    global $showButtonsWanted;
    if ($on === $showButtonsWanted) return;
    $showButtonsWanted = $on;
    logEntry($on ? "[buttons] show buttons are on; checking for presses"
                 : "[buttons] show buttons are off; stopped checking for presses");
}

function sp_run_fpp_command($command, $args) {
    $options = array('http' => array(
        'method'  => 'POST',
        'header'  => "Content-Type: application/json\r\n",
        'content' => json_encode(array('command' => $command, 'args' => $args)),
        'timeout' => 5,
        'ignore_errors' => true,
    ));
    $result = @file_get_contents('http://127.0.0.1/api/command', false, stream_context_create($options));
    $status = 0;
    if (isset($http_response_header) && is_array($http_response_header) && isset($http_response_header[0])
        && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
        $status = intval($m[1]);
    }
    return array('ok' => $result !== false && $status >= 200 && $status < 300, 'status' => $status,
                 'body' => $result === false ? '' : trim(substr($result, 0, 200)));
}

function sp_show_buttons_tick() {
    global $showButtonsWanted, $SP_SHOW_BUTTON_COMMANDS;
    if (!$showButtonsWanted) return;
    $resp = ofHttp('GET', '/api/plugin/show-buttons');
    if ($resp === null) return;
    if (isset($resp->showButtons) && $resp->showButtons === false) sp_show_buttons_set(false);
    if (!isset($resp->presses) || !is_array($resp->presses)) return;
    foreach ($resp->presses as $p) {
        $command = (isset($p->command) && is_string($p->command)) ? $p->command : '';
        if (!in_array($command, $SP_SHOW_BUTTON_COMMANDS, true)) {
            logEntry("[buttons] ignored a press with an unsupported command");
            continue;
        }
        $args = array();
        if (isset($p->args) && is_array($p->args)) {
            foreach ($p->args as $a) {
                if (!is_string($a) && !is_int($a) && !is_bool($a)) continue;
                $args[] = substr(is_bool($a) ? ($a ? 'true' : 'false') : (string)$a, 0, 256);
            }
        }
        if (count($args) === 0 || $args[0] === '') {
            logEntry("[buttons] ignored a press with no name to run");
            continue;
        }
        $r = sp_run_fpp_command($command, $args);
        if ($r['ok']) logEntry("[buttons] ran $command: " . $args[0]);
        else logEntry("[buttons] ERROR: $command '" . $args[0] . "' failed (HTTP " . $r['status'] . "): " . $r['body']);
    }
}

// Update notice (v0.14.22+). ShowPilot (v0.33.249-beta.18+) answers the
// heartbeat with the newest plugin version (pluginLatest) and the oldest one
// it works properly with (pluginRequired). When this plugin is older, write
// <config>/showpilot-update.json; the fppd part of the plugin shows its
// message as an FPP warning (banner on every FPP page) and this plugin's
// page shows it too. Up to date, or an older server that doesn't say:
// the file is removed and the warning goes away.
function sp_update_notice($resp) {
    global $PLUGIN_VERSION, $settings;
    $file = $settings['configDirectory'] . '/showpilot-update.json';
    $ver = function ($v) {
        return (is_string($v) && preg_match('/^\d+\.\d+\.\d+$/', $v)) ? $v : null;
    };
    $latest = $ver(isset($resp->pluginLatest) ? $resp->pluginLatest : null);
    $required = $ver(isset($resp->pluginRequired) ? $resp->pluginRequired : null);
    $message = '';
    if ($required !== null && version_compare($PLUGIN_VERSION, $required, '<')) {
        $message = 'ShowPilot plugin v' . $PLUGIN_VERSION . ' is too old for your ShowPilot server, which needs v' . $required
            . ' or newer (newest: v' . ($latest !== null ? $latest : $required) . '). Update it in the Plugin Manager.';
    } elseif ($latest !== null && version_compare($PLUGIN_VERSION, $latest, '<')) {
        $message = 'A ShowPilot plugin update is available: v' . $latest . ' (installed: v' . $PLUGIN_VERSION . '). Update it in the Plugin Manager.';
    }
    $current = @file_get_contents($file);
    $currentMsg = '';
    if ($current !== false) {
        $j = json_decode($current, true);
        if (is_array($j) && isset($j['message']) && is_string($j['message'])) $currentMsg = $j['message'];
    }
    if ($message === '') {
        if ($current !== false) {
            @unlink($file);
            logEntry("[update] plugin is up to date; update notice removed");
        }
        return;
    }
    if ($message === $currentMsg) return;
    $tmp = $file . '.tmp';
    $json = json_encode(array('message' => $message, 'installed' => $PLUGIN_VERSION, 'latest' => $latest, 'required' => $required), JSON_PRETTY_PRINT);
    if (@file_put_contents($tmp, $json) === false) {
        logEntry("[update] ERROR: could not write $tmp");
        return;
    }
    // World-readable: fppd reads it and may run as a different user.
    @chmod($tmp, 0644);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        logEntry("[update] ERROR: could not update $file");
        return;
    }
    logEntry("[update] " . $message);
}

// ============================================================
// FPP Monitor (v0.14.26+)
// ============================================================
// ShowPilot's FPP Monitor page shows this FPP's status and offers a few
// controls. ShowPilot never connects to FPP; while the heartbeat says
// fppMonitor, this plugin sends a snapshot of FPP's own status calls:
//   POST /api/plugin/fpp-status { status, multisync, disk, now, playlists?, presets?, results?, remoteStatus? }
// and runs the controls in the answer ({commands: [{id, action, name?}],
// nextInSec}). ShowPilot asks for a report every 5 s, or every second while
// someone has the page open. Only the five actions below are ever run;
// results go back in the next snapshot.
$fppMonitorWanted = false;
$fppMonitorNextAt = 0.0;
$fppMonitorListsAt = 0;
$fppMonitorResults = array();

function sp_fpp_monitor_set($on) {
    global $fppMonitorWanted, $fppMonitorNextAt, $fppMonitorListsAt;
    if ($on === $fppMonitorWanted) return;
    $fppMonitorWanted = $on;
    $fppMonitorNextAt = 0.0;
    $fppMonitorListsAt = 0;
    logEntry($on ? "[fpp-monitor] ShowPilot asked for FPP status; reporting" : "[fpp-monitor] stopped reporting FPP status");
}

// GET one of FPP's own API calls on this machine; decoded as arrays, or null.
function sp_fpp_get_json($path) {
    $ctx = stream_context_create(array('http' => array('timeout' => 3, 'ignore_errors' => true)));
    $r = @file_get_contents('http://127.0.0.1' . $path, false, $ctx);
    if ($r === false) return null;
    $j = json_decode($r, true);
    return is_array($j) ? $j : null;
}

// MultiSync remotes' own status (v0.14.27+, ShowPilot v0.33.278-master.15+).
// Every 15 s while the FPP Monitor is wanted, ask each FPP this one sees on
// the show network for its /api/system/status, all at once (curl_multi).
// Only FPP systems (MultiSync typeId 1-0x7F, any mode) at private IPv4
// addresses, at most 16, one request per FPP (see below). A remote that
// doesn't answer is sent as null (ShowPilot shows it offline). Each answer
// is cut down to what ShowPilot shows: state, sequence, CPU, memory, sensors
// (temperatures), uptime and platform.
//
// This runs inside the listener loop, which also fetches the vote winner /
// next request in the last few seconds of a song, so it must never hold the
// loop for long:
//   - 0.5 s connect / 1 s total limit (FPPs on the show LAN answer in ms);
//   - a remote that didn't answer is skipped (sent as null) for 60 s, so a
//     powered-off remote doesn't cost a timeout every 15 s;
//   - no asking at all while a song is within Request Fetch Time + 3 s of its
//     end; the last answers are re-sent instead.
$fppRemoteStatus = array();
$fppRemoteStatusAt = 0;
$fppRemoteDownUntil = array();
define('SP_REMOTE_RETRY_SEC', 60);

function sp_is_private_ipv4($ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return false;
    return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) && strpos($ip, '127.') !== 0;
}

function sp_trim_remote_status($j) {
    if (!is_array($j)) return null;
    $adv = (isset($j['advancedView']) && is_array($j['advancedView'])) ? $j['advancedView'] : array();
    $util = (isset($adv['Utilization']) && is_array($adv['Utilization'])) ? $adv['Utilization'] : array();
    $sensors = array();
    if (isset($j['sensors']) && is_array($j['sensors'])) {
        foreach (array_slice($j['sensors'], 0, 30) as $s) {
            if (!is_array($s)) continue;
            $sensors[] = array(
                'label' => isset($s['label']) ? substr((string)$s['label'], 0, 60) : '',
                'value' => isset($s['value']) && is_numeric($s['value']) ? $s['value'] + 0 : null,
                'valueType' => isset($s['valueType']) ? substr((string)$s['valueType'], 0, 30) : '',
            );
        }
    }
    $pick = function ($a, $k, $max) { return (isset($a[$k]) && is_scalar($a[$k])) ? substr((string)$a[$k], 0, $max) : ''; };
    return array(
        'status_name' => $pick($j, 'status_name', 40),
        'current_sequence' => $pick($j, 'current_sequence', 200),
        'uptimeStr' => $pick($j, 'uptimeStr', 60),
        'platform' => $pick($j, 'platform', 60),
        'sensors' => $sensors,
        'advancedView' => array(
            'Platform' => $pick($adv, 'Platform', 60),
            'Utilization' => array(
                'CPU' => isset($util['CPU']) && is_numeric($util['CPU']) ? $util['CPU'] + 0 : null,
                'Memory' => isset($util['Memory']) && is_numeric($util['Memory']) ? $util['Memory'] + 0 : null,
                'Uptime' => $pick($util, 'Uptime', 60),
            ),
        ),
    );
}

function sp_fpp_remote_statuses($multisync, $localStatus) {
    global $fppRemoteStatus, $fppRemoteStatusAt, $fppRemoteDownUntil, $cfg;
    if (time() - $fppRemoteStatusAt < 15) return $fppRemoteStatus;
    // Stay out of the end-of-song window, where the listener fetches the
    // vote winner / next request and a delay could miss the insert.
    if (is_array($localStatus) && isset($localStatus['status_name'])
        && $localStatus['status_name'] === 'playing' && isset($localStatus['seconds_remaining'])) {
        $guard = (isset($cfg['requestFetchTime']) ? intval($cfg['requestFetchTime']) : 3) + 3;
        if (intval($localStatus['seconds_remaining']) <= $guard) return $fppRemoteStatus;
    }
    $fppRemoteStatusAt = time();
    // One request per FPP, however many addresses it has. FPP lists a system
    // once per address (Wi-Fi + Ethernet, IPv6, link-local), and lists this
    // FPP under its other addresses as not local, so systems are grouped by
    // uuid (or host name, then address) and this FPP's own group is left
    // out. The answer is sent under every private IPv4 address of the group,
    // so ShowPilot finds it whichever address it shows the remote by.
    // FPPs are MultiSync typeId 1-0x7F, whatever their mode (bridge-mode FPPs
    // included); 0 is "unknown" and 0x80+ are controllers (Falcon, Genius,
    // Baldrick, WLED ...), which don't answer /api/system/status.
    $systems = (is_array($multisync) && isset($multisync['systems']) && is_array($multisync['systems'])) ? $multisync['systems'] : array();
    $groupKey = function ($s) {
        $uuid = isset($s['uuid']) ? trim((string)$s['uuid']) : '';
        if ($uuid !== '' && strcasecmp($uuid, 'Unknown') !== 0) return 'u:' . strtolower($uuid);
        $host = isset($s['hostname']) ? strtolower(trim((string)$s['hostname'])) : '';
        $addr = isset($s['address']) ? (string)$s['address'] : '';
        return ($host !== '' && $host !== strtolower($addr)) ? 'h:' . $host : 'a:' . $addr;
    };
    $selfKeys = array();
    foreach ($systems as $s) {
        if (!is_array($s) || empty($s['local'])) continue;
        $selfKeys[$groupKey($s)] = true;
        $host = isset($s['hostname']) ? strtolower(trim((string)$s['hostname'])) : '';
        if ($host !== '') $selfKeys['h:' . $host] = true;
    }
    $groups = array(); // key => list of private IPv4 addresses, first is asked
    foreach ($systems as $s) {
        if (!is_array($s) || !empty($s['local'])) continue;
        if (isset($s['typeId']) && is_numeric($s['typeId'])) {
            $t = intval($s['typeId']);
            if ($t < 1 || $t >= 0x80) continue;
        } else {
            // No typeId (shouldn't happen on FPP 10+): fall back to the mode.
            $mode = isset($s['fppModeString']) ? strtolower((string)$s['fppModeString']) : '';
            if (!in_array($mode, array('player', 'remote', 'master'), true)) continue;
        }
        $key = $groupKey($s);
        $host = isset($s['hostname']) ? strtolower(trim((string)$s['hostname'])) : '';
        if (isset($selfKeys[$key]) || ($host !== '' && isset($selfKeys['h:' . $host]))) continue;
        $ip = isset($s['address']) ? (string)$s['address'] : '';
        if (!sp_is_private_ipv4($ip)) continue;
        if (!isset($groups[$key])) {
            if (count($groups) >= 16) continue;
            $groups[$key] = array();
        }
        if (!in_array($ip, $groups[$key], true)) $groups[$key][] = $ip;
    }
    // No lastSeen filter: FPP only refreshes it now and then (20+ min old on a
    // healthy show), so a remote that answers is simply online.
    $ips = array();
    foreach ($groups as $g) $ips[$g[0]] = true;
    $out = array();
    $ask = array();
    $now = time();
    foreach (array_keys($ips) as $ip) {
        if (isset($fppRemoteDownUntil[$ip]) && $now < $fppRemoteDownUntil[$ip]) {
            $out[$ip] = null; // didn't answer recently; still shown offline
        } else {
            $ask[] = $ip;
        }
    }
    // Forget remotes that left the MultiSync list.
    foreach (array_keys($fppRemoteDownUntil) as $ip) {
        if (!isset($ips[$ip])) unset($fppRemoteDownUntil[$ip]);
    }
    if (count($ask) && function_exists('curl_multi_init')) {
        $mh = curl_multi_init();
        $hs = array();
        foreach ($ask as $ip) {
            $ch = curl_init('http://' . $ip . '/api/system/status');
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => 500, CURLOPT_TIMEOUT_MS => 1000,
                CURLOPT_NOSIGNAL => true,
            ));
            curl_multi_add_handle($mh, $ch);
            $hs[$ip] = $ch;
        }
        $deadline = microtime(true) + 1.5; // hard stop, whatever curl does
        $running = 0;
        do {
            curl_multi_exec($mh, $running);
            if ($running && curl_multi_select($mh, 0.2) === -1) usleep(20000);
        } while ($running > 0 && microtime(true) < $deadline);
        foreach ($hs as $ip => $ch) {
            $body = curl_multi_getcontent($ch);
            $out[$ip] = (curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && is_string($body) && strlen($body) < 500000)
                ? sp_trim_remote_status(json_decode($body, true)) : null;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    } elseif (count($ask)) {
        // No curl: one at a time, short timeouts, fewer remotes.
        $ctx = stream_context_create(array('http' => array('timeout' => 0.5, 'ignore_errors' => true, 'follow_location' => 0)));
        foreach ($ask as $n => $ip) {
            if ($n >= 2) { $out[$ip] = null; continue; }
            $body = @file_get_contents('http://' . $ip . '/api/system/status', false, $ctx);
            $out[$ip] = $body === false ? null : sp_trim_remote_status(json_decode($body, true));
        }
    }
    foreach ($ask as $ip) {
        if (array_key_exists($ip, $out) && $out[$ip] === null) {
            if (!isset($fppRemoteDownUntil[$ip])) logEntry("[fpp-monitor] remote $ip didn't answer; asking again in " . SP_REMOTE_RETRY_SEC . " s");
            $fppRemoteDownUntil[$ip] = $now + SP_REMOTE_RETRY_SEC;
        } else {
            if (isset($fppRemoteDownUntil[$ip])) logEntry("[fpp-monitor] remote $ip answering again");
            unset($fppRemoteDownUntil[$ip]);
        }
    }
    // Same answer under the remote's other addresses.
    foreach ($groups as $g) {
        for ($i = 1; $i < count($g); $i++) {
            $out[$g[$i]] = array_key_exists($g[0], $out) ? $out[$g[0]] : null;
        }
    }
    $fppRemoteStatus = $out;
    return $out;
}

function sp_fpp_monitor_run($c) {
    $action = (isset($c->action) && is_string($c->action)) ? $c->action : '';
    $name = (isset($c->name) && is_string($c->name)) ? substr($c->name, 0, 200) : '';
    switch ($action) {
        case 'startPlaylist':
            if ($name === '') return array(false, 'No playlist name');
            // ShowPilot v0.33.284-master.6+ sends repeat: true for "Start on
            // repeat" (Cockpit FPP Controls). FPP's args: name, repeat, if not running.
            $repeat = (isset($c->repeat) && $c->repeat === true) ? 'true' : 'false';
            $r = sp_run_fpp_command('Start Playlist', array($name, $repeat, 'false'));
            break;
        case 'preset':
            if ($name === '') return array(false, 'No preset name');
            $r = sp_run_fpp_command('Trigger Command Preset', array($name));
            break;
        case 'stopGracefully':
            $r = sp_run_fpp_command('Stop Gracefully', array());
            break;
        case 'stopNow':
            $r = sp_run_fpp_command('Stop Now', array());
            break;
        case 'restartFppd':
            $ctx = stream_context_create(array('http' => array('timeout' => 10, 'ignore_errors' => true)));
            $body = @file_get_contents('http://127.0.0.1/api/system/fppd/restart', false, $ctx);
            $r = array('ok' => $body !== false, 'status' => 0, 'body' => $body === false ? 'FPP did not answer' : '');
            break;
        default:
            logEntry("[fpp-monitor] ignored an unknown control");
            return array(false, 'This plugin does not know that control');
    }
    logEntry("[fpp-monitor] " . $action . ($name !== '' ? " '" . $name . "'" : '') . ($r['ok'] ? ' done' : ' FAILED: ' . $r['body']));
    return array($r['ok'], $r['ok'] ? '' : ('FPP said: ' . ($r['body'] !== '' ? $r['body'] : 'HTTP ' . $r['status'])));
}

function sp_fpp_monitor_tick() {
    global $fppMonitorWanted, $fppMonitorNextAt, $fppMonitorListsAt, $fppMonitorResults, $settings;
    if (!$fppMonitorWanted || microtime(true) < $fppMonitorNextAt) return;
    $fppMonitorNextAt = microtime(true) + 5; // until the server says otherwise

    $status = sp_fpp_get_json('/api/system/status');
    if ($status === null) return; // fppd not answering; try again later
    $multisync = sp_fpp_get_json('/api/fppd/multiSyncSystems');
    $body = array(
        'source' => 'fpp',
        'now' => time(),
        'status' => $status,
        'multisync' => $multisync,
    );
    $remoteStatus = sp_fpp_remote_statuses($multisync, $status);
    if (count($remoteStatus)) $body['remoteStatus'] = $remoteStatus;
    $dir = isset($settings['mediaDirectory']) ? $settings['mediaDirectory'] : '/home/fpp/media';
    $free = @disk_free_space($dir);
    $total = @disk_total_space($dir);
    if ($free !== false && $total) $body['disk'] = array('freeBytes' => $free, 'totalBytes' => $total);
    if (time() - $fppMonitorListsAt >= 60) {
        $fppMonitorListsAt = time();
        $pl = sp_fpp_get_json('/api/playlists');
        $pr = sp_fpp_get_json('/api/commandPresets?names=true');
        $body['playlists'] = is_array($pl) ? array_values(array_filter($pl, 'is_string')) : array();
        $body['presets'] = is_array($pr) ? array_values(array_filter($pr, 'is_string')) : array();
    }
    if (count($fppMonitorResults)) $body['results'] = $fppMonitorResults;

    $resp = ofHttp('POST', '/api/plugin/fpp-status', $body);
    if ($resp === null) return; // keep the results for the next try
    $fppMonitorResults = array();
    if (isset($resp->nextInSec) && is_numeric($resp->nextInSec)) {
        $fppMonitorNextAt = microtime(true) + max(1, min(30, floatval($resp->nextInSec)));
    }
    if (isset($resp->commands) && is_array($resp->commands)) {
        foreach (array_slice($resp->commands, 0, 10) as $c) {
            $id = (isset($c->id) && is_string($c->id)) ? substr($c->id, 0, 40) : '';
            list($ok, $msg) = sp_fpp_monitor_run($c);
            if ($id !== '') $fppMonitorResults[] = array('id' => $id, 'ok' => $ok, 'message' => $msg);
        }
        // Report the results (and the new state) right away.
        if (count($resp->commands)) { $fppMonitorNextAt = 0.0; $fppMonitorListsAt = 0; }
    }
}

// Push full sequence list for the configured playlist
function ofSyncSequences($playlistName) {
    $sequences = readFppPlaylistSequences($playlistName);
    if ($sequences === null) {
        logEntry("Unable to read sequences from FPP playlist: $playlistName");
        return null;
    }
    logEntry("Syncing " . count($sequences) . " sequences from playlist '$playlistName'");
    return ofHttp('POST', '/api/plugin/sync-sequences', array(
        'playlistName' => $playlistName,
        'sequences'    => $sequences,
    ));
}

// Read FPP playlist JSON and return a clean list of sequences for sync
function readFppPlaylistSequences($playlistName) {
    if (empty($playlistName)) return null;

    $data = sp_read_playlist($playlistName);
    if ($data === null) {
        logEntry("Playlist not found or unreadable: $playlistName");
        return null;
    }

    // FPP playlists have a `mainPlaylist` array. Each entry is a sequence or media item.
    $items = isset($data['mainPlaylist']) ? $data['mainPlaylist'] : array();
    if (!is_array($items)) return null;

    $result = array();
    $position = 0;
    foreach ($items as $item) {
        // Possible item types: 'sequence', 'both' (sequence + media), 'media', 'pause', 'branch', etc.
        // We care about sequences and 'both' (which plays a sequence with associated media)
        $type = isset($item['type']) ? $item['type'] : '';
        $sequenceFile = '';

        if ($type === 'both' || $type === 'sequence') {
            $sequenceFile = isset($item['sequenceName']) ? $item['sequenceName'] : '';
        } elseif ($type === 'media' && isset($item['mediaName'])) {
            // Media-only entries — use media name as sequence identifier
            $sequenceFile = $item['mediaName'];
        }

        $position++;  // Increment for EVERY item — this is the FPP playlist position (1-indexed)
        if ($sequenceFile === '') continue;

        // Strip .fseq / .mp3 / etc. for the "name"
        $name = sp_song_name($sequenceFile);

        $result[] = array(
            'name'            => $name,
            'displayName'     => prettifyName($name),
            'durationSeconds' => isset($item['duration']) ? intval($item['duration']) : null,
            'playlistIndex'   => $position,  // <-- CRITICAL: this is what FPP uses for Insert Playlist
        );
    }

    return $result;
}

// Resolve a sequence's position in the Remote Playlist by NAME at insert time.
//
// The server's playlistIndex is the position from the last Sync Now, which may
// have been against a different playlist (e.g. synced Halloween, listener still
// pointed at Christmas) or a since-edited one. Inserting by that number alone
// plays whatever happens to sit at that slot. Reading the live file here uses
// the same name/position rules as readFppPlaylistSequences, so it always lands
// on the song that actually won.
//
// Returns the 1-based position, or null if the sequence isn't in the playlist.
// If the name appears more than once, prefer the server's index when it points
// at a matching entry; otherwise take the first match.
function resolveRemotePlaylistIndex($playlistName, $sequenceName, $serverIdx) {
    $items = readFppPlaylistSequences($playlistName);
    if (!is_array($items)) return null;

    $first = null;
    foreach ($items as $item) {
        if (strcasecmp($item['name'], trim((string)$sequenceName)) !== 0) continue;
        if ($serverIdx !== null && $item['playlistIndex'] === intval($serverIdx)) {
            return $item['playlistIndex'];
        }
        if ($first === null) $first = $item['playlistIndex'];
    }
    return $first;
}

// ============================================================
// Automatic playlist sync (0.14.35, Playlist tab, off by default)
//
// Every 5 s, a cheap look at the Remote Playlist's file. When its contents
// differ from what was last synced and the file hasn't changed for
// SP_AUTOSYNC_SETTLE_SEC (FPP writes it as you edit), start
// scripts/auto_sync.php in the background, which does what Sync Now does.
// The sync itself never runs in this loop (tags and audio uploads can take
// a minute). The first time it is on, the current contents are recorded as
// synced without a sync: changes from then on are synced.
//
// 0.14.36: FPP's Normalize gains (config/media_gain.json) count too, so a
// song normalized in the File Manager reaches phones without pressing Sync
// Now. Normalize writes that file after each song it measures, so a change
// there waits SP_AUTOSYNC_GAIN_SETTLE_SEC for a batch to finish. Without
// the file the record's hash is the playlist's alone, as before.
// ============================================================
define('SP_AUTOSYNC_SETTLE_SEC', 15);
define('SP_AUTOSYNC_GAIN_SETTLE_SEC', 60);
define('SP_AUTOSYNC_RETRY_SEC', 300);

function sp_autosync_tick($playlist, array $config) {
    static $w = array('mtime' => null, 'changedAt' => 0, 'hash' => null, 'hashFor' => null,
        'nextCheck' => 0, 'tried' => '', 'triedAt' => 0, 'baselineLogged' => false,
        'gainMtime' => null, 'gainChangedAt' => 0);
    if (sp_setting($config, 'autoSync', 'false') !== 'true' || $playlist === '') return;
    $now = time();
    if ($now < $w['nextCheck']) return;
    $w['nextCheck'] = $now + 5;

    $path = sp_playlist_path($playlist);
    if ($path === null || !is_readable($path)) return;
    clearstatcache(true, $path);
    $mtime = @filemtime($path);
    if ($mtime === false) return;
    $key = $playlist . "\n" . $mtime;
    if ($w['mtime'] !== $key) {
        // First look after the listener starts: nothing to wait for.
        $w['changedAt'] = $w['mtime'] === null ? 0 : $now;
        $w['mtime'] = $key;
    }
    if ($now - $w['changedAt'] < SP_AUTOSYNC_SETTLE_SEC) return;   // still being edited

    $gainPath = sp_media_gain_file();
    clearstatcache(true, $gainPath);
    $gainMtime = is_file($gainPath) ? (string)@filemtime($gainPath) : '';
    if ($w['gainMtime'] !== $gainMtime) {
        $w['gainChangedAt'] = $w['gainMtime'] === null ? 0 : $now;
        $w['gainMtime'] = $gainMtime;
    }
    if ($now - $w['gainChangedAt'] < SP_AUTOSYNC_GAIN_SETTLE_SEC) return;   // Normalize still running
    $key .= "\n" . $gainMtime;

    if ($w['hashFor'] !== $key) {
        $h = @md5_file($path);
        if ($h === false) return;
        if ($gainMtime !== '') {
            $g = @md5_file($gainPath);
            if ($g !== false) $h = md5($h . $g);
        }
        $w['hash'] = $h;
        $w['hashFor'] = $key;
    }
    $hash = $w['hash'];

    $rec = sp_autosync_read(sp_autosync_state_file());
    if ($rec === null) {
        sp_autosync_write(sp_autosync_state_file(), array('playlist' => $playlist, 'hash' => $hash, 'at' => $now, 'baseline' => true));
        if (!$w['baselineLogged']) logEntry("Automatic sync is on: watching '$playlist' (changes from now on are synced; use Sync Now for earlier ones)");
        $w['baselineLogged'] = true;
        return;
    }
    if (($rec['playlist'] ?? '') === $playlist && ($rec['hash'] ?? '') === $hash) return;   // in sync

    $tryKey = $playlist . "\n" . $hash;
    if ($w['tried'] === $tryKey && $now - $w['triedAt'] < SP_AUTOSYNC_RETRY_SEC) return;
    $job = __DIR__ . '/scripts/auto_sync.php';
    // One at a time: a running job holds this lock (pgrep -f would match its
    // own shell command line and always say "running").
    $lock = @fopen(sp_data_dir() . '/autosync.lock', 'c');
    if ($lock === false) return;
    $free = flock($lock, LOCK_EX | LOCK_NB);
    if ($free) flock($lock, LOCK_UN);
    fclose($lock);
    if (!$free) return;

    $w['tried'] = $tryKey;
    $w['triedAt'] = $now;
    logEntry("Remote Playlist '$playlist' or its songs' Normalize settings changed — starting an automatic sync");
    @shell_exec('/usr/bin/setsid /usr/bin/php ' . escapeshellarg($job) . ' ' . escapeshellarg($playlist) . ' ' . escapeshellarg($hash)
        . ' </dev/null >>' . escapeshellarg(sp_log_file()) . ' 2>&1 9<&- &');
}

function prettifyName($name) {
    $name = preg_replace('/[_\-]+/', ' ', $name);
    $name = preg_replace('/\s+/', ' ', $name);
    return trim($name);
}

// ============================================================
// Cooldown enforcement (v0.14.0+)
//
// When ShowPilot puts a sequence in cooldown, it sends playlistPatches in
// the /state response ({sequenceName, enabled:false, reenableAt}). We no
// longer edit the operator's FPP playlist files. Instead we keep a small
// state file listing active cooldowns, and the plugin's native C++ hook
// (src/FPPShowPilotSync.cpp, FPP's "query_next" playlist callback) reads
// it at each song transition and continues the playlist past any cooled
// item. If the plugin is removed or stops, FPP plays playlists as written.
//
// Active state file (showpilot-cooldown-active.json), read by fppd:
// {
//   "cooldowns": { "Disney_Princesses": 1780000000 },   // until, epoch secs
//   "exclude":   [ "<remotePlaylist>", "ShowPilot Queue" ]
// }
//
// Legacy (<= v0.13.x) state lived in showpilot-cooldowns.json alongside
// snapshots of playlists whose entries had been removed on disk. On
// startup we restore any such playlists exactly once (the last time this
// plugin ever writes a playlist file), carry the still-active cooldowns
// over, and delete the legacy file.
// ============================================================

$cooldownActiveFile = $settings['configDirectory'] . '/showpilot-cooldown-active.json';
$legacyCooldownFile = $settings['configDirectory'] . '/showpilot-cooldowns.json';
$activeCooldowns = array();       // name => until (epoch secs)
$cooldownExclude = array();

function saveActiveCooldowns() {
    global $cooldownActiveFile, $activeCooldowns, $cooldownExclude;
    $data = array(
        'cooldowns' => (object)$activeCooldowns,
        'exclude'   => array_values($cooldownExclude),
    );
    $tmp = $cooldownActiveFile . '.tmp';
    if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT)) === false) {
        logEntry("[cooldown] ERROR: could not write $tmp");
        return;
    }
    // World-readable on purpose: fppd (the reader) may not run as the same
    // user as this listener, and the file holds only sequence names + times.
    @chmod($tmp, 0644);
    // Atomic replace so fppd never reads a half-written file.
    if (!@rename($tmp, $cooldownActiveFile)) {
        @unlink($tmp);
        logEntry("[cooldown] ERROR: could not update $cooldownActiveFile");
    }
}

function setCooldownExclude($list) {
    global $cooldownExclude;
    $list = array_values(array_unique(array_filter($list, 'strlen')));
    if ($list !== $cooldownExclude) {
        $cooldownExclude = $list;
        saveActiveCooldowns();
    }
}

// Drop expired entries. Returns true if anything changed.
function pruneExpiredCooldowns() {
    global $activeCooldowns;
    $now = time();
    $changed = false;
    foreach ($activeCooldowns as $name => $until) {
        if ($until <= $now) {
            unset($activeCooldowns[$name]);
            $changed = true;
            logEntry("[cooldown] '$name' cooldown ended");
        }
    }
    return $changed;
}

// Apply playlistPatches from /state. Patches are stdClass objects from ofHttp;
// anything that isn't a well-formed patch is ignored.
function recordCooldownPatches($patches) {
    global $activeCooldowns;
    if (!is_array($patches)) return;
    $changed = false;
    foreach ($patches as $patch) {
        if (!is_object($patch)) continue;
        $name = isset($patch->sequenceName) && is_string($patch->sequenceName) ? $patch->sequenceName : '';
        if ($name === '') continue;
        $enabled = !empty($patch->enabled);
        if ($enabled) {
            if (isset($activeCooldowns[$name])) {
                unset($activeCooldowns[$name]);
                $changed = true;
                logEntry("[cooldown] '$name' re-enabled by ShowPilot");
            }
            continue;
        }
        $until = isset($patch->reenableAt) && is_string($patch->reenableAt) ? strtotime($patch->reenableAt) : false;
        if ($until === false || $until <= time()) continue;
        if (!isset($activeCooldowns[$name]) || $activeCooldowns[$name] !== $until) {
            if (!isset($activeCooldowns[$name])) logEntry("[cooldown] '$name' in cooldown until " . date('c', $until));
            $activeCooldowns[$name] = $until;
            $changed = true;
        }
    }
    if (pruneExpiredCooldowns()) $changed = true;
    if ($changed) saveActiveCooldowns();
}

// One-time repair of playlists edited by plugin versions <= 0.13.x.
function migrateLegacyCooldowns() {
    global $legacyCooldownFile, $activeCooldowns;
    if (!file_exists($legacyCooldownFile)) return;
    $state = json_decode(@file_get_contents($legacyCooldownFile), true);
    if (is_array($state) && !empty($state['cooldowns']) && is_array($state['cooldowns'])) {
        $snapshots = isset($state['snapshot']) && is_array($state['snapshot']) ? $state['snapshot'] : array();
        foreach ($state['cooldowns'] as $name => $entry) {
            if (!is_array($entry)) continue;
            $playlist = isset($entry['playlist']) && is_string($entry['playlist']) ? $entry['playlist'] : '';
            if ($playlist !== '' && isset($snapshots[$playlist]) && is_array($snapshots[$playlist])) {
                legacyRestoreEntry((string)$name, $playlist, $snapshots[$playlist]);
            }
            $until = isset($entry['reenableAt']) && is_string($entry['reenableAt']) ? strtotime($entry['reenableAt']) : false;
            if ($until !== false && $until > time()) $activeCooldowns[(string)$name] = $until;
        }
    }
    @unlink($legacyCooldownFile);
    logEntry("[cooldown] Migrated legacy cooldown state; playlists are no longer modified");
}

function legacyRestoreEntry($name, $playlist, $snapshot) {
    // sp_read_playlist/sp_write_playlist reject names that would escape
    // FPP's playlist directory.
    $data = sp_read_playlist($playlist);
    if ($data === null || !isset($data['mainPlaylist']) || !is_array($data['mainPlaylist'])) return;

    $fileOf = function ($item) {
        $f = isset($item['sequenceName']) ? $item['sequenceName']
           : (isset($item['mediaName']) ? $item['mediaName'] : '');
        return pathinfo((string)$f, PATHINFO_FILENAME);
    };
    foreach ($data['mainPlaylist'] as $item) {
        if ($fileOf($item) === $name) return;   // already present
    }
    foreach ($snapshot as $idx => $item) {
        if ($fileOf($item) !== $name) continue;
        $at = min((int)$idx, count($data['mainPlaylist']));
        array_splice($data['mainPlaylist'], $at, 0, array($item));
        if (sp_write_playlist($playlist, $data)) {
            logEntry("[cooldown] Restored '$name' to playlist '$playlist' at index $at (legacy repair)");
        } else {
            logEntry("[cooldown] ERROR: could not restore '$name' to playlist '$playlist'");
        }
        return;
    }
}

// ============================================================
// Dynamic queue playlist management
//
// We maintain a dedicated FPP playlist file ("ShowPilot Queue") that
// always reflects the current pending request order. Each time the queue
// changes, we rewrite this file and insert it as a range. FPP plays
// through the full range and skip works correctly across all queued songs.
//
// The request pool playlist (remotePlaylist) is never modified — it's
// only used for sort_order lookups. The queue playlist is a separate file
// we own entirely.
// ============================================================

const QUEUE_PLAYLIST = 'ShowPilot Queue';

// Rebuild the ShowPilot Queue playlist file from the current $pendingQueue.
// Returns true on success. The playlist contains exactly the pending songs
// in order at indices 1, 2, 3... so we can always insert range 1/N.
function rebuildQueuePlaylist($pendingQueue) {
    if (empty($pendingQueue)) return true;

    // We need the full entry objects from the remote playlist to write
    // a valid FPP playlist. Read the remote playlist to get entry metadata.
    $remoteName = $GLOBALS['cfg']['remotePlaylist'];
    $remoteData = sp_read_playlist($remoteName);
    if ($remoteData === null || !isset($remoteData['mainPlaylist'])) {
        logEntry("[queue] Remote playlist not found or unreadable: $remoteName");
        return false;
    }

    // Build a lookup: index (1-based) => entry object
    $byIndex = array();
    foreach ($remoteData['mainPlaylist'] as $i => $item) {
        $byIndex[$i + 1] = $item;
    }

    // Build the queue playlist entries in pending order
    $entries = array();
    foreach ($pendingQueue as $pending) {
        $idx = $pending['idx'];
        if (isset($byIndex[$idx])) {
            $entries[] = $byIndex[$idx];
        } else {
            logEntry("[queue] Warning: index $idx not found in remote playlist");
        }
    }

    if (empty($entries)) return false;

    $playlist = array(
        'name'         => QUEUE_PLAYLIST,
        'mainPlaylist' => $entries,
        'leadIn'       => array(),
        'leadOut'      => array(),
        'repeat'       => 0,
        'loopCount'    => 0,
        'description'  => 'Managed by ShowPilot plugin — do not edit manually',
    );

    if (!sp_write_playlist(QUEUE_PLAYLIST, $playlist)) {
        logEntry("[queue] ERROR: could not write queue playlist");
        return false;
    }
    logEntry_verbose("[queue] Rebuilt queue playlist with " . count($entries) . " songs");
    return true;
}

function getFppStatus() {
    $options = array('http' => array('timeout' => 5));
    $context = stream_context_create($options);
    $result = @file_get_contents("http://127.0.0.1/api/system/status", false, $context);
    if ($result === false) return null;
    return json_decode($result);
}

// ============================================================
// Hard-stop guard
// ============================================================
// FPP cuts a playlist off mid-song when its schedule entry uses a Hard stop
// (at its end time, or when a higher schedule row takes over). A request
// that started inside that last stretch was cut off part-way, and ShowPilot
// had already counted it as played, so the viewer never heard their song.
// While a request couldn't finish before that cut, ask ShowPilot for nothing:
// the requests stay waiting in ShowPilot's queue (nothing is handed out) and
// play once the next playlist starts. Everything else keeps running (now
// playing, positions, phone audio).
$spMaxDurCache = array('name' => null, 'mtime' => null, 'max' => 0.0);

// Longest song in the Remote Playlist, in seconds (0 if unknown).
function sp_remote_max_duration($playlistName) {
    global $spMaxDurCache;
    $path = sp_playlist_path($playlistName);
    $mtime = ($path !== null && is_readable($path)) ? @filemtime($path) : null;
    if ($spMaxDurCache['name'] === $playlistName && $spMaxDurCache['mtime'] === $mtime) {
        return $spMaxDurCache['max'];
    }
    $max = 0.0;
    $data = sp_read_playlist($playlistName);
    if ($data !== null && isset($data['mainPlaylist']) && is_array($data['mainPlaylist'])) {
        foreach ($data['mainPlaylist'] as $entry) {
            if (isset($entry['duration']) && is_numeric($entry['duration'])) {
                $max = max($max, floatval($entry['duration']));
            }
        }
    }
    $spMaxDurCache = array('name' => $playlistName, 'mtime' => $mtime, 'max' => $max);
    return $max;
}

// Seconds until FPP's scheduler hard-stops the running playlist, or null when
// it won't (manual play, Graceful stop, or no end in sight). The next
// scheduled playlist counts too: a higher row taking over stops the running
// one the same way. That may be a lower row that wouldn't take over; then
// requests only wait a little longer than they had to.
function sp_hard_stop_in($fppStatus) {
    $sched = isset($fppStatus->scheduler) ? $fppStatus->scheduler : null;
    $cp = ($sched !== null && isset($sched->currentPlaylist)) ? $sched->currentPlaylist : null;
    if ($cp === null || !isset($cp->stopType) || intval($cp->stopType) !== 1) return null;
    $now = time();
    $cut = isset($cp->actualEndTime) ? intval($cp->actualEndTime) : 0;
    $next = isset($sched->nextPlaylist->scheduledStartTime) ? intval($sched->nextPlaylist->scheduledStartTime) : 0;
    if ($next > $now && ($cut <= $now || $next < $cut)) $cut = $next;
    if ($cut <= $now) return null;
    return $cut - $now;
}

// ============================================================
// Graceful changeover
// ============================================================
// When the schedule stops a playlist gracefully while a request plays, FPP
// lets the request finish, drops whatever was lined up after it, and resumes
// the schedule item the request interrupted until that ends. The native hook
// (src/FPPShowPilotSync.cpp) fixes both at the request's end: it stops the
// playlist instead of resuming the item, and plays the request that was lined
// up at the end of the next playlist's lead-in. With Interrupt Schedule off
// it also remembers the request queued after a schedule item that ends
// during a graceful stop (FPP drops that too). This file tells it which
// playlists are ShowPilot's, which schedule playlist a request paused (''
// for none), and which request FPP has been given but not started yet (null
// if none).
$requestPendingFile = $settings['configDirectory'] . '/showpilot-request-pending.json';
$requestPendingWritten = null;

// Publishes the listener's current view (called every loop; writes on change).
// Only one request at a time can be handed on: with the ShowPilot Queue
// playlist (older servers) the lined-up songs are a range, not one request.
function sp_publish_request_pending() {
    global $cfg, $pendingQueue, $serverOneAtATime, $scheduleInterrupted;
    $pending = null;
    if ($serverOneAtATime && count($pendingQueue) === 1 && isset($pendingQueue[0]['pos'])) {
        $pending = array(
            'playlist' => $cfg['remotePlaylist'],
            'position' => intval($pendingQueue[0]['pos']),
            'name'     => $pendingQueue[0]['name'],
            'since'    => intval($pendingQueue[0]['at']),
        );
    }
    sp_write_request_pending(array($cfg['remotePlaylist'], QUEUE_PLAYLIST), $scheduleInterrupted, $pending);
}

function sp_write_request_pending($requestPlaylists, $interrupted, $pending) {
    global $requestPendingFile, $requestPendingWritten;
    $data = array(
        'requestPlaylists'    => array_values(array_filter($requestPlaylists, 'strlen')),
        'interruptedPlaylist' => (string)$interrupted,
        'pending'             => $pending,
    );
    $json = json_encode($data, JSON_PRETTY_PRINT);
    if ($json === $requestPendingWritten) return;
    $tmp = $requestPendingFile . '.tmp';
    if (@file_put_contents($tmp, $json) === false) {
        logEntry("[changeover] ERROR: could not write $tmp");
        return;
    }
    @chmod($tmp, 0644);   // fppd reads it; see saveActiveCooldowns()
    if (!@rename($tmp, $requestPendingFile)) {
        @unlink($tmp);
        logEntry("[changeover] ERROR: could not update $requestPendingFile");
        return;
    }
    $requestPendingWritten = $json;
}

// The bottom (schedule's) playlist of FPP's stack. While a request plays,
// current_playlist and the scheduler both name the inserted request playlist;
// FPP lists the playlists below it in breadcrumbs, outermost first.
function sp_top_playlist($fppStatus) {
    if (isset($fppStatus->breadcrumbs) && is_array($fppStatus->breadcrumbs) && !empty($fppStatus->breadcrumbs)
        && is_string($fppStatus->breadcrumbs[0])) {
        return $fppStatus->breadcrumbs[0];
    }
    return isset($fppStatus->current_playlist->playlist) ? (string)$fppStatus->current_playlist->playlist : '';
}

function insertPlaylistAfterCurrent($playlistName, $startIndex, $endIndex = null) {
    // Insert a range from the remote playlist after the current song.
    // Passing start != end queues multiple songs FPP can skip through.
    $playlist = rawurlencode($playlistName);
    $start = intval($startIndex);
    $end   = ($endIndex !== null) ? intval($endIndex) : $start;
    $url = "http://127.0.0.1/api/command/Insert%20Playlist%20After%20Current/"
         . $playlist . "/" . $start . "/" . $end;
    $options = array('http' => array('timeout' => 5));
    $context = stream_context_create($options);
    @file_get_contents($url, false, $context);
}

// FPP numbers a playlist's items across all three sections: lead-in first,
// then the main playlist, then lead-out. ShowPilot's playlistIndex is the
// position inside mainPlaylist only (what Sync Now sends and what
// resolveRemotePlaylistIndex returns), so an insert into a playlist with a
// lead-in must skip past the lead-in items or it plays the wrong song
// (verified against FPP's Playlist::Start, which subtracts m_leadIn.size()).
// Returns the 1-based position FPP's Insert Playlist commands expect.
function sp_fpp_insert_position($playlistName, $mainIndex) {
    $data = sp_read_playlist($playlistName);
    $leadIn = ($data !== null && isset($data['leadIn']) && is_array($data['leadIn'])) ? count($data['leadIn']) : 0;
    return intval($mainIndex) + $leadIn;
}

function insertPlaylistImmediate($playlistName, $playlistIndex) {
    $playlist = rawurlencode($playlistName);
    $idx = intval($playlistIndex);
    $url = "http://127.0.0.1/api/command/Insert%20Playlist%20Immediate/" . $playlist . "/" . $idx . "/" . $idx;
    $options = array('http' => array('timeout' => 5));
    $context = stream_context_create($options);
    @file_get_contents($url, false, $context);
}


// A file's song name: no folder, no extension, no spaces around it. A file
// named "Song .fseq" (space before the extension) gave "Song ", while
// ShowPilot trims names, so requests, the queue and cooldowns never matched
// it (0.14.57). Same rule in src/FPPShowPilotSync.cpp entryName.
function sp_song_name($file) {
    return trim(pathinfo((string)$file, PATHINFO_FILENAME));
}

function getSequenceName($fppStatus) {
    $name = sp_song_name($fppStatus->current_sequence);
    if ($name === "") $name = sp_song_name($fppStatus->current_song);
    return $name;
}

// Base name of a playlist entry's song, the way the native hook names it
// (src/FPPShowPilotSync.cpp entryName): sequence/both -> sequenceName,
// media -> mediaName, anything else (pause, command, ...) -> ''.
function sp_entry_song_name($e) {
    if (!is_array($e)) return '';
    $type = isset($e['type']) ? $e['type'] : '';
    if ($type === 'sequence' || $type === 'both') $f = isset($e['sequenceName']) ? $e['sequenceName'] : '';
    elseif ($type === 'media') $f = isset($e['mediaName']) ? $e['mediaName'] : '';
    else return '';
    return sp_song_name($f);
}

// Entries whose effect on "what plays next" can't be predicted.
function sp_entry_unpredictable($e) {
    $type = is_array($e) && isset($e['type']) ? $e['type'] : '';
    return in_array($type, array('playlist', 'branch', 'dynamic', 'remap'), true);
}

// FPP's running playlist as it is in memory -- for a random playlist, the
// shuffled order FPP will actually play, with each entry's isPlaying flag.
function getLivePlaylistConfig() {
    $context = stream_context_create(array('http' => array('timeout' => 3)));
    $result = @file_get_contents("http://127.0.0.1/api/fppd/playlist/config", false, $context);
    if ($result === false) return null;
    $data = json_decode($result, true);
    return is_array($data) ? $data : null;
}

// Works out the next song from FPP's live order, following FPP's own rules
// (Playlist.cpp): lead-in -> main -> loop or lead-out; a main loop repeats
// when repeat is on and loopCount (if set) isn't reached; random=2 reshuffles
// at every loop, so the first song of the next loop can't be known yet.
// Cooled songs are skipped the way the native hook skips them: only moving
// forward inside the main section (never across the loop boundary), and not
// when every remaining main song is cooled.
// Returns the song name, '' when nothing knowable is next, or null when the
// live data doesn't show what's playing (caller falls back).
function sp_next_from_live($live, $cooled) {
    $sections = array();
    foreach (array('leadIn', 'mainPlaylist', 'leadOut') as $sec) {
        $sections[$sec] = (isset($live[$sec]) && is_array($live[$sec])) ? array_values($live[$sec]) : array();
    }

    $curSec = null; $curIdx = -1;
    foreach ($sections as $sec => $items) {
        foreach ($items as $i => $e) {
            if (!empty($e['isPlaying'])) { $curSec = $sec; $curIdx = $i; break 2; }
        }
    }
    if ($curSec === null) {
        foreach ($sections as $sec => $items) {
            foreach ($items as $i => $e) {
                if (!empty($e['isStarted']) && empty($e['isFinished'])) { $curSec = $sec; $curIdx = $i; break 2; }
            }
        }
    }
    if ($curSec === null) return null;

    $main = $sections['mainPlaylist'];
    $repeat = !empty($live['repeat']);
    $loop = isset($live['loop']) ? intval($live['loop']) : 0;
    $loopCount = isset($live['loopCount']) ? intval($live['loopCount']) : 0;
    $random = isset($live['random']) ? intval($live['random']) : 0;
    $loopsAgain = $repeat && ($loopCount <= 0 || ($loop + 1) < $loopCount);

    // First playable song in $items from $from on. $skipCooled mirrors the
    // hook's jump inside the main section.
    $scan = function ($items, $from, $skipCooled) use ($cooled) {
        $firstCooled = null;
        for ($i = $from; $i < count($items); $i++) {
            $e = $items[$i];
            if (isset($e['enabled']) && !$e['enabled']) continue;   // disabled entries don't play
            if (sp_entry_unpredictable($e)) return array('stop' => true);
            $n = sp_entry_song_name($e);
            if ($n === '') continue;
            if ($skipCooled && isset($cooled[$n])) {
                if ($firstCooled === null) $firstCooled = $n;
                continue;
            }
            return array('name' => $n);
        }
        // Every remaining main song is cooled: the hook lets the first play.
        if ($firstCooled !== null) return array('name' => $firstCooled);
        return null;
    };

    if ($curSec === 'leadIn') {
        $r = $scan($sections['leadIn'], $curIdx + 1, false);
        if ($r !== null) return isset($r['stop']) ? '' : $r['name'];
        // Lead-in done: start of main, where the hook's cooldown skip applies.
        $r = $scan($main, 0, true);
        if ($r !== null) return isset($r['stop']) ? '' : $r['name'];
    } elseif ($curSec === 'mainPlaylist') {
        $r = $scan($main, $curIdx + 1, true);
        if ($r !== null) return isset($r['stop']) ? '' : $r['name'];
    } else {
        $r = $scan($sections['leadOut'], $curIdx + 1, false);
        if ($r !== null) return isset($r['stop']) ? '' : $r['name'];
        return '';   // end of playlist: whatever the scheduler does next
    }

    // End of the main section.
    if ($loopsAgain && count($main)) {
        if ($random === 2) return '';          // reshuffled at the loop: unknowable yet
        $r = $scan($main, 0, false);           // hook never skips across the loop
        if ($r !== null) return isset($r['stop']) ? '' : $r['name'];
        return '';
    }
    $r = $scan($sections['leadOut'], 0, false);
    if ($r !== null) return isset($r['stop']) ? '' : $r['name'];
    return '';
}

// Length of a sequence file in ms, from its header (frame count x frame
// time; the same at byte 14 and 18 in FSEQ v1 and v2). Cached per file.
$spFseqLenCache = array();
function sp_fseq_ms($sequenceName) {
    global $settings, $spFseqLenCache;
    $f = basename((string)$sequenceName);
    if ($f === '') return null;
    if (array_key_exists($f, $spFseqLenCache)) return $spFseqLenCache[$f];
    $dir = isset($settings['mediaDirectory']) ? $settings['mediaDirectory'] : '/home/fpp/media';
    $ms = null;
    $h = @fopen($dir . '/sequences/' . $f, 'rb');
    if ($h) {
        $hdr = fread($h, 20);
        fclose($h);
        if (is_string($hdr) && strlen($hdr) >= 19 && (substr($hdr, 0, 4) === 'PSEQ' || substr($hdr, 0, 4) === 'FSEQ')) {
            $frames = unpack('V', substr($hdr, 14, 4))[1];
            $step = ord($hdr[18]);
            if ($frames > 0 && $step > 0) $ms = $frames * $step;
        }
    }
    $spFseqLenCache[$f] = $ms;
    return $ms;
}

// How long the playing entry of FPP's live playlist has left, in ms; null
// when FPP doesn't say. Pause entries carry their own end time; songs say
// how far in they are (media to the hundredth of a second).
function sp_entry_left_ms($e, $nowMs) {
    if (!is_array($e)) return null;
    $type = isset($e['type']) ? $e['type'] : '';
    if ($type === 'pause') {
        if (!empty($e['endTime'])) return max(0.0, floatval($e['endTime']) - $nowMs);
        return null;
    }
    $media = null;
    if ($type === 'media') $media = $e;
    elseif ($type === 'both' && isset($e['media']) && is_array($e['media'])) $media = $e['media'];
    if ($media !== null && isset($media['secondsRemaining'])) {
        return max(0.0, intval($media['secondsRemaining']) * 1000 + intval($media['subSecondsRemaining'] ?? 0) * 10);
    }
    $seq = null;
    if ($type === 'sequence') $seq = $e;
    elseif ($type === 'both' && isset($e['sequence']) && is_array($e['sequence'])) $seq = $e['sequence'];
    if ($seq !== null && isset($seq['millisecondsElapsed']) && isset($seq['sequenceName'])) {
        $len = sp_fseq_ms($seq['sequenceName']);
        if ($len !== null) return max(0.0, $len - floatval($seq['millisecondsElapsed']));
    }
    return null;
}

// When the next song [$nextName] starts, in ms from now, by FPP's live
// playlist: what's left of the playing entry, plus pause entries in between
// and FPP's own pause between sequences. Phones start the song on that time
// instead of after hearing that it started. null when it can't be known
// (an entry of unknown length is in between: a command, script, image...).
function sp_next_start_in_ms($live, $fppStatus, $nextName, $cooled) {
    if ($nextName === '' || !is_array($live)) return null;
    if (isset($fppStatus->current_sequence) && $fppStatus->current_sequence === 'Global Pause') return null;
    $gap = 0;
    if (isset($fppStatus->global_pause) && !empty($fppStatus->global_pause->configured)
        && isset($fppStatus->global_pause->duration_ms)) {
        $gap = max(0, intval($fppStatus->global_pause->duration_ms));
    }

    $sections = array();
    foreach (array('leadIn', 'mainPlaylist', 'leadOut') as $sec) {
        $sections[$sec] = (isset($live[$sec]) && is_array($live[$sec])) ? array_values($live[$sec]) : array();
    }
    $curSec = null; $curIdx = -1;
    foreach ($sections as $sec => $items) {
        foreach ($items as $i => $e) {
            if (!empty($e['isPlaying'])) { $curSec = $sec; $curIdx = $i; break 2; }
        }
    }
    if ($curSec === null) return null;

    $cur = $sections[$curSec][$curIdx];
    $left = sp_entry_left_ms($cur, microtime(true) * 1000);
    if ($left === null) return null;
    $total = $left;
    if ($gap > 0 && sp_entry_song_name($cur) !== '') $total += $gap;

    // The entries after this one, in the order FPP plays them.
    $after = array_slice($sections[$curSec], $curIdx + 1);
    $repeat = !empty($live['repeat']);
    $loop = isset($live['loop']) ? intval($live['loop']) : 0;
    $loopCount = isset($live['loopCount']) ? intval($live['loopCount']) : 0;
    $random = isset($live['random']) ? intval($live['random']) : 0;
    $loopsAgain = $repeat && ($loopCount <= 0 || ($loop + 1) < $loopCount);
    if ($curSec === 'leadIn') {
        $after = array_merge($after, $sections['mainPlaylist']);
    } elseif ($curSec === 'mainPlaylist') {
        if ($loopsAgain && $random !== 2) $after = array_merge($after, $sections['mainPlaylist']);
        elseif (!$loopsAgain) $after = array_merge($after, $sections['leadOut']);
    }

    foreach ($after as $e) {
        if (isset($e['enabled']) && !$e['enabled']) continue;
        $type = isset($e['type']) ? $e['type'] : '';
        if ($type === 'pause') { $total += floatval($e['duration'] ?? 0) * 1000; continue; }
        $n = sp_entry_song_name($e);
        if ($n === '') return null;                 // unknown length in between
        if ($n === $nextName) return (int)round($total);
        if (isset($cooled[$n])) continue;           // skipped by the cooldown hook
        return null;
    }
    return null;
}

// What's next on FPP. Returns array('name' => string, 'exact' => bool).
// exact=false keeps ShowPilot's own fallbacks (vote/queue/baseline/order).
$liveNextCache = array('key' => '', 'at' => 0, 'result' => null);

// Graceful changeover: the native hook plays the request remembered at the
// changeover at the end of the next playlist's lead-in, and writes this note
// naming that playlist. While requests play there, the schedule continues
// with that playlist's first song, not with the old playlist's song the
// first request interrupted (which ShowPilot otherwise keeps as "Up Next").
$changeoverNoteFile = $settings['configDirectory'] . '/showpilot-changeover.json';
$changeoverNoteDone = 0;      // 'at' of a note whose playlist has since played a song of its own
const SP_CHANGEOVER_NOTE_MAX_AGE = 7200;

// The playlist the requests now playing were put in front of at a changeover,
// or '' when that isn't what's happening. $requestPlaying: sp_request_playing.
function sp_changeover_playlist($fppStatus, $requestPlaying) {
    global $changeoverNoteFile, $changeoverNoteDone;
    if (!is_readable($changeoverNoteFile)) return '';
    $note = json_decode((string)@file_get_contents($changeoverNoteFile), true);
    if (!is_array($note) || !isset($note['playlist']) || !is_string($note['playlist'])
        || $note['playlist'] === '' || !isset($note['at']) || !is_numeric($note['at'])) return '';
    $at = intval($note['at']);
    if ($at === $changeoverNoteDone || time() - $at > SP_CHANGEOVER_NOTE_MAX_AGE) return '';
    $target = $note['playlist'];
    if (!$requestPlaying) {
        // The status read just before the hook wrote the note can still show
        // the lead-in; the request starts right after it.
        if (time() - $at < 3) return '';
        // The playlist is playing its own songs (or another one runs now): done.
        $changeoverNoteDone = $at;
        @unlink($changeoverNoteFile);
        return '';
    }
    return sp_top_playlist($fppStatus) === $target ? $target : '';
}

// Cooldowns the native hook enforces for a playlist.
function sp_cooled_for($playlist) {
    global $activeCooldowns, $cooldownExclude;
    $cooled = array();
    if (!in_array($playlist, $cooldownExclude, true)) {
        $now = time();
        foreach ($activeCooldowns as $n => $until) if ($until > $now) $cooled[(string)$n] = true;
    }
    return $cooled;
}

// "Next" while requests play in front of a new playlist at a changeover: the
// show goes on with that playlist's first song. returnPoint tells ShowPilot
// to show it after the requests (it otherwise keeps the old playlist's song).
// Requests still queued come first there. null when that isn't happening.
// Called on every loop: it also notices when that playlist plays its own songs.
function sp_changeover_next($fppStatus, $requestPlaying) {
    $target = sp_changeover_playlist($fppStatus, $requestPlaying);
    if ($target === '') return null;
    $first = sp_first_main_song($target, sp_cooled_for($target));
    if ($first === null) return null;
    return array('name' => $first, 'exact' => true, 'returnPoint' => true);
}

// First song of $playlist's main section, as FPP starts it after the lead-in
// (the hook's cooldown skip included). A random playlist's order isn't on
// disk: '' then, so "Up Next" shows nothing rather than a wrong song.
function sp_first_main_song($playlist, $cooled) {
    $data = sp_read_playlist($playlist);
    if ($data === null || !isset($data['mainPlaylist']) || !is_array($data['mainPlaylist'])) return null;
    if (!empty($data['random'])) return '';
    // Read as if the lead-in's last item were playing.
    $data['leadIn'] = array(array('isPlaying' => true));
    unset($data['leadOut']);
    $n = sp_next_from_live($data, $cooled);
    return $n === null ? '' : $n;
}

function getNextScheduledSequence($fppStatus, $currentlyPlaying, $remotePlaylist) {
    global $activeCooldowns, $cooldownExclude, $liveNextCache;
    $none = array('name' => '', 'exact' => false);

    // A pause entry (FPP playing, but no song) still has a next song: the
    // live playlist knows it. Only the live answer is used then.
    $inPause = empty($currentlyPlaying);

    if (!isset($fppStatus->current_playlist) || $fppStatus->current_playlist === null) return $none;
    $currentPlaylist = isset($fppStatus->current_playlist->playlist) ? $fppStatus->current_playlist->playlist : "";
    if ($currentPlaylist === "") return $none;

    // While one of our requests plays, the main loop reports the show's
    // return point instead (sp_request_playing, sp_held_next, and
    // sp_changeover_next at a graceful changeover) and doesn't call this.
    // The Remote Playlist on its own is NOT a request: it can be the very
    // playlist the show runs, and then its live order is the answer.
    if ($currentPlaylist === QUEUE_PLAYLIST) return $none;

    $cooled = sp_cooled_for($currentPlaylist);

    // Live order from fppd. Fetched again on every song change, cooldown
    // change, or after a few seconds -- not on every 0.5s tick.
    $key = $currentPlaylist . "\n" . $currentlyPlaying . "\n" . implode(',', array_keys($cooled));
    if ($liveNextCache['key'] !== $key || (time() - $liveNextCache['at']) >= 5) {
        $result = null;
        $live = getLivePlaylistConfig();
        if ($live !== null && isset($live['name']) && $live['name'] === $currentPlaylist) {
            $n = sp_next_from_live($live, $cooled);
            if ($n !== null) {
                // When it starts, as a time on this clock (stays right while
                // the cached answer is reused).
                $in = sp_next_start_in_ms($live, $fppStatus, $n, $cooled);
                $result = array('name' => $n, 'exact' => true,
                                'startsAt' => $in === null ? null : microtime(true) * 1000 + $in);
            }
        }
        $liveNextCache = array('key' => $key, 'at' => time(), 'result' => $result);
    }
    if ($liveNextCache['result'] !== null) return $liveNextCache['result'];
    if ($inPause) return $none;

    // Fallback: the playlist file on disk. Its order is only what plays when
    // the playlist isn't random; for a random playlist say nothing rather
    // than name a song that won't play.
    $data = sp_read_playlist($currentPlaylist);
    if ($data === null || !isset($data['mainPlaylist']) || !is_array($data['mainPlaylist'])) return $none;
    if (!empty($data['random'])) return array('name' => '', 'exact' => true);

    $items = array_values($data['mainPlaylist']);
    $count = count($items);
    for ($i = 0; $i < $count; $i++) {
        if (!isset($items[$i]['sequenceName'])) continue;
        $itemName = sp_song_name($items[$i]['sequenceName']);
        if ($itemName === $currentlyPlaying) {
            // Wrap to start if at end
            $nextItem = $items[($i + 1) % $count];
            if (isset($nextItem['sequenceName'])) {
                return array('name' => sp_song_name($nextItem['sequenceName']), 'exact' => false);
            }
            if (isset($nextItem['mediaName'])) {
                return array('name' => sp_song_name($nextItem['mediaName']), 'exact' => false);
            }
            return $none;
        }
    }
    return $none;
}

// Is one of this plugin's requests playing right now, on top of the show?
//
// Not the same as "the Remote Playlist is current". The Remote Playlist may be
// a separate pool, or it may be the playlist the show itself runs; FPP then
// reports the same name for the show and for a request inserted from it. FPP
// does know the difference: while a playlist runs inserted on top of another,
// its status carries `breadcrumbs`, the names of the playlists waiting
// underneath (Playlist::GetCurrentStatus, FPP 7.0+). With nothing inserted
// the field is absent.
//
// Two facts, no estimates: something is inserted (breadcrumbs) AND the song
// playing is one this plugin inserted. Both are needed. Breadcrumbs appear for
// any insert (a preset, a playlist Branch entry, another plugin), and a
// requested song can also come round in the show's own order with nothing
// inserted at all. Playlist and queue sizes play no part.
//
// $requestNow: the song this plugin inserted that is playing, '' when the song
// playing isn't one of ours, null when it was already playing as the listener
// started (unknown; treated as before 0.14.33: the Remote Playlist inserted on
// top of something is a request).
// $pendingHead / $playingName: a request for the very song that is playing
// starts without the name changing, so $requestNow never sees it begin. With
// something inserted and the first waiting request named like the song
// playing, that song is the request.
function sp_request_playing($fppStatus, $remotePlaylist, $requestNow, $pendingHead = '', $playingName = '') {
    $current = isset($fppStatus->current_playlist->playlist)
        ? (string)$fppStatus->current_playlist->playlist : '';
    if ($current === '') return false;
    if ($current === QUEUE_PLAYLIST) return true;          // only this plugin inserts it
    if ($remotePlaylist === '' || $current !== $remotePlaylist) return false;
    if (empty($fppStatus->breadcrumbs)) return false;      // nothing underneath: this is the show
    if ($requestNow === null) return true;
    if ($pendingHead !== '' && $pendingHead === $playingName) return true;
    return $requestNow !== '';
}

// The playlist a request was inserted on top of (the innermost breadcrumb).
function sp_playlist_underneath($fppStatus) {
    if (empty($fppStatus->breadcrumbs) || !is_array($fppStatus->breadcrumbs)) return '';
    $crumbs = $fppStatus->breadcrumbs;
    return (string)end($crumbs);
}

// What to report as "next" while the show can't be read: during a request
// (FPP's live-order API then shows only the request's copy, not the paused
// show) or while the show is paused. $held is the show's next song as last
// worked out while it played, or the paused song itself for an immediate
// insert, which resumes where it stopped. It only counts for the playlist it
// was worked out from.
function sp_held_next($held, $playlist) {
    if ($held === null || $playlist === '' || $held['playlist'] !== $playlist) {
        return array('name' => '', 'exact' => false);
    }
    return array('name' => $held['name'], 'exact' => $held['exact']);
}

// After an immediate insert FPP pauses the song playing and resumes it, mid-
// song, once the request is over: that song is where the show goes back to.
function sp_hold_paused_song(&$held, $currentlyPlaying, $playlist) {
    if ($currentlyPlaying === '' || $playlist === '') return;
    $held = array('name' => $currentlyPlaying, 'exact' => true, 'playlist' => $playlist);
}

// ============================================================
// PSA sent from ShowPilot (v0.14.37+, ShowPilot v0.33.287-master.1+)
// ============================================================
// The owner pressed Play now / Play next on ShowPilot's PSAs page or
// Cockpit. ShowPilot puts { id, sequence, playlistIndex, when: 'now'|'next' }
// on its answer to the position report until the PSA starts; this acts once
// per id. Works in every viewer mode (a person pressed the button), and
// ShowPilot hands out no vote winner or request until the PSA starts, so
// nothing else takes FPP's insert slot meanwhile.
//
//   now  - Insert Playlist Immediate: FPP pauses the song and resumes it
//          after the PSA. If one of our requests is playing, the PSA goes
//          after it instead (a request isn't cut off, and nesting inserts
//          from the request playlist misbehaves, ShowPilot GitHub #37).
//   next - Insert Playlist After Current.
//
// The PSA becomes the only entry of the pending queue, so while it plays it
// counts as ours (the show's own next song is reported, and nothing cuts into
// it). A request that was waiting in FPP's insert slot is handed out again by
// ShowPilot once the PSA starts, and goes in after the PSA.
function sp_psa_now($pn, $fppStatus, $cfg, $requestNow, &$pendingQueue, $currentlyPlaying,
                    $currentPlaylistNow, &$heldNext, &$lastPsaNowId, &$lastQueuedAt) {
    $id  = (isset($pn->id) && is_string($pn->id)) ? substr($pn->id, 0, 64) : '';
    $seq = (isset($pn->sequence) && is_string($pn->sequence)) ? $pn->sequence : '';
    if ($id === '' || $seq === '' || $id === $lastPsaNowId) return;
    $lastPsaNowId = $id;
    if (empty($cfg['remotePlaylist'])) {
        logEntry("WARN - PSA '$seq' not played: no Remote Playlist is set");
        return;
    }
    $idx = resolveRemotePlaylistIndex($cfg['remotePlaylist'], $seq, isset($pn->playlistIndex) ? $pn->playlistIndex : null);
    if ($idx === null) {
        logEntry("WARN - PSA '$seq' is not in Remote Playlist '" . $cfg['remotePlaylist'] . "' - not playing it. Add it there, then Sync Now.");
        return;
    }
    $fppPos = sp_fpp_insert_position($cfg['remotePlaylist'], $idx);
    $requestPlaying = sp_request_playing($fppStatus, $cfg['remotePlaylist'], $requestNow,
                                         $pendingQueue[0]['name'] ?? '', $currentlyPlaying);
    $wantNow = isset($pn->when) && $pn->when === 'now';
    // ShowPilot v0.33.288-beta.9+ also sends ordinary songs this way (Custom
    // Triggers, the Play Song commands): kind 'trigger'. Same handling; only
    // the log wording differs.
    $what = (isset($pn->kind) && $pn->kind === 'trigger') ? 'Song' : 'PSA';
    $pendingQueue = array(['name' => $seq, 'idx' => intval($idx)]);
    $lastQueuedAt = time();
    if ($wantNow && !$requestPlaying) {
        logEntry("$what from ShowPilot: playing $seq now (FPP position $fppPos); '$currentlyPlaying' carries on after it");
        insertPlaylistImmediate($cfg['remotePlaylist'], $fppPos);
        sp_hold_paused_song($heldNext, $currentlyPlaying, $currentPlaylistNow);
    } else {
        logEntry("$what from ShowPilot: $seq plays after the current song (FPP position $fppPos)"
            . ($wantNow ? ", because a request is playing" : ""));
        insertPlaylistAfterCurrent($cfg['remotePlaylist'], $fppPos);
    }
}

// ============================================================
// Main loop
// ============================================================

$lastPlayingReported = "";
$lastNextReported = "";
$lastNextExact = false;
$lastNextStartsAt = null;
$lastNextReturn = false;
$lastNextPlaying = '';
$lastQueuedAt = 0;
$lastWasRemote = false;       // Tracks previous loop's $playingFromRemote value
// Pending queue: array of ['name' => sequenceName, 'idx' => playlistIndex]
// Tracks songs handed to FPP that haven't played yet. Used to rebuild the
// insertPlaylistAfterCurrent range whenever a new request comes in.
$pendingQueue = array();
// The song this plugin inserted that is playing now ('' = the song playing
// isn't one of ours, null = unknown: it was already playing when the listener
// started). See sp_request_playing.
$requestNow = null;
$startedMidSong = true;       // false once FPP has been seen idle or a song has started
// The show's next song, kept for while a request plays on top of it:
// array('name', 'exact', 'playlist') or null. See sp_held_next.
$heldNext = null;
// PSAs sent from ShowPilot's PSAs page / Cockpit (v0.14.37): the id of the last
// one acted on (ShowPilot repeats it until the PSA starts).
$lastPsaNowId = '';
$lastHeartbeat = 0;
$sequencesClearedWhenIdle = false;
// Throttles the "not in Remote Playlist" warning — in interrupt mode the
// server re-offers the same entry on every poll.
$lastUnresolvedSeq = '';
$lastUnresolvedAt = 0;

// Mode cache for the queue-decision logic. Refreshed periodically so we
// don't round-trip on every loop iteration just to know voting vs jukebox.
$cachedMode = null;
$cachedModeAt = 0;
// True once ShowPilot answers the mode check with peek (v0.33.249+). Those
// servers hand out one request at a time and repeat it until it starts, so
// each request is inserted on its own and the "ShowPilot Queue" playlist
// isn't used (see the queue decision below).
$serverOneAtATime = false;
// True while the hard-stop guard is holding requests (logs once per hold).
$hardStopHolding = false;
// Until this time, a request held by the guard may cut in at the very start
// of the next playlist's first song (0 = not armed).
$hardStopCatchUpUntil = 0;
$hardStopHeldIn = '';         // playlist that was running when the hold began
$hardStopCutAt = 0;           // when the schedule was due to cut that playlist off
// Graceful changeover (see sp_write_request_pending and the C++ hook).
$scheduleInterrupted = '';    // schedule playlist whose item a request paused; '' once a schedule item plays again
$gracefulStopFrom = '';       // top-level playlist last seen stopping gracefully
$gracefulStopAt = 0;          // when it was last seen stopping
$gracefulCatchUpArmed = false;

// On startup: repair any playlists left edited by pre-0.14 versions, then
// publish the current cooldown state for the C++ hook.
migrateLegacyCooldowns();
pruneExpiredCooldowns();
saveActiveCooldowns();

while (true) {
    // Refresh settings each loop — allows the FPP UI to change things live
    $s = sp_read_config();
    if (empty($s)) {
        logEntry("ERROR - Unable to read plugin config. Retrying in 5s.");
        sleep(5);
        continue;
    }

    $enabled = sp_setting($s, 'listenerEnabled') === 'true';
    $restarting = sp_setting($s, 'listenerRestarting') === 'true';

    // The Remote Playlist dropdown saves immediately and Sync Now uses the new
    // value, so the listener must follow it live too. Holding the startup value
    // until a restart meant inserting positions from the new playlist into the
    // old one (e.g. a Halloween vote playing a Christmas song).
    $livePlaylist = sp_setting($s, 'remotePlaylist');
    if ($livePlaylist !== $cfg['remotePlaylist']) {
        logEntry("Remote Playlist changed: '" . $cfg['remotePlaylist'] . "' -> '$livePlaylist'");
        $cfg['remotePlaylist'] = $livePlaylist;
    }

    if ($restarting) {
        WriteSettingToFile("listenerEnabled", urlencode("true"), SP_SETTINGS_KEY);
        WriteSettingToFile("listenerRestarting", urlencode("false"), SP_SETTINGS_KEY);
        logEntry("Restarting ShowPilot Blackbox v" . $PLUGIN_VERSION);
        $cfg = loadRuntimeSettings() ?? $cfg;
        logEntry("ShowPilot Server URL: " . $cfg['serverUrl']);
    }

    if (!sp_plugin_on($s)) {
        // Server tab → "ShowPilot on this FPP" is off (a backup FPP): stop
        // talking to ShowPilot at all, audio daemon included, until it's
        // turned back on (which restarts both).
        logEntry("ShowPilot is turned off on this FPP (Server tab) — stopping the listener and audio daemon.");
        @shell_exec('pkill -f ' . escapeshellarg(__DIR__ . '/showpilot_audio.js') . ' 2>/dev/null');
        exit(0);
    }

    if (!$enabled) {
        // Stop command was fired — actually exit the process so postStart.sh
        // (or a manual restart) can launch a fresh one. This way pgrep shows
        // accurate status.
        logEntry("Listener disabled via stop command — exiting.");
        exit(0);
    }

    // Automatic playlist sync: only starts a background job (see above).
    sp_autosync_tick($cfg['remotePlaylist'], $s);

    // Heartbeat
    if (time() - $lastHeartbeat >= $cfg['heartbeatIntervalSec']) {
        ofHeartbeat();
        $lastHeartbeat = time();
    }

    // Show buttons: run any presses waiting on ShowPilot (only while on).
    sp_show_buttons_tick();
    // Live announcements: queue any waiting on ShowPilot (only while on).
    sp_announce_tick();
    // FPP Monitor: send a status snapshot when it's due (only when asked).
    sp_fpp_monitor_tick();

    // Poll FPP
    $statusT0 = microtime(true);
    $fppStatus = getFppStatus();
    // When the status was read (midpoint of the request), for position reports.
    $statusReadAtMs = ($statusT0 + microtime(true)) * 500;
    if ($fppStatus === null) {
        logEntry_verbose("FPP status unavailable");
        sleep(5);
        continue;
    }

    $statusName = $fppStatus->status_name ?? '';

    if ($statusName === 'idle') {
        if (!$sequencesClearedWhenIdle) {
            ofReportPlaying('');
            ofReportNext('');
            $lastPlayingReported = '';
            $lastNextReported = '';
            $lastNextExact = false;
            $lastNextStartsAt = null;
            $lastNextReturn = false;
            if (!empty($pendingQueue) && time() - $gracefulStopAt <= 30) {
                // Between playlists at a graceful changeover: the native hook
                // plays this request when the next playlist starts. Forgetting
                // it here would insert it a second time.
                logEntry_verbose("FPP idle between playlists; '" . $pendingQueue[0]['name'] . "' plays when the next one starts");
            } else {
                $pendingQueue = array();
            }
            $scheduleInterrupted = '';
            $requestNow = '';
            $startedMidSong = false;
            $heldNext = null;
            $sequencesClearedWhenIdle = true;
            $lastQueuedAt = 0;
            $lastWasRemote = false;
            logEntry_verbose("FPP idle. Cleared sequences on server.");
            sp_publish_request_pending();
        }
        usleep($cfg['fppStatusCheckTime'] * 1000000);
        continue;
    }

    $sequencesClearedWhenIdle = false;
    $currentlyPlaying = getSequenceName($fppStatus);

    $currentPlaylistNow = isset($fppStatus->current_playlist->playlist)
        ? $fppStatus->current_playlist->playlist : '';

    // Only report changes
    if ($currentlyPlaying !== '' && $currentlyPlaying !== $lastPlayingReported) {
        logEntry("Now playing: $currentlyPlaying");
        // Pull current playback position from FPP status — used by the server to
        // compute correct started_at when a sequence is resumed mid-track (e.g.
        // after a request interrupt). FPP exposes seconds_played as a float.
        // 0.14.45: FPP's millisecond clock when it has one; seconds_played
        // is whole seconds, up to a second off.
        $secondsPlayed = isset($fppStatus->milliseconds_elapsed)
            ? floatval($fppStatus->milliseconds_elapsed) / 1000.0
            : (isset($fppStatus->seconds_played) ? floatval($fppStatus->seconds_played) : null);
        ofReportPlaying($currentlyPlaying, $secondsPlayed, $statusReadAtMs);
        $lastPlayingReported = $currentlyPlaying;

        // When a sequence starts playing, update our pending queue.
        // Find it by name; if found, remove it and everything before it
        // (FIFO — earlier entries already played). Rebuild FPP's after-current
        // range from whatever is still pending.
        $foundIdx = -1;
        foreach ($pendingQueue as $i => $entry) {
            if ($entry['name'] === $currentlyPlaying) {
                $foundIdx = $i;
                break;
            }
        }
        if ($foundIdx >= 0) {
            $requestNow = $currentlyPlaying;
        } elseif ($startedMidSong) {
            $requestNow = null;      // already playing when we started: can't tell
        } else {
            $requestNow = '';
        }
        $startedMidSong = false;

        if ($foundIdx >= 0) {
            $pendingQueue = array_slice($pendingQueue, $foundIdx + 1);
            // FPP already has the remaining songs queued from the original
            // insertPlaylistAfterCurrent range — no need to re-insert.
            // Re-inserting while FPP is already playing from ShowPilot Queue
            // resets FPP's internal queue pointer and causes it to loop back
            // to song 1 instead of continuing to the next queued song.
            // We only re-insert when a NEW request is added (handled below).
            if (!empty($pendingQueue)) {
                logEntry_verbose("Queue advanced past '$currentlyPlaying': " . count($pendingQueue) . " songs remaining");
            } else {
                logEntry_verbose("Queue exhausted after '$currentlyPlaying'");
            }
        } else {
            // Not one of ours — schedule resumed, clear pending queue.
            // But don't clear if we're still playing from ShowPilot Queue
            // (FPP is advancing through our queued range).
            $requestPlayingNow = sp_request_playing($fppStatus, $cfg['remotePlaylist'], $requestNow, $pendingQueue[0]['name'] ?? '', $currentlyPlaying);
            if (!$requestPlayingNow) {
                $scheduleInterrupted = '';
            }
            if (!$requestPlayingNow && !empty($pendingQueue)) {
                logEntry_verbose("Schedule resumed; clearing pending queue");
                $pendingQueue = array();
            }
        }
    }

    // Live position report — every loop iteration when audio is playing.
    // This is the new sync mechanism: viewers receive these positions in
    // near-real-time and use them as the authoritative anchor for audio
    // playback alignment, instead of extrapolating from a track-start
    // timestamp. The plugin reports "FPP is at position X.Y right now,"
    // server stores it with arrival timestamp, viewers compute their
    // target position from (X.Y + elapsed_since_arrival).
    //
    // Fired regardless of whether the sequence changed — the whole point
    // is continuous fresh data, not edge-triggered like ofReportPlaying.
    // Only suppressed when nothing is playing (sequence name empty).
    //
    // Field selection: FPP's `milliseconds_elapsed` (introduced in
    // mid-2024 FPP versions) gives millisecond-precision playback time.
    // The older `seconds_played` and `seconds_elapsed` fields are
    // integer-rounded and therefore unsuitable for sub-second sync — a
    // 1Hz integer with up to 999ms of phase error inside each tick is
    // worse than not reporting at all for our purposes. We only report
    // when milliseconds_elapsed is available; older FPP versions fall
    // back to track-start extrapolation on the viewer side, which is
    // what we had before this feature.
    if ($currentlyPlaying !== '' && isset($fppStatus->milliseconds_elapsed)) {
        $livePos = floatval($fppStatus->milliseconds_elapsed) / 1000.0;
        $posResp = ofReportPosition($currentlyPlaying, $livePos, $statusReadAtMs);
        if (is_object($posResp) && isset($posResp->psaNow) && is_object($posResp->psaNow)) {
            sp_psa_now($posResp->psaNow, $fppStatus, $cfg, $requestNow, $pendingQueue, $currentlyPlaying,
                       $currentPlaylistNow, $heldNext, $lastPsaNowId, $lastQueuedAt);
        }
    }

    // While one of our requests plays, FPP's live order shows only the
    // request's copy, so report where the show goes back to instead: the next
    // song as last worked out while the show played. A paused show (FPP's
    // pause, or the moment an immediate insert pauses it) keeps its answer too.
    // At a graceful changeover the requests play in front of the next
    // playlist instead: its first song comes after them (sp_changeover_next).
    $statusNow = $fppStatus->status_name ?? '';
    $requestPlayingNow = sp_request_playing($fppStatus, $cfg['remotePlaylist'], $requestNow, $pendingQueue[0]['name'] ?? '', $currentlyPlaying);
    $changeoverNext = sp_changeover_next($fppStatus, $requestPlayingNow);
    if ($changeoverNext !== null) {
        $next = $changeoverNext;
    } elseif ($requestPlayingNow) {
        $next = sp_held_next($heldNext, sp_playlist_underneath($fppStatus));
    } elseif ($statusNow === 'paused') {
        $next = sp_held_next($heldNext, $currentPlaylistNow);
    } else {
        $next = getNextScheduledSequence($fppStatus, $currentlyPlaying, $cfg['remotePlaylist']);
        if ($statusNow === 'playing' && $currentPlaylistNow !== '') {
            $heldNext = array('name' => $next['name'], 'exact' => $next['exact'],
                              'playlist' => $currentPlaylistNow);
        }
    }
    $nextAt = isset($next['startsAt']) ? $next['startsAt'] : null;
    $nextReturn = !empty($next['returnPoint']);
    // Re-send when the start time moves (a pause/resume, a corrected estimate).
    $timingChanged = ($nextAt === null) !== ($lastNextStartsAt === null)
        || ($nextAt !== null && abs($nextAt - $lastNextStartsAt) > 40);
    // A return point is sent again at each song change: a request added
    // meanwhile can make ShowPilot save the playing request as one.
    if ($next['name'] !== $lastNextReported || $next['exact'] !== $lastNextExact || $timingChanged
        || $nextReturn !== $lastNextReturn || ($nextReturn && $currentlyPlaying !== $lastNextPlaying)) {
        // Always report — including empty string, so server clears its value
        $startsIn = $nextAt === null ? null : (int)round($nextAt - microtime(true) * 1000);
        if ($startsIn !== null && $startsIn < -1000) $startsIn = null;
        ofReportNext($next['name'], $next['exact'], $startsIn, $nextReturn);
        $lastNextReported = $next['name'];
        $lastNextExact = $next['exact'];
        $lastNextStartsAt = $nextAt;
        $lastNextReturn = $nextReturn;
        $lastNextPlaying = $currentlyPlaying;
    }

    // Check whether we should queue a viewer-selected sequence
    //
    // Voting mode is round-based: a winner is decided per-song, and the
    // winner becomes the NEXT song. Continuously polling and inserting
    // would (a) advance the round on the first vote that comes in, and
    // (b) potentially interrupt the current song mid-way. Both wrong.
    // So in voting mode, we behave like non-interrupt regardless of
    // the interruptSchedule config flag.
    //
    // Jukebox mode keeps interruptSchedule as configured — that's the
    // mode where "play this song right now" makes sense.
    //
    // To know which mode we're in without a round-trip on every loop,
    // we cache the last-seen mode. Refresh once per minute or when we
    // need to fetch state for a queue decision anyway. Cache vars are
    // declared in outer scope (above the while loop).
    if ($cachedMode === null || (time() - $cachedModeAt) > 60) {
        // peek: this check only reads the mode. Without it, ShowPilot handed
        // the next request to this call and the request was lost (FPP skipped
        // the first of several quick requests, ShowPilot GitHub #37).
        $modeState = ofGetState(true);
        if ($modeState !== null && isset($modeState->mode)) {
            $cachedMode = $modeState->mode;
            $cachedModeAt = time();
            $oneAtATime = !empty($modeState->peek);
            if ($oneAtATime !== $serverOneAtATime) {
                logEntry_verbose($oneAtATime ? "ShowPilot hands out one request at a time; inserting each on its own"
                                             : "Older ShowPilot server; using the ShowPilot Queue playlist for several requests");
                $serverOneAtATime = $oneAtATime;
            }
        }
    }
    $isVotingMode = ($cachedMode === 'VOTING');
    $isRaceMode   = ($cachedMode === 'RACE');
    // For race mode we need the fresh state to know if interrupt is set,
    // so we start conservative (no interrupt) and override inside $shouldCheck
    // after fetching fresh state. Voting never interrupts.
    $effectiveInterrupt = $cfg['interruptSchedule'] && !$isVotingMode && !$isRaceMode;

    // ----------------------------------------------------------------
    // Queue decision logic
    //
    // FPP supports inserting a playlist RANGE (startIndex/endIndex) via
    // insertPlaylistAfterCurrent. Multiple songs inserted as a range all
    // queue up in FPP and can be skipped through. We maintain $pendingQueue
    // (ordered list of {name, idx}) and rebuild the range on every new
    // request so FPP always has the full remaining queue.
    //
    // Flow:
    //   First request, main playlist playing → insertPlaylistImmediate(song)
    //   Additional requests → append to $pendingQueue, rebuild afterCurrent range
    //   Song starts playing → remove from $pendingQueue, rebuild range
    // ----------------------------------------------------------------
    // True while one of our requests is playing (sp_request_playing). Not
    // simply "the Remote Playlist is current": when the Remote Playlist is
    // the show's own playlist that is true all show long, and a request
    // would never cut in.
    $playingFromRemote = sp_request_playing($fppStatus, $cfg['remotePlaylist'], $requestNow, $pendingQueue[0]['name'] ?? '', $currentlyPlaying);

    // Detect transitions for logging
    if ($lastWasRemote && !$playingFromRemote) {
        logEntry_verbose("Remote playlist ended — returned to main playlist");
    }
    $lastWasRemote = $playingFromRemote;

    // Always check for new requests — we handle rate limiting via $lastQueuedAt
    $shouldCheck = true;
    // In non-interrupt / voting mode, only check near end of song.
    // Race mode always fetches fresh state so the inner race block can
    // apply its own seconds_remaining gate based on the interrupt flag.
    if (!$effectiveInterrupt && !$isRaceMode || $isVotingMode) {
        $secondsRemaining = intVal($fppStatus->seconds_remaining ?? 999);
        $shouldCheck = ($secondsRemaining < $cfg['requestFetchTime']);
    }
    // For race mode with no interrupt configured, also gate on seconds_remaining
    // here to avoid hammering the API every second while waiting for song end.
    if ($isRaceMode && !$cfg['interruptSchedule']) {
        $secondsRemaining = intVal($fppStatus->seconds_remaining ?? 999);
        $shouldCheck = ($secondsRemaining < $cfg['requestFetchTime']);
    }

    // After inserting, hold briefly to avoid duplicate fetches within
    // the same second (loop runs every 1s, HTTP round trip takes ~100ms).
    // "Additional Wait Time" in the UI extends this hold.
    if ($shouldCheck && $lastQueuedAt > 0) {
        $sinceQueue = time() - $lastQueuedAt;
        if ($sinceQueue < 2 + $cfg['additionalWaitTime']) {
            $shouldCheck = false;
            logEntry_verbose("Post-insert hold ({$sinceQueue}s), skipping");
        }
    }

    // Hard-stop guard (see sp_hard_stop_in): don't take a jukebox request
    // that couldn't finish before the schedule cuts this playlist off. In
    // Listen Only the mode check reports JUKEBOX too. Voting and race rounds
    // are left alone (holding a winner would lose the round).
    $holdForHardStop = false;
    if ($cachedMode === 'JUKEBOX' && !empty($cfg['remotePlaylist'])) {
        $cutIn = sp_hard_stop_in($fppStatus);
        if ($cutIn !== null) {
            // A request cuts in now, or waits for the current song to end.
            $startIn = ($effectiveInterrupt && !$playingFromRemote)
                ? 0 : max(0, intval($fppStatus->seconds_remaining ?? 0));
            $longest = sp_remote_max_duration($cfg['remotePlaylist']);
            if ($startIn + $longest + 5 > $cutIn) {
                $holdForHardStop = true;
                $shouldCheck = false;
                $hardStopCutAt = time() + $cutIn;
                if (!$hardStopHolding) {
                    logEntry("Schedule hard-stops this playlist in {$cutIn}s; requests wait in ShowPilot"
                        . " until the next playlist starts, so none is cut off part-way");
                    $hardStopHeldIn = $currentPlaylistNow;
                }
            }
        }
    }
    if ($hardStopHolding && !$holdForHardStop) {
        logEntry_verbose("Hard-stop guard released");
        // The schedule moved straight on to another playlist at the cut: let
        // a waiting request play first instead of after that playlist's first
        // song. Only right at the cut; a playlist started later (e.g. by hand
        // after a curfew stop) follows its own Interrupt Schedule setting.
        if ($currentPlaylistNow !== '' && $currentPlaylistNow !== $hardStopHeldIn
            && abs(time() - $hardStopCutAt) <= 15) {
            $hardStopCatchUpUntil = time() + 10;
        }
    }
    $hardStopHolding = $holdForHardStop;

    // Graceful changeover: the native hook plays the request lined up at the
    // changeover once the next playlist's lead-in is done. A request ShowPilot
    // handed out too late for that (or a next playlist with no lead-in) gets
    // the same catch-up as after a hard stop.
    $topNow = sp_top_playlist($fppStatus);
    if ($statusName === 'stopping gracefully') {
        if ($topNow !== $gracefulStopFrom || time() - $gracefulStopAt > 30) {
            logEntry_verbose("'$topNow' is stopping gracefully; requests keep playing and the next playlist starts after them");
            $gracefulCatchUpArmed = false;
        }
        $gracefulStopFrom = $topNow;
        $gracefulStopAt = time();
    } elseif ($gracefulStopAt > 0 && !$gracefulCatchUpArmed && $statusName === 'playing'
        && $topNow !== '' && $topNow !== $gracefulStopFrom && time() - $gracefulStopAt <= 15
        && $cachedMode === 'JUKEBOX' && !$holdForHardStop) {
        $gracefulCatchUpArmed = true;
        $hardStopCatchUpUntil = time() + 10;
    }

    // Catch-up: in the first seconds of the new playlist's first song, ask
    // ShowPilot once and cut a waiting request in straight away, even if
    // Interrupt Schedule is off. FPP pauses the song and carries on from
    // there after the request (and any requests that follow it).
    $catchUpNow = false;
    if ($hardStopCatchUpUntil > 0) {
        $playedSec = isset($fppStatus->seconds_played) ? floatval($fppStatus->seconds_played) : 99;
        if (time() > $hardStopCatchUpUntil || $playingFromRemote || $playedSec > 3
            || $cachedMode !== 'JUKEBOX' || $holdForHardStop) {
            $hardStopCatchUpUntil = 0;
        } else {
            $catchUpNow = true;
            $shouldCheck = true;
            $effectiveInterrupt = true;
        }
    }

    if ($shouldCheck && !empty($cfg['remotePlaylist'])) {
        $state = ofGetState();
        if ($state !== null && $catchUpNow) {
            $hardStopCatchUpUntil = 0;   // asked once; any answer ends the catch-up
            // Logged where a request is actually inserted: at a graceful
            // changeover the native hook has usually played it already.
        }
        if ($state !== null) {
            // Record cooldowns for the C++ playlist hook. No playlist files
            // are touched; the hook only ever acts on the top-level playlist
            // and skips anything listed in "exclude".
            if (isset($state->playlistPatches) && is_array($state->playlistPatches)) {
                recordCooldownPatches($state->playlistPatches);
            }

            $nextSeq = null;
            $nextIdx = null;
            $raceInterrupt = false; // overridden inside RACE block if applicable
            $isJukeboxRequest = false;

            if (isset($state->mode) && $state->mode === 'VOTING' && isset($state->winningVote)) {
                $nextSeq = $state->winningVote->sequence ?? null;
                $nextIdx = $state->winningVote->playlistIndex ?? null;
                if ($nextSeq) logEntry("Voting: winner is $nextSeq (index $nextIdx)");
            } elseif (isset($state->mode) && $state->mode === 'JUKEBOX' && isset($state->nextRequest)) {
                $nextSeq = $state->nextRequest->sequence ?? null;
                $nextIdx = $state->nextRequest->playlistIndex ?? null;
                $isJukeboxRequest = true;
                if ($nextSeq) logEntry_verbose("Jukebox: next request is $nextSeq (index $nextIdx)");
            } elseif (isset($state->mode) && $state->mode === 'RACE') {
                // Race mode (v0.13.58+)
                // When a winner is decided, queue it immediately regardless of
                // seconds_remaining. If interrupt is on, insertPlaylistImmediate
                // fires; if off, insertPlaylistAfterCurrent fires — the song plays
                // next without waiting for the current song to be almost over.
                if (isset($state->raceWinner)) {
                    $raceInterrupt = !empty($state->raceWinner->interrupt);
                    $nextSeq = $state->raceWinner->sequence ?? null;
                    $nextIdx = $state->raceWinner->playlistIndex ?? null;
                    if ($nextSeq) logEntry("Race: queuing winner $nextSeq (index $nextIdx, interrupt=" . ($raceInterrupt ? 'yes' : 'no') . ")");
                } else {
                    logEntry_verbose("Race mode active, no winner yet");
                }
            }

            // Never trust the server's index blindly — verify it against the
            // Remote Playlist FPP will actually insert from (see
            // resolveRemotePlaylistIndex). If the song isn't in that playlist,
            // skip rather than play whatever sits at that position.
            if ($nextSeq !== null) {
                $resolvedIdx = resolveRemotePlaylistIndex($cfg['remotePlaylist'], $nextSeq, $nextIdx);
                if ($resolvedIdx === null) {
                    if ($nextSeq !== $lastUnresolvedSeq || (time() - $lastUnresolvedAt) >= 60) {
                        logEntry("WARN - '$nextSeq' is not in Remote Playlist '" . $cfg['remotePlaylist']
                            . "' — not inserting. Check the Remote Playlist setting, then Sync Now.");
                        $lastUnresolvedSeq = $nextSeq;
                        $lastUnresolvedAt = time();
                    }
                    $nextSeq = null;
                    $nextIdx = null;
                } elseif ($nextIdx === null || intval($nextIdx) !== $resolvedIdx) {
                    logEntry("'$nextSeq': server index " . ($nextIdx === null ? 'none' : intval($nextIdx))
                        . " is stale; using position $resolvedIdx in '" . $cfg['remotePlaylist']
                        . "'. Run Sync Now to refresh.");
                    $nextIdx = $resolvedIdx;
                }
            }

            if ($nextSeq !== null && $nextIdx !== null && $serverOneAtATime && $isJukeboxRequest) {
                // ShowPilot v0.33.249+: it repeats the request it handed out
                // until it starts, and hands out the next one only after that.
                // So insert each one on its own, straight from the Remote
                // Playlist, and remember just that one (to ignore the repeats).
                // The ShowPilot Queue playlist isn't used: inserting it while
                // FPP was already playing from it nested the two, and when the
                // inner one ended FPP resumed the outer one and played songs
                // again (ShowPilot GitHub #37). A leftover entry in the pending
                // list also slipped old songs back into that playlist.
                $already = (count($pendingQueue) === 1 && $pendingQueue[0]['name'] === $nextSeq);
                if (!$already) {
                    $lastQueuedAt = time();
                    $fppPos = sp_fpp_insert_position($cfg['remotePlaylist'], $nextIdx);
                    // pos/at: handed on at a graceful changeover (sp_publish_request_pending).
                    $pendingQueue = array(['name' => $nextSeq, 'idx' => intval($nextIdx), 'pos' => $fppPos, 'at' => time()]);
                    if (!$playingFromRemote && $effectiveInterrupt) {
                        if ($catchUpNow) logEntry("Playlist changed at the schedule's changeover; playing the waiting request first");
                        logEntry("Interrupting schedule with: $nextSeq at playlist index $nextIdx"
                            . ($fppPos !== intval($nextIdx) ? " (FPP position $fppPos after the lead-in)" : ""));
                        $scheduleInterrupted = sp_top_playlist($fppStatus);
                        insertPlaylistImmediate($cfg['remotePlaylist'], $fppPos);
                        sp_hold_paused_song($heldNext, $currentlyPlaying, $currentPlaylistNow);
                    } else {
                        logEntry("Queuing (request queued): $nextSeq at index $nextIdx"
                            . ($fppPos !== intval($nextIdx) ? " (FPP position $fppPos after the lead-in)" : ""));
                        insertPlaylistAfterCurrent($cfg['remotePlaylist'], $fppPos);
                    }
                } else {
                    logEntry_verbose("'$nextSeq' already queued, waiting for it to start");
                }
            } elseif ($nextSeq !== null && $nextIdx !== null) {
                // Check if this song is already in our pending queue (shouldn't
                // happen since ShowPilot pops on handoff, but be safe)
                $alreadyPending = false;
                foreach ($pendingQueue as $entry) {
                    if ($entry['name'] === $nextSeq) { $alreadyPending = true; break; }
                }

                if (!$alreadyPending) {
                    // Add to pending queue and rebuild the ShowPilot Queue playlist
                    $pendingQueue[] = ['name' => $nextSeq, 'idx' => intval($nextIdx)];
                    $lastQueuedAt = time();
                    $queueCount = count($pendingQueue);

                    // Rebuild the dynamic queue playlist file with all pending songs
                    $rebuilt = rebuildQueuePlaylist($pendingQueue);

                    if (!$playingFromRemote && $queueCount === 1 && ($effectiveInterrupt || $raceInterrupt)) {
                        // First request, main playlist playing — interrupt immediately
                        $fppPos = sp_fpp_insert_position($cfg['remotePlaylist'], $nextIdx);
                        if ($catchUpNow) logEntry("Playlist changed at the schedule's changeover; playing the waiting request first");
                        logEntry("Interrupting schedule with: $nextSeq at playlist index $nextIdx"
                            . ($fppPos !== intval($nextIdx) ? " (FPP position $fppPos after the lead-in)" : ""));
                        $scheduleInterrupted = sp_top_playlist($fppStatus);
                        insertPlaylistImmediate($cfg['remotePlaylist'], $fppPos);
                        sp_hold_paused_song($heldNext, $currentlyPlaying, $currentPlaylistNow);
                    } elseif ($rebuilt && $queueCount > 1) {
                        // Additional requests — insert full queue as a range so
                        // skip works through all pending songs
                        $reason = $isVotingMode ? "voting mode"
                            : (!$cfg['interruptSchedule'] ? "non-interrupt mode"
                            : "request queued");
                        logEntry("Queuing ($reason): $nextSeq added ($queueCount songs total in queue)");
                        insertPlaylistAfterCurrent(QUEUE_PLAYLIST, 1, $queueCount);
                    } else {
                        // Fallback: single-song insert into remote playlist
                        $reason = $isVotingMode ? "voting mode" : "request queued";
                        $fppPos = sp_fpp_insert_position($cfg['remotePlaylist'], $nextIdx);
                        logEntry("Queuing ($reason): $nextSeq at index $nextIdx"
                            . ($fppPos !== intval($nextIdx) ? " (FPP position $fppPos after the lead-in)" : ""));
                        insertPlaylistAfterCurrent($cfg['remotePlaylist'], $fppPos);
                    }
                } else {
                    logEntry_verbose("'$nextSeq' already in pending queue, skipping");
                }

            } elseif (!$effectiveInterrupt) {
                // No winner/request. Hold off briefly so we don't re-poll
                // the same song end on every tick. (A sequence with no index
                // can't reach here: the resolve step above clears both.)
                $lastQueuedAt = time();
            }
        }
    }


    // Expire cooldowns promptly even when $shouldCheck is false or ShowPilot
    // is unreachable. The C++ hook also ignores expired entries on its own,
    // so this is housekeeping, not correctness.
    if (!empty($activeCooldowns) && pruneExpiredCooldowns()) {
        saveActiveCooldowns();
    }
    // Keep the hook's exclude list in sync with the configured request pool.
    setCooldownExclude(array($cfg['remotePlaylist'], QUEUE_PLAYLIST));
    sp_publish_request_pending();

    usleep($cfg['fppStatusCheckTime'] * 1000000);
}
