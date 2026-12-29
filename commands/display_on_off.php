#!/usr/bin/env php
<?php
// ShowPilot — Show Display On/Off: turns ShowPilot's show display (the TV screen
// page) on or off; the first argument is On or Off. Needs ShowPilot v0.33.291-beta.22+.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_set_display_on($argv[1] ?? '') ? 0 : 1);
