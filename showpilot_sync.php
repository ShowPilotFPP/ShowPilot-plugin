<?php
// ShowPilot — playlist sync without the browser (0.14.35).
//
// The same sync as the plugin page's Sync Now (showpilot_ui.html,
// syncPlaylist() + syncAudioCache()), for the automatic sync: run by
// scripts/auto_sync.php, a background job the listener starts when the
// Remote Playlist changes. Keep the two in step: what Sync Now sends, this
// sends. The browser version stays: it shows progress and runs on demand.
//
// Never run inside the listener's loop: reading tags and uploading audio can
// take a minute, and the loop fetches vote winners / requests in the last
// seconds of each song.

require_once __DIR__ . '/showpilot_common.php';

// Automatic-sync record: which playlist content was last synced.
function sp_autosync_state_file() { return sp_data_dir() . '/autosync-state.json'; }
// Last automatic sync result, shown on the Playlist tab.
function sp_autosync_status_file() { return sp_data_dir() . '/autosync-status.json'; }

function sp_autosync_read($file) {
    $j = json_decode((string)@file_get_contents($file), true);
    return is_array($j) ? $j : null;
}

function sp_autosync_write($file, array $data) {
    sp_write_private_file($file, json_encode($data));
}

// Same as showpilot_ui.html prettifyName().
function sp_sync_pretty($name) {
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[_\-]+/', ' ', (string)$name)));
}

// Same as showpilot_ui.html parseAlbumArtFromComment().
function sp_sync_art_from_comment($comment) {
    $c = trim((string)$comment);
    if ($c === '') return '';
    if (substr($c, -1) === ',') $c = trim(substr($c, 0, -1));
    if (strlen($c) >= 2 && $c[0] === '"' && substr($c, -1) === '"') $c = trim(substr($c, 1, -1));
    if (!preg_match('#^https?://#i', $c)) return '';
    if (!preg_match('/\.(jpe?g|png|webp|gif)(\?.*)?$/i', $c)) return '';
    return $c;
}

// Name without its extension, like the page's replace(/\.[^.]+$/, '').
function sp_sync_stem($file) {
    return preg_replace('/\.[^.]+$/', '', (string)$file);
}

// The media's tags from FPP's own API (ffprobe), as the page reads them.
function sp_sync_media_tags($mediaName) {
    $ctx = stream_context_create(array('http' => array('timeout' => 15, 'ignore_errors' => true)));
    $body = @file_get_contents('http://127.0.0.1/api/media/' . rawurlencode($mediaName) . '/meta', false, $ctx);
    if ($body === false) return null;
    $meta = json_decode($body, true);
    if (!is_array($meta) || !isset($meta['format']['tags']) || !is_array($meta['format']['tags'])) return array();
    return $meta['format']['tags'];
}

function sp_sync_tag(array $tags, $key) {
    foreach (array($key, strtoupper($key)) as $k) {
        if (isset($tags[$k]) && trim((string)$tags[$k]) !== '') return trim((string)$tags[$k]);
    }
    return '';
}

