<?php
// ============================================================
// ShowPilot — shared PHP helpers
// ============================================================
// Included by every PHP entry point (config page, proxy, FPP commands, and
// the CLI listener) so config parsing, secret storage, logging, and the
// ShowPilot HTTP client exist in exactly one place.
//
// Callers set `$skipJSsettings = true;` before including this file when they
// don't want FPP's config.php to emit its JS settings block.
// ============================================================

include_once "/opt/fpp/www/config.php";
include_once "/opt/fpp/www/common.php";

// Settings-file key: config/plugin.showpilot. Fixed forever — every existing
// install's saved settings live under this name, independent of repoName.
const SP_SETTINGS_KEY = 'showpilot';

// The on-disk install directory, which FPP names after pluginInfo.json's
// repoName. Drives the log file name and the plugindata directory, both of
// which FPP's guidelines key on repoName.
define('SP_REPO_NAME', basename(__DIR__));

// ------------------------------------------------------------
// Logging — one file, <logdir>/plugin-<repoName>.log, rotated by FPP.
// ------------------------------------------------------------

function sp_log_file() {
    global $settings;
    return $settings['logDirectory'] . '/plugin-' . SP_REPO_NAME . '.log';
}

function sp_log($message, $tag = '') {
    $prefix = '[' . date('Y-m-d H:i:s') . '] ' . ($tag !== '' ? "[$tag] " : '');
    @file_put_contents(sp_log_file(), $prefix . $message . "\n", FILE_APPEND | LOCK_EX);
}

// ------------------------------------------------------------
// Plugin config (config/plugin.showpilot) — non-sensitive settings only.
// ------------------------------------------------------------

// Values reach the config file through several writers: FPP's settings API
// and WriteSettingToFile() store them URL-encoded, the Developer raw editor
// stores them plain. Only decode when a %XX escape is present so plain values
// containing '+' aren't turned into spaces.
function sp_smart_decode($value) {
    if ($value === null || $value === '') return $value;
    return preg_match('/%[0-9a-fA-F]{2}/', $value) ? urldecode($value) : $value;
}

function sp_config_file() {
    global $settings;
    return $settings['configDirectory'] . '/plugin.' . SP_SETTINGS_KEY;
}

function sp_read_config() {
    $s = @parse_ini_file(sp_config_file());
    return is_array($s) ? $s : array();
}

function sp_setting(array $config, $key, $default = '') {
    if (!isset($config[$key]) || $config[$key] === '') return $default;
    return sp_smart_decode($config[$key]);
}

// FPP's own WriteSettingToFile() handles locking and quoting for writes; it
// has no delete, so removing a key (used to move the token out of config/)
// is done here under the same flock.
function sp_remove_config_key($key) {
    $path = sp_config_file();
    $fd = @fopen($path, 'c+');
    if ($fd === false) return false;
    flock($fd, LOCK_EX);
    $lines = array();
    while (($line = fgets($fd)) !== false) $lines[] = rtrim($line, "\r\n");
    $pattern = '/^\s*' . preg_quote($key, '/') . '\s*=/';
    $kept = array_filter($lines, function ($l) use ($pattern) {
        return !preg_match($pattern, $l);
    });
    $ok = true;
    if (count($kept) !== count($lines)) {
        $ok = ftruncate($fd, 0) && rewind($fd)
            && fwrite($fd, rtrim(implode("\n", $kept)) . "\n") !== false;
    }
    flock($fd, LOCK_UN);
    fclose($fd);
    return $ok;
}

// ------------------------------------------------------------
// Private data — <mediadir>/plugindata/<repoName>/, mode 0700/0600.
// Holds the show token and the cooldown state. FPP's crash-report bundle and
// JSON backup both copy config/ but never plugindata/ (guideline §14.11).
// ------------------------------------------------------------

// Install scripts and the fppd-launched listener run as root; the web UI runs
// as fpp. Anything root creates here has to be handed back to fpp or the UI
// can no longer read it.
function sp_fix_owner($path) {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        @chown($path, 'fpp');
        @chgrp($path, 'fpp');
    }
}

