#!/usr/bin/env php
<?php
// ShowPilot — Turn Category On/Off (the category is the first argument, On or Off the second) (0.14.55: one command with an On/Off choice, in place of
// the separate On and Off commands, which stay for now so saved presets keep
// working).
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

$on = sp_on_off($argv[2] ?? '', 'Turn category on/off');
if ($on === null) exit(1);
exit(sp_set_category_enabled($argv[1] ?? '', $on) ? 0 : 1);