// What Sync Now sends for a playlist: array('sequences', 'audioOnly') or
// array('error' => ...).
function sp_sync_build($playlistName, $readTags) {
    $pl = sp_read_playlist($playlistName);
    if ($pl === null) return array('error' => "could not read playlist '$playlistName'");
    $items = (isset($pl['mainPlaylist']) && is_array($pl['mainPlaylist'])) ? $pl['mainPlaylist'] : array();
    if (!count($items)) return array('error' => 'playlist is empty');

    $sequences = array();
    $forTags = array();
    $playlistIndex = 1;
    foreach ($items as $item) {
        $type = isset($item['type']) ? $item['type'] : '';
        $fileName = ''; $mediaName = '';
        if ($type === 'both') {
            $fileName = (string)($item['sequenceName'] ?? '');
            $mediaName = (string)($item['mediaName'] ?? '');
        } elseif ($type === 'sequence') {
            $fileName = (string)($item['sequenceName'] ?? '');
        } elseif ($type === 'media') {
            $fileName = (string)($item['mediaName'] ?? '');
            $mediaName = $fileName;
        }
        // Every item has a position in FPP's playlist, playable or not.
        if ($fileName === '') { $playlistIndex++; continue; }
        $name = sp_sync_stem($fileName);
        $sequences[] = array(
            'name'            => $name,
            'displayName'     => sp_sync_pretty($name),
            'mediaName'       => $mediaName !== '' ? $mediaName : null,
            'durationSeconds' => !empty($item['duration']) ? (int)round((float)$item['duration']) : null,
            'playlistIndex'   => $playlistIndex,
        );
        if ($mediaName !== '') $forTags[] = array(count($sequences) - 1, $mediaName);
        $playlistIndex++;
    }
    if (!count($sequences)) return array('error' => 'no playable sequences in playlist');

    if ($readTags) {
        foreach ($forTags as $t) {
            list($i, $mediaName) = $t;
            $tags = sp_sync_media_tags($mediaName);
            if (!$tags) continue;   // per-file failure doesn't stop the sync
            $title = sp_sync_tag($tags, 'title');
            $artist = sp_sync_tag($tags, 'artist');
            if ($title !== '') $sequences[$i]['displayName'] = $title;
            if ($artist !== '') $sequences[$i]['artist'] = $artist;
            $cover = sp_sync_art_from_comment(sp_sync_tag($tags, 'comment'));
            if ($cover !== '') $sequences[$i]['imageUrl'] = $cover;
        }
    }

    // Lead-in / lead-out songs: audio for phones only (see syncPlaylist()).
    $mainNames = array();
    foreach ($sequences as $s) $mainNames[$s['name']] = true;
    $audioOnly = array();
    $seen = array();
    $leads = array_merge(
        (isset($pl['leadIn']) && is_array($pl['leadIn'])) ? $pl['leadIn'] : array(),
        (isset($pl['leadOut']) && is_array($pl['leadOut'])) ? $pl['leadOut'] : array());
    foreach ($leads as $item) {
        if (!is_array($item)) continue;
        $type = $item['type'] ?? '';
        $mediaName = (string)($item['mediaName'] ?? '');
        if (($type !== 'both' && $type !== 'media') || $mediaName === '') continue;
        $file = $type === 'both' ? ((string)($item['sequenceName'] ?? '') ?: $mediaName) : $mediaName;
        $name = sp_sync_stem($file);
        if ($name === '' || isset($mainNames[$name]) || isset($seen[$name])) continue;
        $seen[$name] = true;
        $audioOnly[] = array(
            'name'            => $name,
            'displayName'     => sp_sync_pretty($name),
            'mediaName'       => $mediaName,
            'durationSeconds' => !empty($item['duration']) ? (int)round((float)$item['duration']) : null,
        );
    }
    return array('sequences' => $sequences, 'audioOnly' => $audioOnly);
}

function sp_sync_music_dir() {
    global $settings, $musicDirectory;
    if (!empty($musicDirectory)) return $musicDirectory;
    if (!empty($settings['musicDirectory'])) return $settings['musicDirectory'];
    return $settings['mediaDirectory'] . '/music';
}

function sp_sync_video_dir() {
    global $settings, $videoDirectory;
    if (!empty($videoDirectory)) return $videoDirectory;
    if (!empty($settings['videoDirectory'])) return $settings['videoDirectory'];
    return $settings['mediaDirectory'] . '/videos';
}

// ---- Normalize gains (0.14.36) -------------------------------------------
// FPP 10.3+ File Manager → Normalize stores a volume change per song in
// <config>/media_gain.json instead of rewriting the file:
//   { "<name in the music dir>" or "videos/<name in the videos dir>":
//     { "gainDb": -3.2, "size": 1234, ... } }
// fppd applies it while the song plays and ignores an entry whose size no
// longer matches the file (the song was replaced). Sync sends the same
// change as `audioGainDb` so ShowPilot applies it on phones too
// (ShowPilot v0.33.286-master.1+; older servers ignore the field).
function sp_media_gain_file() {
    global $settings;
    return $settings['configDirectory'] . '/media_gain.json';
}

// The gain for each media name, resolved like fppd and extract_audio.php:
// the music folder first, then videos. Only entries that still apply
// (file present, same size). Returns array(name => dB).
function sp_media_gains(array $mediaNames) {
    $out = array();
    $f = sp_media_gain_file();
    if (!is_readable($f)) return $out;
    $all = json_decode((string)@file_get_contents($f), true);
    if (!is_array($all) || !count($all)) return $out;
    $dirs = array(array(sp_sync_music_dir(), ''), array(sp_sync_video_dir(), 'videos/'));
    foreach ($mediaNames as $name) {
        $name = (string)$name;
        if ($name === '' || isset($out[$name]) || $name !== basename($name) || $name[0] === '.') continue;
        foreach ($dirs as $d) {
            $path = $d[0] . '/' . $name;
            if (!is_file($path)) continue;           // not in this folder: try the next
            $e = $all[$d[1] . $name] ?? null;         // the file fppd plays: its entry or none
            clearstatcache(true, $path);
            if (is_array($e) && isset($e['gainDb'], $e['size']) && is_numeric($e['gainDb']) && is_numeric($e['size'])
                && @filesize($path) === (int)$e['size']) {
                $db = max(-30.0, min(20.0, (float)$e['gainDb']));
                if (abs($db) >= 0.05) $out[$name] = round($db, 2);
            }
            break;
        }
    }
    return $out;
}