function sp_data_dir() {
    global $settings;
    $parent = $settings['mediaDirectory'] . '/plugindata';
    if (!is_dir($parent)) {
        @mkdir($parent, 0775);
        sp_fix_owner($parent);
    }
    $dir = $parent . '/' . SP_REPO_NAME;
    if (!is_dir($dir)) {
        @mkdir($dir, 0700);
        sp_fix_owner($dir);
    }
    return $dir;
}

// Write a file only its owner can read, atomically.
function sp_write_private_file($path, $content) {
    $tmp = $path . '.tmp';
    $oldUmask = umask(0077);
    $ok = @file_put_contents($tmp, $content, LOCK_EX) !== false && @rename($tmp, $path);
    umask($oldUmask);
    if (!$ok) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0600);
    sp_fix_owner($path);
    return true;
}

function sp_token_file() {
    return sp_data_dir() . '/showToken';
}

// Returns the show token, moving it out of config/ if an older version (or
// FPP's generic settings API) left it there.
function sp_get_show_token() {
    $legacy = sp_setting(sp_read_config(), 'showToken');
    if ($legacy !== '' && sp_set_show_token($legacy)) {
        sp_remove_config_key('showToken');
    }
    $file = sp_token_file();
    return is_readable($file) ? trim((string)@file_get_contents($file)) : '';
}

function sp_set_show_token($token) {
    return sp_write_private_file(sp_token_file(), trim((string)$token));
}

// ------------------------------------------------------------
// ShowPilot server client
// ------------------------------------------------------------

// Only plain http(s) origins with no embedded credentials. This value is
// concatenated straight into file_get_contents(), so anything else (file://,
// php://, user:pass@) must never get that far.
function sp_is_valid_server_url($url) {
    $p = @parse_url($url);
    return is_array($p)
        && isset($p['scheme'], $p['host'])
        && in_array(strtolower($p['scheme']), array('http', 'https'), true)
        && !isset($p['user']) && !isset($p['pass'])
        && !isset($p['query']) && !isset($p['fragment']);
}

function sp_server_url($config = null) {
    $url = rtrim(sp_setting($config ?? sp_read_config(), 'serverUrl'), '/');
    return sp_is_valid_server_url($url) ? $url : '';
}

// Server tab → "ShowPilot on this FPP" (0.14.34). Off on a backup FPP: it
// stays installed and set up but doesn't talk to ShowPilot (no listener, no
// audio daemon, FPP commands not sent). Missing = on.
function sp_plugin_on($config = null) {
    return sp_setting($config ?? sp_read_config(), 'pluginEnabled', 'true') !== 'false';
}

// FPP commands check this first, so a playlist running on a turned-off FPP
// doesn't change the live show's mode, queue, page or categories.
function sp_command_allowed($what) {
    if (sp_plugin_on()) return true;
    sp_log("$what not sent — ShowPilot is turned off on this FPP (Server tab)", 'command');
    return false;
}

// Returns array('status' => int, 'body' => string|null), or null when the
// server URL or token isn't configured.
function sp_http($serverUrl, $token, $method, $path, $body = null, $contentType = 'application/json', $timeout = 10) {
    if ($serverUrl === '' || $token === '') return null;

    $headers = array('Authorization: Bearer ' . $token, 'Accept: application/json');
    if ($body !== null) $headers[] = 'Content-Type: ' . $contentType;

    $options = array('http' => array(
        'method'          => $method,
        'timeout'         => $timeout,
        'header'          => implode("\r\n", $headers),
        'ignore_errors'   => true,
        // PHP re-sends custom headers — our bearer token — to wherever a
        // redirect points. Never follow one; the operator should enter the
        // server's final URL instead.
        'follow_location' => 0,
    ));
    if ($body !== null) $options['http']['content'] = $body;

    $result = @file_get_contents($serverUrl . $path, false, stream_context_create($options));

    $status = 0;
    if (isset($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
        }
    }
    return array('status' => $status, 'body' => $result === false ? null : $result);
}

