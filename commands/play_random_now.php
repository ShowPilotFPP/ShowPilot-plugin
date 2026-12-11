#!/usr/bin/env php
<?php
// ShowPilot - Play Random From Category Now (needs ShowPilot v0.33.288-beta.9+): cuts in with a random song from the ShowPilot category named in the command.
// Works in every viewer mode; votes and requests wait and play after it.
// The song must be in your Remote Playlist.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_play_song('category', $argv[1] ?? '', 'now') ? 0 : 1);
