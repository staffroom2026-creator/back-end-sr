<?php
/** Verify the docs entry point is static and does not replace the API router. */
function assertDocs($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? null) === '--child') {
    $_SERVER['REQUEST_METHOD'] = $argv[2];
    $_SERVER['REQUEST_URI'] = $argv[3];
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_GET = [];
    parse_str(parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ?? '', $_GET);
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['Authorization']);
    // Deliberately choose an invalid DB host. Docs and public health need no DB.
    putenv('DB_HOST=invalid.invalid');
    register_shutdown_function(function () {
        fwrite(STDERR, '__HTTP_STATUS__=' . (http_response_code() ?: 200) . "\n");
    });
    require __DIR__ . '/../public/index.php';
    exit(0);
}

function callDocsEntry($method, $uri)
{
    $process = proc_open([PHP_BINARY, __FILE__, '--child', $method, $uri], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    assertDocs(is_resource($process), 'Cannot start PHP subprocess');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    preg_match('/__HTTP_STATUS__=(\d+)/', $stderr, $statusMatch);
    assertDocs($exitCode === 0 && isset($statusMatch[1]), 'Entry point failed: ' . $stderr);

    return [(int) $statusMatch[1], $stdout];
}

[$status, $body] = callDocsEntry('GET', '/');
assertDocs($status === 200, 'Root documentation should return HTTP 200');
assertDocs(strpos($body, '<!DOCTYPE html>') !== false, 'Root should serve HTML');
assertDocs(strpos($body, 'Staffroom API') !== false, 'Documentation title missing');
assertDocs(strpos($body, 'apiv1.staffroomng.com') !== false, 'Test base URL missing');
assertDocs(strpos($body, 'api.staffroomng.com') !== false, 'Live base URL missing');
foreach (['styles.css', 'app.js', 'assets/logo.webp', 'assets/favicon.png', 'assets/education-1.webp', 'assets/education-2.webp', 'assets/education-3.webp'] as $asset) {
    assertDocs(is_file(__DIR__ . '/../public/docs/' . $asset), 'Missing docs asset: ' . $asset);
    assertDocs(strpos($body, '/docs/' . $asset) !== false, 'Asset not linked: ' . $asset);
}

[$status, $body] = callDocsEntry('HEAD', '/');
assertDocs($status === 200 && $body === '', 'HEAD documentation should have no body');

[$status, $body] = callDocsEntry('GET', '/health');
$response = json_decode($body, true);
assertDocs($status === 200 && ($response['data']['status'] ?? null) === 'ok', 'Health API response changed');

[$status, $body] = callDocsEntry('GET', '/api/profiles/me');
$response = json_decode($body, true);
assertDocs($status === 401 && is_array($response), 'Protected API must still return unauthorized JSON');

echo "API documentation root, assets, HEAD behavior and API routing passed\n";