// Used by the viewer-mode FPP commands.
function sp_set_viewer_mode($mode, $keepOff = false) {
    if (!sp_command_allowed("Viewer mode $mode")) return false;
    $body = array('mode' => $mode);
    if ($keepOff) $body['keepOff'] = true;
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/viewer-mode',
        json_encode($body));
    if ($r === null) {
        sp_log("Viewer mode $mode not sent — ShowPilot Server URL or Show Token not configured", 'command');
        return false;
    }
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    $hint = (!$ok && $mode === 'LISTEN' && $r['status'] === 400) ? ' — Listen Only needs ShowPilot v0.33.249 or newer' : '';
    $ready = false;
    if ($ok && $keepOff) {
        $data = json_decode((string)$r['body'], true);
        $ready = is_array($data) && isset($data['ready']);
    }
    sp_log("Viewer mode $mode: " . ($ok ? ($ready ? 'ready for when viewer control is turned on (it stays off for now)' : 'OK') : 'failed (HTTP ' . $r['status'] . ')' . $hint), 'command');
    return $ok;
}

// Used by the Clear Queue FPP command (needs ShowPilot v0.33.249+): empties
// ShowPilot's request queue, like Clear Queue on its Queue page.
function sp_clear_queue() {
    if (!sp_command_allowed('Clear queue')) return false;
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/queue/clear', '{}');
    if ($r === null) {
        sp_log('Clear queue not sent — ShowPilot Server URL or Show Token not configured', 'command');
        return false;
    }
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    if ($ok) {
        $data = json_decode((string)$r['body'], true);
        $n = (is_array($data) && isset($data['cleared'])) ? (int)$data['cleared'] : null;
        sp_log('Clear queue: OK' . ($n === null ? '' : " ($n request" . ($n === 1 ? '' : 's') . ' removed)'), 'command');
    } elseif ($r['status'] === 404) {
        sp_log('Clear queue: failed (HTTP 404) — the ShowPilot server may be older than v0.33.249', 'command');
    } else {
        sp_log('Clear queue: failed (HTTP ' . $r['status'] . ')', 'command');
    }
    return $ok;
}

// Used by the Clear Cooldowns FPP command (needs ShowPilot
// v0.33.287-master.6+ or ShowPilot-Lite v0.5.146+): every song can be
// picked again right away, like Clear all under Cooling down on ShowPilot's
// Queue page. Each song cools down again the next time it plays.
function sp_clear_cooldowns() {
    if (!sp_command_allowed('Clear cooldowns')) return false;
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/cooldowns/clear', '{}');
    if ($r === null) {
        sp_log('Clear cooldowns not sent — ShowPilot Server URL or Show Token not configured', 'command');
        return false;
    }
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    if ($ok) {
        $data = json_decode((string)$r['body'], true);
        $n = (is_array($data) && isset($data['cleared'])) ? (int)$data['cleared'] : null;
        sp_log('Clear cooldowns: OK' . ($n === null ? '' : " ($n song" . ($n === 1 ? ' was' : 's were') . ' cooling down)'), 'command');
    } elseif ($r['status'] === 404) {
        sp_log('Clear cooldowns: failed (HTTP 404) — the ShowPilot server may be older than v0.33.287-master.6 (Lite v0.5.146)', 'command');
    } else {
        sp_log('Clear cooldowns: failed (HTTP ' . $r['status'] . ')', 'command');
    }
    return $ok;
}

// Play a song next / now through ShowPilot (needs ShowPilot v0.33.288-beta.9+).
// $kind 'song' = the song named; 'category' = a random song from that
// ShowPilot category. ShowPilot sends it back the same way as a PSA from its
// PSAs page (plugin 0.14.37+), so votes and requests wait and play after it.
function sp_play_song($kind, $name, $when) {
    $name = trim((string)$name);
    $when = ($when === 'now') ? 'now' : 'next';
    $what = ($kind === 'category' ? "Play a random song from '$name'" : "Play '$name'") . ($when === 'now' ? ' now' : ' next');
    if (!sp_command_allowed($what)) return false;
    if ($name === '') {
        sp_log("$what: no " . ($kind === 'category' ? 'category' : 'song') . " given - set it in the command's field", 'command');
        return false;
    }
    $body = array('when' => $when);
    if ($kind === 'category') $body['category'] = $name; else $body['song'] = $name;
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/play-song', json_encode($body));
    if ($r === null) {
        sp_log("$what not sent - ShowPilot Server URL or Show Token not configured", 'command');
        return false;
    }
    $data = json_decode((string)$r['body'], true);
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    if ($ok) {
        $title = (is_array($data) && isset($data['title']) && is_string($data['title'])) ? $data['title'] : $name;
        sp_log("$what: OK ('$title')", 'command');
    } elseif (is_array($data) && isset($data['error']) && is_string($data['error'])) {
        sp_log("$what: " . substr($data['error'], 0, 200), 'command');
    } elseif ($r['status'] === 404) {
        sp_log("$what: failed (HTTP 404) - the ShowPilot server may be older than v0.33.288-beta.9", 'command');
    } else {
        sp_log("$what: failed (HTTP " . $r['status'] . ')', 'command');
    }
    return $ok;
}

