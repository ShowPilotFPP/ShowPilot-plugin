<?php
// ============================================================
// Send to support (0.14.41) — Diagnostics tab.
// ============================================================
//   GET  support.php?action=preview      -> the exact report text (plain text)
//   POST support.php?action=send {message, email}
//        -> {ok, ref} after posting it to the ShowPilot support inbox
//           (https://logs.showpilot.dev/api/support, the same inbox as
//           ShowPilot's own Send to support)
//
// The report: plugin, FPP and OS versions, the board model, whether the
// listener runs, the plugin's settings and the last LOG_LINES lines of the
// plugin log. It's cleaned here before it's shown or sent: the show token,
// the ShowPilot server's address, this FPP's host name, IP addresses, web
// addresses' hosts, email addresses, latitude/longitude values, JWTs and
// long token-like strings are taken out, and settings about the server,
// token or playlist names are left out. Nothing is sent until the owner
// presses Send.
// ============================================================
header('Cache-Control: no-store');
$skipJSsettings = true;
require_once __DIR__ . '/showpilot_common.php';
require_once __DIR__ . '/version.php';

const SP_SUPPORT_URL = 'https://logs.showpilot.dev/api/support';
const SP_SUPPORT_LOG_LINES = 1500;
const SP_SUPPORT_MAX_CHARS = 1900000;

function sp_support_json($code, $payload) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit;
}

// The last $n lines of a file, without reading all of a big one.
function sp_support_tail($path, $n) {
    if (!is_readable($path)) return '(no plugin log yet)';
    $size = @filesize($path);
    $fh = @fopen($path, 'r');
    if ($fh === false) return '(the plugin log could not be read)';
    $chunk = 1048576;
    if ($size > $chunk) fseek($fh, $size - $chunk);
    $data = (string)stream_get_contents($fh);
    fclose($fh);
    $lines = explode("\n", rtrim($data, "\n"));
    if ($size > $chunk) array_shift($lines); // first line is likely cut
    return implode("\n", array_slice($lines, -$n));
}

function sp_support_scrub($text, array $words) {
    $out = (string)$text;
    $words = array_values(array_unique(array_filter(array_map('trim', $words), function ($w) {
        return is_string($w) && strlen($w) >= 4;
    })));
    usort($words, function ($a, $b) { return strlen($b) - strlen($a); });
    foreach ($words as $w) $out = str_ireplace($w, '[hidden]', $out);
    $patterns = array(
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/' => '[token]',
        '/(Bearer\s+)[A-Za-z0-9._~+\/=-]{8,}/i' => '$1[hidden]',
        '/((?:password|passwd|pass|token|secret|api[_-]?key|apikey|auth|cookie|session|jwt)["\']?\s*[:=]\s*["\']?)[^\s"\'&,;}]{3,}/i' => '$1[hidden]',
        '#\b(https?|wss?)://[^\s/"\'<>?\#]+#i' => '$1://[host]',
        '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/' => '[email]',
        '/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/' => '[ip]',
        '/(?<![\w:])(?:[0-9a-f]{1,4}:){3,7}[0-9a-f]{1,4}(?![\w:])/i' => '[ip]',
        '/(?<![\w:])(?:[0-9a-f]{1,4}:){1,6}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,5})?(?![\w:])/i' => '[ip]',
        '/\b((?:lat|lng|lon|latitude|longitude)["\']?\s*[:=]\s*["\']?)-?\d{1,3}\.\d+/i' => '$1[hidden]',
        '/\b(?=(?:[A-Za-z_-]*\d){5})[A-Za-z0-9_-]{32,}\b/' => '[id]',
    );
    foreach ($patterns as $re => $rep) {
        $r = preg_replace($re, $rep, $out);
        if ($r !== null) $out = $r;
    }
    return $out;
}

function sp_support_first_line($path) {
    $s = @file_get_contents($path);
    return $s === false ? '' : trim(str_replace("\0", '', strtok($s, "\n")));
}

