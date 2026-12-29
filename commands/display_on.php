#!/usr/bin/env php
<?php
// ShowPilot — Turn Show Display On: turns on ShowPilot's show display (the TV screen page).
// Needs ShowPilot v0.33.291-beta.22+.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_set_display_on('on') ? 0 : 1);
