<?php
// ShowPilot - song or category names for the "Play Song" / "Play Random From
// Category" commands' dropdowns in FPP's command editor (contentListUrl,
// ?kind=songs|categories). Always answers with a JSON array (empty if
// ShowPilot can't be reached), so the field still takes a typed name. The
// show token stays on FPP.
header('Content-Type: application/json');
header('Cache-Control: no-store');
$skipJSsettings = true;
require_once __DIR__ . '/showpilot_common.php';

$kind = (isset($_GET['kind']) && $_GET['kind'] === 'categories') ? 'categories' : 'songs';
$names = array();
$serverUrl = sp_server_url();
$token = sp_get_show_token();
if ($serverUrl !== '' && $token !== '') {
    $r = sp_http($serverUrl, $token, 'GET', '/api/plugin/play-song/options', null, 'application/json', 5);
    if ($r !== null && $r['status'] >= 200 && $r['status'] < 300) {
        $data = json_decode((string)$r['body'], true);
        if (is_array($data) && isset($data[$kind]) && is_array($data[$kind])) {
            foreach ($data[$kind] as $n) {
                if (is_string($n)) $names[] = $n;
            }
        }
    }
}
echo json_encode($names);