// Add audioGainDb to each item that has one.
function sp_sync_add_gains(array $list) {
    $names = array();
    foreach ($list as $s) if (!empty($s['mediaName'])) $names[] = $s['mediaName'];
    $g = sp_media_gains($names);
    foreach ($list as $i => $s) {
        if (!empty($s['mediaName']) && isset($g[$s['mediaName']])) $list[$i]['audioGainDb'] = $g[$s['mediaName']];
    }
    return $list;
}

// A video's audio as an mp3 in a temp file (same ffmpeg options as
// extract_audio.php, so the hash matches what Sync Now uploads).
function sp_sync_extract_audio($mediaName, &$err) {
    $src = null;
    foreach (array(sp_sync_music_dir(), sp_sync_video_dir()) as $dir) {
        if (is_file("$dir/$mediaName") && is_readable("$dir/$mediaName")) { $src = "$dir/$mediaName"; break; }
    }
    if ($src === null) { $err = 'missing'; return null; }
    $ffmpeg = null;
    foreach (array('/usr/bin/ffmpeg', '/opt/fpp/external/bin/ffmpeg', '/usr/local/bin/ffmpeg') as $c) {
        if (is_executable($c)) { $ffmpeg = $c; break; }
    }
    if ($ffmpeg === null) { $err = 'ffmpeg not found'; return null; }
    $tmp = tempnam(sys_get_temp_dir(), 'sp-autosync-');
    $out = array(); $code = 0;
    exec(sprintf('%s -y -hide_banner -loglevel error -i %s -vn -ar 44100 -ac 2 -b:a 192k -map_metadata -1 -f mp3 %s 2>&1',
        escapeshellarg($ffmpeg), escapeshellarg($src), escapeshellarg($tmp)), $out, $code);
    clearstatcache(true, $tmp);
    if ($code !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        $err = "ffmpeg exit $code";
        return null;
    }
    return $tmp;
}

