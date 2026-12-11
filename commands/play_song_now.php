#!/usr/bin/env php
<?php
// ShowPilot - Play Song Now (needs ShowPilot v0.33.288-beta.9+): cuts in with the song named in the command; the song it interrupts carries on afterwards.
// Works in every viewer mode; votes and requests wait and play after it.
// The song must be in your Remote Playlist.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_play_song('song', $argv[1] ?? '', 'now') ? 0 : 1);
