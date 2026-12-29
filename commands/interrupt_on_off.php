#!/usr/bin/env php
<?php
// ShowPilot — Turn Interrupt Schedule On/Off (0.14.55: one command with an On/Off choice, in place of
// the separate On and Off commands, which stay for now so saved presets keep
// working).
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

$on = sp_on_off($argv[1] ?? '', 'Turn interrupt schedule on/off');
if ($on === null) exit(1);
WriteSettingToFile("interruptSchedule", urlencode($on ? "true" : "false"), SP_SETTINGS_KEY);
WriteSettingToFile("listenerRestarting", urlencode("true"), SP_SETTINGS_KEY);