// Same as syncAudioCache(): upload new audio, link audio ShowPilot already
// has. Returns a short summary like the page's.
function sp_sync_audio(array $list, $serverUrl, $token) {
    $withAudio = array_values(array_filter($list, function ($s) { return !empty($s['mediaName']); }));
    if (!count($withAudio)) return 'no audio files to sync';

    $r = sp_http($serverUrl, $token, 'GET', '/api/plugin/audio-cache/manifest', null, 'application/json', 30);
    if ($r === null || $r['status'] < 200 || $r['status'] >= 300) {
        return 'audio sync failed: manifest fetch failed (' . ($r === null ? 'not configured' : $r['status']) . ')';
    }
    $manifest = json_decode((string)$r['body'], true);
    if (is_array($manifest) && array_key_exists('audioEnabled', $manifest) && $manifest['audioEnabled'] === false) {
        return 'audio disabled on server (skipped)';
    }
    $have = array();
    foreach ((is_array($manifest) && isset($manifest['haveHashes']) && is_array($manifest['haveHashes'])) ? $manifest['haveHashes'] : array() as $h) {
        $have[(string)$h] = true;
    }

    $mime = array('mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac',
        'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'flac' => 'audio/flac');
    $videoExt = array('mp4', 'm4v', 'mov', 'mkv', 'avi', 'webm', 'wmv', 'flv');
    $uploaded = 0; $linked = 0; $cached = 0; $missing = array(); $failed = array();

    foreach ($withAudio as $seq) {
        $mediaName = (string)$seq['mediaName'];
        $ext = strtolower(pathinfo($mediaName, PATHINFO_EXTENSION));
        $tmp = null;
        if (in_array($ext, $videoExt, true)) {
            $err = '';
            $tmp = sp_sync_extract_audio($mediaName, $err);
            if ($tmp === null) {
                if ($err === 'missing') $missing[] = $mediaName; else $failed[] = "$mediaName (extract: $err)";
                continue;
            }
            $path = $tmp;
            $type = 'audio/mpeg';
        } else {
            // Same place Sync Now reads from (FPP's /api/file/Music/<name>).
            $path = sp_sync_music_dir() . '/' . $mediaName;
            if ($mediaName !== basename($mediaName) || !is_file($path) || !is_readable($path)) { $missing[] = $mediaName; continue; }
            $type = $mime[$ext] ?? 'audio/mpeg';
        }

        $hash = hash_file('sha256', $path);
        if ($hash === false) { $failed[] = "$mediaName (could not read)"; if ($tmp) @unlink($tmp); continue; }

        if (isset($have[$hash])) {
            $lr = sp_http($serverUrl, $token, 'POST', '/api/plugin/audio-cache/link',
                json_encode(array('mediaName' => $mediaName, 'hash' => $hash)), 'application/json', 30);
            if ($lr !== null && $lr['status'] >= 200 && $lr['status'] < 300) $linked++; else $cached++;
            if ($tmp) @unlink($tmp);
            continue;
        }

        $bytes = @file_get_contents($path);
        if ($tmp) @unlink($tmp);
        if ($bytes === false) { $failed[] = "$mediaName (could not read)"; continue; }
        $ur = sp_http($serverUrl, $token, 'POST',
            '/api/plugin/audio-cache/upload?hash=' . rawurlencode($hash) . '&mediaName=' . rawurlencode($mediaName),
            $bytes, $type, 120);
        unset($bytes);
        if ($ur !== null && $ur['status'] >= 200 && $ur['status'] < 300) {
            $uploaded++;
            $have[$hash] = true;
        } else {
            $failed[] = $mediaName . ' (upload ' . ($ur === null ? 'not configured' : $ur['status']) . ')';
        }
    }

    $parts = array();
    if ($uploaded) $parts[] = "uploaded $uploaded";
    if ($linked) $parts[] = "linked $linked";
    if ($cached) $parts[] = "$cached already cached";
    $out = count($parts) ? 'audio: ' . implode(', ', $parts) : 'audio: no changes';
    if (count($missing)) $out .= '; ' . count($missing) . ' missing from FPP (' . implode(', ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? ', …' : '') . ')';
    if (count($failed)) $out .= '; ' . count($failed) . ' failed (' . implode(', ', array_slice($failed, 0, 3)) . (count($failed) > 3 ? ', …' : '') . ')';
    return $out;
}

// The whole Sync Now, with the page's two checkboxes as saved.
// Returns array('ok' => bool, 'summary' => string).
function sp_sync_run($playlistName) {
    $cfg = sp_read_config();
    $serverUrl = sp_server_url($cfg);
    $token = sp_get_show_token();
    if ($serverUrl === '' || $token === '') return array('ok' => false, 'summary' => 'ShowPilot Server URL or Show Token not set');

    $readTags = sp_setting($cfg, 'syncReadTags', 'true') !== 'false';
    $syncAudio = sp_setting($cfg, 'syncAudio', 'true') !== 'false';

    $b = sp_sync_build($playlistName, $readTags);
    if (isset($b['error'])) return array('ok' => false, 'summary' => $b['error']);

    $b['sequences'] = sp_sync_add_gains($b['sequences']);
    $b['audioOnly'] = sp_sync_add_gains($b['audioOnly']);
    $payload = array('playlistName' => $playlistName, 'sequences' => $b['sequences']);
    if (count($b['audioOnly'])) $payload['audioOnly'] = $b['audioOnly'];
    $r = sp_http($serverUrl, $token, 'POST', '/api/plugin/sync-sequences', json_encode($payload), 'application/json', 60);
    if ($r === null || $r['status'] < 200 || $r['status'] >= 300) {
        return array('ok' => false, 'summary' => 'server error (' . ($r === null ? 'not configured' : ($r['status'] ?: 'no answer')) . ')');
    }
    $data = json_decode((string)$r['body'], true);
    $synced = (is_array($data) && isset($data['synced'])) ? (int)$data['synced'] : count($b['sequences']);
    $leadTaken = count($b['audioOnly']) > 0 && is_array($data) && isset($data['audioOnly']) && is_numeric($data['audioOnly']);
    $summary = "synced $synced sequences" . ($readTags ? '' : ' (MP3 tags not read)');
    if (is_array($data) && !empty($data['gains'])) $summary .= ', ' . (int)$data['gains'] . ' normalized (phones match)';
    if (count($b['audioOnly'])) {
        $summary .= $leadTaken ? ', ' . count($b['audioOnly']) . ' lead-in/out for phones only'
            : ', lead-in/out songs need ShowPilot v0.33.284-master.9 or newer';
    }
    if ($syncAudio) {
        $summary .= '; ' . sp_sync_audio($leadTaken ? array_merge($b['sequences'], $b['audioOnly']) : $b['sequences'], $serverUrl, $token);
    }
    return array('ok' => true, 'summary' => $summary);
}
