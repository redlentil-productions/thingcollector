<?php
/**
 * A stand-in for POST /v1/messages, for tests/photo_test.php (run with php -S).
 * Records the request, then answers like the API would for the paint label in the
 * test: the photo's bytes pick the case (REFUSE, E401, E529, otherwise a reading).
 */
$raw = (string)file_get_contents('php://input');
$body = json_decode($raw, true) ?: [];
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
$port = $_SERVER['SERVER_PORT'];
$photo = base64_decode($body['messages'][0]['content'][0]['source']['data'] ?? '');

header('Content-Type: application/json');
// GET /v1/models: how a saved key is checked. Keys containing "good" work.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (strpos($headers['x-api-key'] ?? '', 'good') === false) {
        http_response_code(401);
        echo '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}';
        return;
    }
    echo '{"data":[{"type":"model","id":"claude-opus-5-5"}],"has_more":true}';
    return;
}
if (strpos($photo, 'E401') !== false) {
    http_response_code(401);
    echo '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}';
    return;
}
if (strpos($photo, 'E529') !== false) {
    http_response_code(529);
    echo '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}';
    return;
}
file_put_contents(sys_get_temp_dir() . "/tc_fake_anthropic_$port.json", json_encode(['headers' => $headers, 'body' => $body]));
if (strpos($photo, 'REFUSE') !== false) {
    echo json_encode(['type' => 'message', 'role' => 'assistant', 'model' => $body['model'] ?? '', 'content' => [], 'stop_reason' => 'refusal',
        'usage' => ['input_tokens' => 1500, 'output_tokens' => 0],
        'stop_details' => ['type' => 'refusal', 'category' => null, 'explanation' => null]]);
    return;
}
$answer = [
    'title' => 'Custom Color Match 2', 'creator' => '', 'year' => '', 'code' => '620126013120',
    'details' => [
        'color_id' => 'CMC26-944557', 'sheen' => 'Eggshell', 'used_in' => '', 'product' => 'Color Sample Eggshell',
        'base' => 'B3203', 'formula' => 'AXL 0 oz 87/384, BL 0 oz 17/384, FL 0 oz 125/384, KXL 0 oz 105/384', 'size' => 'Sample',
        'swatch' => '#ffffff', // not asked for: a color is measured, never taken from the answer
    ],
    // Where the dab and blank paper are in tests/photo_test.php's generated label.
    'swatch' => ['found' => true, 'x0' => 8, 'y0' => 8, 'x1' => 52, 'y1' => 52],
    'paper' => ['found' => true, 'x0' => 70, 'y0' => 10, 'x1' => 110, 'y1' => 50],
];
echo json_encode([
    'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'] ?? '',
    'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], ['type' => 'text', 'text' => json_encode($answer)]],
    'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1600, 'output_tokens' => 220],
    'key_used' => substr($headers['x-api-key'] ?? '', 0, 12),
]);
