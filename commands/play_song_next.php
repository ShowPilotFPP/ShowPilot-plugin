#!/usr/bin/env php
<?php
// ShowPilot - Play Song Next (needs ShowPilot v0.33.288-beta.9+): plays the song named in the command after the current song.
// Works in every viewer mode; votes and requests wait and play after it.
// The song must be in your Remote Playlist.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_play_song('song', $argv[1] ?? '', 'next') ? 0 : 1);