// Used by the Enable/Disable Category FPP commands (needs ShowPilot
// v0.33.249+). The name is matched without regard to case.
// Make a ShowPilot viewer page (template) live by name (ShowPilot v0.33.249+).
function sp_set_viewer_page($name) {
    $name = trim((string)$name);
    $what = "Set viewer page '$name'";
    if (!sp_command_allowed($what)) return false;
    if ($name === '') {
        sp_log("Set viewer page: no page name given — pick one in the command's Viewer page field", 'command');
        return false;
    }
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/viewer-page',
        json_encode($screen !== '' ? array('name' => $name, 'screen' => $screen) : array('name' => $name)));
    if ($r === null) {
        sp_log("$what not sent — ShowPilot Server URL or Show Token not configured", 'command');
        return false;
    }
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    if ($ok) {
        sp_log("$what: OK", 'command');
    } elseif ($r['status'] === 404) {
        $data = json_decode((string)$r['body'], true);
        if (is_array($data) && isset($data['pages']) && is_array($data['pages'])) {
            sp_log("$what: no such viewer page on the ShowPilot server (pages: " . implode(', ', $data['pages']) . ')', 'command');
        } else {
            sp_log("$what: failed (HTTP 404) — the ShowPilot server may be older than v0.33.249", 'command');
        }
    } else {
        sp_log("$what: failed (HTTP " . $r['status'] . ')', 'command');
    }
    return $ok;
}

// Show display layout by command (plugin 0.14.47+, ShowPilot v0.33.290-beta.25+).
function sp_set_display_layout($name, $screen = '') {
    $name = trim((string)$name);
    $screen = trim((string)$screen);
    $what = "Set show display layout '$name'" . ($screen !== '' ? " on '$screen'" : '');
    if (!sp_command_allowed($what)) return false;
    if ($name === '') {
        sp_log("Set show display layout: no layout name given — pick one in the command's Show display layout field", 'command');
        return false;
    }
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/display-layout',
        json_encode($screen !== '' ? array('name' => $name, 'screen' => $screen) : array('name' => $name)));
    if ($r === null) {
        sp_log("$what not sent — ShowPilot Server URL or Show Token not configured", 'command');
        return false;
    }
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    if ($ok) {
        sp_log("$what: OK", 'command');
    } elseif ($r['status'] === 404) {
        $data = json_decode((string)$r['body'], true);
        if (is_array($data) && isset($data['screens']) && is_array($data['screens'])) {
            sp_log("$what: no such screen on the ShowPilot server (screens: " . implode(', ', $data['screens']) . ')', 'command');
        } elseif (is_array($data) && isset($data['layouts']) && is_array($data['layouts'])) {
            sp_log("$what: no such layout on the ShowPilot server (layouts: " . implode(', ', $data['layouts']) . ')', 'command');
        } else {
            sp_log("$what: failed (HTTP 404) — the ShowPilot server may be older than v0.33.290-beta.25", 'command');
        }
    } else {
        sp_log("$what: failed (HTTP " . $r['status'] . ')', 'command');
    }
    return $ok;
}

