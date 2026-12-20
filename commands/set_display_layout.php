#!/usr/bin/env php
<?php
// ShowPilot — Set Show Display Layout (what ShowPilot's show display, the TV
// screen page, shows: one of the owner's layouts by name, or "Built-in
// panels"; the name is the command's first argument). Needs ShowPilot
// v0.33.290-beta.25+.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_set_display_layout($argv[1] ?? '') ? 0 : 1);
