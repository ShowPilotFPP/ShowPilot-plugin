#!/usr/bin/env php
<?php
// ShowPilot — Turn Show Display Off: turns off ShowPilot's show display (the TV screen page).
// Needs ShowPilot v0.33.291-beta.22+.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_set_display_on('off') ? 0 : 1);
