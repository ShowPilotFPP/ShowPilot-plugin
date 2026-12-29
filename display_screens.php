<?php
// ShowPilot — the list of show display screens, for the "Set Show Display
// Layout" command's Screen dropdown in FPP's command editor (contentListUrl).
// Always answers with a JSON array ("Main screen" when ShowPilot can't be
// reached), so the field still takes a typed name. The show token stays
// on FPP.
header('Content-Type: application/json');
header('Cache-Control: no-store');
$skipJSsettings = true;
require_once __DIR__ . '/showpilot_common.php';

$names = array();
$serverUrl = sp_server_url();
$token = sp_get_show_token();
if ($serverUrl !== '' && $token !== '') {
    $r = sp_http($serverUrl, $token, 'GET', '/api/plugin/display-screens', null, 'application/json', 5);
    if ($r !== null && $r['status'] >= 200 && $r['status'] < 300) {
        $data = json_decode((string)$r['body'], true);
        if (is_array($data) && isset($data['screens']) && is_array($data['screens'])) {
            foreach ($data['screens'] as $l) {
                if (is_string($l)) $names[] = $l;
            }
        }
    }
}
if (!$names) $names[] = 'Main screen';
echo json_encode($names);
