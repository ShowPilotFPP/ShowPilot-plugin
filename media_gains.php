<?php
// ============================================================
// ShowPilot — media_gains.php (0.14.36)
// ============================================================
// For the plugin page's Sync Now: the Normalize volume change FPP stored
// for each of the given songs (FPP 10.3+ File Manager → Normalize,
// config/media_gain.json), only where it still applies to the file. Sent to
// ShowPilot with the song list so phones match the speakers. Same lookup as
// the automatic sync (sp_media_gains() in showpilot_sync.php).
//
// Input:  POST body {"names": [<media file names>]} (bare names, no paths),
//         or ?names=<JSON array> for a short list
// Output: {"gains": {"<name>": <dB>, ...}}  (songs without one are left out)
// ============================================================

$skipJSsettings = true;
require_once __DIR__ . '/showpilot_sync.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
$names = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $body = json_decode((string)file_get_contents('php://input', false, null, 0, 1048576), true);
    if (is_array($body) && isset($body['names'])) $names = $body['names'];
}
if ($names === null) $names = json_decode((string)($_GET['names'] ?? '[]'), true);
if (!is_array($names)) $names = array();
$names = array_slice(array_values(array_filter($names, 'is_string')), 0, 2000);
echo json_encode(array('gains' => (object)sp_media_gains($names)));
