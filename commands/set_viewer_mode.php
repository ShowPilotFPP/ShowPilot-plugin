#!/usr/bin/env php
<?php
// ShowPilot — Set Viewer Mode (0.14.56): one command with a choice of
// Voting, Jukebox, Race, Listen Only or Off, in place of the four Switch to
// … Mode commands, which stay for now so saved presets keep working.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

$modes = array('voting' => 'VOTING', 'jukebox' => 'JUKEBOX', 'race' => 'RACE', 'listen only' => 'LISTEN', 'listen' => 'LISTEN', 'off' => 'OFF');
$pick = strtolower(trim((string)($argv[1] ?? '')));
if (!isset($modes[$pick])) {
    sp_log("Set viewer mode: pick Voting, Jukebox, Race, Listen Only or Off in the command's field (got '" . ($argv[1] ?? '') . "')", 'command');
    exit(1);
}
exit(sp_set_viewer_mode($modes[$pick]) ? 0 : 1);
