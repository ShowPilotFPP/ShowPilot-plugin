#!/usr/bin/env php
<?php
// ShowPilot — Set Show Display Mode: when the show display counts the show as on
// (While songs play, During show times, Always on, Always off; the first
// argument). Needs ShowPilot v0.33.291-beta.22+.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_set_display_mode($argv[1] ?? '') ? 0 : 1);