// "On" / "Off" from a combined Turn … On/Off command (0.14.55): true, false,
// or null (logged) for anything else.
function sp_on_off($state, $what) {
    $v = strtolower(trim((string)$state));
    if (in_array($v, array('on', 'true', '1', 'yes', 'enable', 'enabled'), true)) return true;
    if (in_array($v, array('off', 'false', '0', 'no', 'disable', 'disabled'), true)) return false;
    sp_log("$what: pick On or Off in the command's field (got '" . $state . "')", 'command');
    return null;
}

// Show display on/off, and when its show counts as on (ShowPilot
// v0.33.291-beta.22+, POST /api/plugin/display-state).
function sp_set_display_state($fields, $what) {
    if (!sp_command_allowed($what)) return false;
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/display-state', json_encode($fields));
    if ($r === null) {
        sp_log("$what not sent — ShowPilot Server URL or Show Token not configured", 'command');
        return false;
    }
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    if ($ok) sp_log("$what: OK", 'command');
    elseif ($r['status'] === 404) sp_log("$what: failed (HTTP 404) — the ShowPilot server may be older than v0.33.291-beta.22", 'command');
    else {
        $data = json_decode((string)$r['body'], true);
        sp_log("$what: failed (HTTP " . $r['status'] . ')' . (is_array($data) && isset($data['error']) && is_string($data['error']) ? ' — ' . $data['error'] : ''), 'command');
    }
    return $ok;
}
function sp_set_display_on($state) {
    $v = strtolower(trim((string)$state));
    if (!in_array($v, array('on', 'off'), true)) {
        sp_log("Show display on/off: pick On or Off in the command's field (got '" . $state . "')", 'command');
        return false;
    }
    return sp_set_display_state(array('enabled' => $v), 'Show display ' . $v);
}
function sp_set_display_mode($mode) {
    $mode = trim((string)$mode);
    if ($mode === '') {
        sp_log("Set show display mode: pick one in the command's field", 'command');
        return false;
    }
    return sp_set_display_state(array('onWhen' => $mode), "Set show display mode '$mode'");
}

function sp_set_category_enabled($name, $enabled) {
    $name = trim((string)$name);
    $what = ($enabled ? 'Enable' : 'Disable') . " category '$name'";
    if (!sp_command_allowed($what)) return false;
    if ($name === '') {
        sp_log("$what: no category name given — set it in the command's Category field", 'command');
        return false;
    }
    $r = sp_http(sp_server_url(), sp_get_show_token(), 'POST', '/api/plugin/category',
        json_encode(array('name' => $name, 'enabled' => (bool)$enabled)));
    if ($r === null) {
        sp_log("$what not sent — ShowPilot Server URL or Show Token not configured", 'command');
        return false;
    }
    $ok = $r['status'] >= 200 && $r['status'] < 300;
    if ($ok) {
        sp_log("$what: OK", 'command');
    } elseif ($r['status'] === 404) {
        $data = json_decode((string)$r['body'], true);
        if (is_array($data) && isset($data['categories']) && is_array($data['categories'])) {
            $known = $data['categories'];
            sp_log("$what: no such category on the ShowPilot server"
                . (count($known) ? ' (categories: ' . implode(', ', $known) . ')' : ' (it has no categories yet)'), 'command');
        } else {
            sp_log("$what: failed (HTTP 404) — the ShowPilot server may be older than v0.33.249", 'command');
        }
    } else {
        sp_log("$what: failed (HTTP " . $r['status'] . ')', 'command');
    }
    return $ok;
}

// ------------------------------------------------------------
// FPP playlists
// ------------------------------------------------------------

// Playlist names arrive from the plugin config, FPP status, a local state
// file, and the ShowPilot server's cooldown patches. None of them may name a
// path outside FPP's playlist directory.
function sp_playlist_path($name) {
    global $settings;
    if (!is_string($name) || $name === '' || strlen($name) > 255) return null;
    if (strpbrk($name, "/\\\0") !== false || $name === '.' || $name === '..') return null;
    return $settings['playlistDirectory'] . '/' . $name . '.json';
}

function sp_read_playlist($name) {
    $path = sp_playlist_path($name);
    if ($path === null || !is_readable($path)) return null;
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function sp_write_playlist($name, array $data) {
    $path = sp_playlist_path($name);
    if ($path === null) return false;
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX) === false) return false;
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    sp_fix_owner($path);
    return true;
}
