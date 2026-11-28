<?php
// ShowPilot — automatic playlist sync job (0.14.35).
//
// Started in the background by the listener when the Remote Playlist's file
// changed and has been left alone for a while (Playlist tab → "Sync
// automatically when the playlist changes"). Runs the same sync as Sync Now
// (showpilot_sync.php), then records what it synced so the listener doesn't
// start it again for the same playlist contents.
//
//   php auto_sync.php <playlist name> <content hash>
//
// One at a time: a second copy started while one runs exits at once (the
// listener notices the playlist again on its next check if it changed).

$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_sync.php';

$playlist = isset($argv[1]) ? (string)$argv[1] : '';
$hash = isset($argv[2]) ? (string)$argv[2] : '';
if ($playlist === '' || $hash === '') {
    fwrite(STDERR, "usage: auto_sync.php <playlist> <hash>\n");
    exit(2);
}

$lock = @fopen(sp_data_dir() . '/autosync.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    sp_log("Automatic sync: one is already running; skipped", 'autosync');
    exit(0);
}

if (!sp_plugin_on()) {
    sp_log("Automatic sync skipped — ShowPilot is turned off on this FPP", 'autosync');
    exit(0);
}

$t0 = microtime(true);
sp_log("Automatic sync of '$playlist' started (the playlist changed)", 'autosync');
$res = sp_sync_run($playlist);
$secs = round(microtime(true) - $t0, 1);

sp_autosync_write(sp_autosync_status_file(), array(
    'at' => time(), 'playlist' => $playlist, 'ok' => $res['ok'], 'summary' => $res['summary'], 'seconds' => $secs,
));
if ($res['ok']) {
    sp_autosync_write(sp_autosync_state_file(), array('playlist' => $playlist, 'hash' => $hash, 'at' => time()));
    sp_log("Automatic sync of '$playlist' done in {$secs}s: " . $res['summary'], 'autosync');
} else {
    sp_log("Automatic sync of '$playlist' failed: " . $res['summary'] . " (tries again in 5 minutes)", 'autosync');
}

flock($lock, LOCK_UN);
fclose($lock);
exit($res['ok'] ? 0 : 1);
