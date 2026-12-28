<?php
// ============================================================
// ShowPilot — connect without copying anything (needs ShowPilot's /api/pair)
// ============================================================
// Used by the plugin page. POST ?action=
//   find      look for ShowPilot on this FPP's own networks
//   request   {url}          ask that ShowPilot to connect; returns the
//                            4-digit number its admin page shows too
//   poll      has the owner approved it yet? Saves the address and token
//   code      {url, code}    use a setup code from ShowPilot's admin page
//
// The show token and the request's secret stay on this FPP (plugindata/);
// the browser only ever sees the number and the result.
// ============================================================
header('Content-Type: application/json');
header('Cache-Control: no-store');
$skipJSsettings = true;
require_once __DIR__ . '/showpilot_common.php';
require_once __DIR__ . '/version.php';

const SP_PAIR_PORTS = array(3100);
const SP_PAIR_MAX_HOSTS = 1024;

function pairOut($code, $payload) {
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

// Like sp_http(), but without a token: there isn't one yet.
function pairCall($base, $method, $path, $body = null, $timeout = 5) {
    $http = array('method' => $method, 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Accept: application/json\r\nContent-Type: application/json");
    if ($body !== null) $http['content'] = json_encode($body);
    $raw = @file_get_contents($base . $path, false, stream_context_create(array('http' => $http)), 0, 65536);
    $status = 0;
    foreach ($http_response_header ?? array() as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
    $json = $raw === false ? null : json_decode($raw, true);
    return array('status' => $status, 'body' => is_array($json) ? $json : null);
}

function pairError($r, $fallback) {
    if ($r['status'] === 0) return 'ShowPilot didn\'t answer at that address. Check that it is running.';
    if ($r['status'] === 404 && !isset($r['body']['code'])) return 'That ShowPilot is too old to connect this way. Update it, or paste the Show Token below.';
    return is_string($r['body']['error'] ?? null) ? substr($r['body']['error'], 0, 200) : $fallback;
}

// This FPP's own addresses with their network size, e.g. 192.168.1.20/24.
function pairOwnAddresses() {
    $out = array();
    foreach (explode("\n", (string)@shell_exec('ip -4 -o addr show scope global 2>/dev/null')) as $line) {
        if (preg_match('#^\d+:\s+(\S+)\s+inet (\d+\.\d+\.\d+\.\d+)/(\d+)#', $line, $m) && !preg_match('/^(docker|br-|veth|tun|wg|tailscale)/', $m[1])) {
            $out[] = array(ip2long($m[2]), (int)$m[3]);
        }
    }
    return $out;
}

// Every address worth asking. Big networks: only the /24 around this FPP.
function pairCandidates() {
    $hosts = array('127.0.0.1' => true);
    $saved = parse_url(sp_server_url(), PHP_URL_HOST);
    if (is_string($saved) && filter_var($saved, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $hosts[$saved] = true;
    foreach (pairOwnAddresses() as $a) {
        $bits = max($a[1], 24);
        if ($bits > 30) continue;
        $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
        $net = $a[0] & $mask;
        for ($i = 1; $i < (1 << (32 - $bits)) - 1 && count($hosts) < SP_PAIR_MAX_HOSTS; $i++) $hosts[long2ip($net + $i)] = true;
    }
    return array_keys($hosts);
}

// Which of these answer on the port? All asked at once, about a second.
function pairOpen(array $targets) {
    $open = array();
    foreach (array_chunk($targets, 256) as $chunk) {
        $wait = array();
        foreach ($chunk as $t) {
            $s = @stream_socket_client("tcp://$t", $en, $es, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if ($s) { stream_set_blocking($s, false); $wait[$t] = $s; }
        }
        $end = microtime(true) + 1.2;
        while ($wait && ($left = $end - microtime(true)) > 0) {
            $r = null; $w = $wait; $e = null;
            if (!@stream_select($r, $w, $e, 0, (int)(min($left, 0.2) * 1000000))) continue;
            foreach ($w as $t => $s) {
                if (@stream_socket_get_name($s, true) !== false) $open[] = $t;   // refused connections have no peer
                fclose($s);
                unset($wait[$t]);
            }
        }
        foreach ($wait as $s) fclose($s);
    }
    return $open;
}

function pairFind() {
    $targets = array();
    foreach (pairCandidates() as $h) foreach (SP_PAIR_PORTS as $p) $targets[] = "$h:$p";
    $found = array();
    foreach (pairOpen($targets) as $t) {
        $r = pairCall("http://$t", 'GET', '/api/pair/hello', null, 2);
        if (($r['body']['product'] ?? '') !== 'showpilot') continue;
        $found[] = array('url' => "http://$t", 'name' => substr((string)($r['body']['name'] ?? ''), 0, 80), 'version' => substr((string)($r['body']['version'] ?? ''), 0, 40));
    }
    // The same ShowPilot by its network address: keep that one, not 127.0.0.1.
    if (count($found) > 1 && $found[0]['url'] === 'http://127.0.0.1:3100') {
        foreach (pairOwnAddresses() as $a) foreach ($found as $f) if ($f['url'] === 'http://' . long2ip($a[0]) . ':3100') { array_shift($found); break 2; }
    }
    return $found;
}

function pairStateFile() { return sp_data_dir() . '/pairing.json'; }

// Only after ShowPilot handed over the token.
function pairSave($url, $token) {
    if (!is_string($token) || $token === '' || strlen($token) > 512 || preg_match('/\s/', $token)) pairOut(502, array('error' => 'ShowPilot sent an answer this plugin doesn\'t understand.'));
    if (!sp_set_show_token($token)) pairOut(500, array('error' => 'Could not save the show token on this FPP.'));
    WriteSettingToFile('serverUrl', urlencode($url), SP_SETTINGS_KEY);
    WriteSettingToFile('connectionMode', 'self', SP_SETTINGS_KEY);
    if (sp_server_url() !== $url) pairOut(500, array('error' => 'Could not save the ShowPilot address on this FPP.'));
    @unlink(pairStateFile());
    sp_log("Connected to ShowPilot at $url", 'pairing');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pairOut(405, array('error' => 'Method not allowed'));
$action = $_GET['action'] ?? '';
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = array();
$me = array('name' => (string)gethostname(), 'version' => $PLUGIN_VERSION);

if ($action === 'find') pairOut(200, array('found' => pairFind()));

if ($action === 'poll') {
    $st = json_decode((string)@file_get_contents(pairStateFile()), true);
    if (!is_array($st)) pairOut(200, array('state' => 'gone'));
    $r = pairCall($st['url'], 'POST', '/api/pair/status', array('id' => $st['id'], 'secret' => $st['secret']));
    if ($r['status'] !== 200) pairOut(200, array('state' => 'waiting', 'note' => pairError($r, 'ShowPilot didn\'t answer; still trying.')));
    $state = $r['body']['state'] ?? 'gone';
    if ($state === 'approved') { pairSave($st['url'], $r['body']['showToken'] ?? ''); pairOut(200, array('state' => 'connected', 'url' => $st['url'])); }
    if ($state !== 'waiting') @unlink(pairStateFile());
    pairOut(200, array('state' => $state === 'waiting' || $state === 'denied' ? $state : 'gone'));
}

if ($action === 'request' || $action === 'code') {
    $url = rtrim(trim((string)($in['url'] ?? '')), '/');
    if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = 'http://' . $url;
    if (!sp_is_valid_server_url($url)) pairOut(400, array('error' => 'Enter ShowPilot\'s address, like http://192.168.1.50:3100'));
    if ($action === 'request') {
        $r = pairCall($url, 'POST', '/api/pair/request', $me);
        $b = $r['body'];
        if ($r['status'] !== 200 || empty($b['id']) || empty($b['secret']) || !preg_match('/^\d{4}$/', (string)($b['number'] ?? ''))) pairOut(502, array('error' => pairError($r, 'ShowPilot didn\'t accept the request.')));
        if (!sp_write_private_file(pairStateFile(), json_encode(array('url' => $url, 'id' => $b['id'], 'secret' => $b['secret'])))) pairOut(500, array('error' => 'Could not write to the plugin\'s data folder.'));
        pairOut(200, array('number' => $b['number'], 'expiresInSec' => (int)($b['expiresInSec'] ?? 600)));
    }
    $r = pairCall($url, 'POST', '/api/pair/code', $me + array('code' => substr((string)($in['code'] ?? ''), 0, 40)));
    if ($r['status'] !== 200) pairOut(502, array('error' => pairError($r, 'ShowPilot didn\'t accept the code.')));
    pairSave($url, $r['body']['showToken'] ?? '');
    pairOut(200, array('state' => 'connected', 'url' => $url));
}

pairOut(400, array('error' => 'Unknown action'));
