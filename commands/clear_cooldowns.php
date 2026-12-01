#!/usr/bin/env php
<?php
// ShowPilot — Clear Cooldowns (needs ShowPilot v0.33.287-master.6+ or
// ShowPilot-Lite v0.5.146+). Lets viewers pick every song again right away,
// e.g. at the start of a show night: cooldowns counted in songs otherwise
// carry over from the night before. Each song cools down again the next
// time it plays.
$skipJSsettings = true;
require_once dirname(__DIR__) . '/showpilot_common.php';

exit(sp_clear_cooldowns() ? 0 : 1);