function sp_support_build() {
    global $PLUGIN_VERSION, $settings;
    $config = sp_read_config();
    $serverUrl = sp_server_url($config);
    $serverHost = $serverUrl !== '' ? (string)parse_url($serverUrl, PHP_URL_HOST) : '';
    $fppVersion = '';
    $v = @file_get_contents('http://127.0.0.1/api/fppd/version', false, stream_context_create(array('http' => array('timeout' => 3))));
    if ($v !== false) { $j = json_decode($v, true); if (is_array($j)) $fppVersion = (string)($j['version'] ?? ''); }
    $os = '';
    foreach (@file('/etc/os-release') ?: array() as $l) {
        if (strpos($l, 'PRETTY_NAME=') === 0) $os = trim(substr($l, 12), " \"\n");
    }
    $model = sp_support_first_line('/proc/device-tree/model');
    $listener = trim((string)@shell_exec('pgrep -f showpilot_listener.php 2>/dev/null')) !== '';
    $mode = sp_setting($config, 'connectionMode', 'self');

    $lines = array(
        'ShowPilot FPP plugin support report',
        'Plugin: ' . $PLUGIN_VERSION,
        'FPP: ' . ($fppVersion !== '' ? $fppVersion : 'unknown') . '; OS: ' . ($os !== '' ? $os : 'unknown') . '; board: ' . ($model !== '' ? $model : 'unknown'),
        'PHP: ' . PHP_VERSION,
        'Connection: ' . ($mode === 'hosted' ? 'hosted ShowPilot' : 'self-hosted ShowPilot') . ($serverUrl !== '' ? ' (server address set)' : ' (no server address)')
            . '; show token ' . (sp_get_show_token() !== '' ? 'set' : 'not set'),
        'Plugin on this FPP: ' . (sp_plugin_on($config) ? 'on' : 'off') . '; listener: ' . ($listener ? 'running' : 'not running'),
        'Made: ' . gmdate('Y-m-d\TH:i:s\Z') . '. Log times are this FPP\'s local time.',
        '',
        '== Settings ==',
    );
    ksort($config);
    foreach ($config as $k => $val) {
        if (preg_match('/url|token|secret|pass|key|host|address|playlist|name|email/i', $k)) continue;
        $val = preg_replace('/\s+/', ' ', (string)sp_smart_decode($val));
        if (strlen($val) > 120) $val = substr($val, 0, 120) . '…';
        $lines[] = $k . ': ' . $val;
    }
    $lines[] = '';
    $lines[] = '== Plugin log (last ' . SP_SUPPORT_LOG_LINES . ' lines) ==';
    $lines[] = sp_support_tail(sp_log_file(), SP_SUPPORT_LOG_LINES);
    $lines[] = '';

    $hideWords = array(sp_get_show_token(), $serverUrl, $serverHost, (string)gethostname(),
        sp_setting($config, 'remotePlaylist'), $settings['HostName'] ?? '', $settings['HostDescription'] ?? '');
    $text = sp_support_scrub(implode("\n", $lines), $hideWords);
    if (strlen($text) > SP_SUPPORT_MAX_CHARS) {
        $text = "[…older log lines left out to keep the report small…]\n" . substr($text, -SP_SUPPORT_MAX_CHARS);
    }
    return $text;
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET' && $action === 'preview') {
    header('Content-Type: text/plain; charset=utf-8');
    echo sp_support_build();
    exit;
}

if ($method === 'POST' && $action === 'send') {
    // Only the plugin's own page (it sends this header; a form on another
    // site can't).
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'ShowPilotPlugin') sp_support_json(403, array('error' => 'Missing request header.'));
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) $in = array();
    $message = trim(substr((string)($in['message'] ?? ''), 0, 4000));
    $email = trim(substr((string)($in['email'] ?? ''), 0, 254));
    if ($message === '') sp_support_json(400, array('error' => 'Please describe the problem first.'));

    $payload = json_encode(array(
        'product' => 'showpilot-plugin',
        'version' => $PLUGIN_VERSION,
        'email' => $email,
        'message' => $message,
        'bundle' => sp_support_build(),
    ));
    $ctx = stream_context_create(array('http' => array(
        'method' => 'POST',
        'timeout' => 20,
        'header' => "Content-Type: application/json\r\nUser-Agent: ShowPilot plugin support\r\n",
        'content' => $payload,
        'ignore_errors' => true,
        'follow_location' => 0,
    )));
    $res = @file_get_contents(SP_SUPPORT_URL, false, $ctx);
    $status = 0;
    if (isset($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
        }
    }
    $j = $res === false ? null : json_decode($res, true);
    if ($status >= 200 && $status < 300 && is_array($j) && !empty($j['ok']) && isset($j['ref'])) {
        sp_log('Support report ' . $j['ref'] . ' sent to ShowPilot support', 'support');
        sp_support_json(200, array('ok' => true, 'ref' => (string)$j['ref']));
    }
    $why = is_array($j) && isset($j['error']) ? (string)$j['error'] : ($status ? 'the support inbox answered HTTP ' . $status : 'the support inbox could not be reached');
    sp_log('Sending a support report failed: ' . $why, 'support');
    sp_support_json(502, array('error' => 'Couldn\'t send the report: ' . $why));
}

sp_support_json(400, array('error' => 'Unknown action'));
