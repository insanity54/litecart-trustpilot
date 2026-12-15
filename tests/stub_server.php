<?php
// Minimal TLS HTTP stub for api.trustpilot.com (smoke tests only).
// Serves canned JSON responses from <TP_TEST_DIR>/fixture.json:
//   {"page1": {...}, "page2": {...}}  or  {"__fail500": true} to force a 500.
$tmp = getenv('TP_TEST_DIR') ?: (__DIR__ . '/.tmp');

$ctx = stream_context_create(['ssl' => ['local_cert' => $tmp . '/cert.pem', 'local_pk' => $tmp . '/key.pem']]);
$server = stream_socket_server('ssl://127.0.0.1:443', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!$server) { fwrite(STDERR, "bind fail: $errstr\n"); exit(1); }
file_put_contents($tmp . '/stub.ready', 'ok');

while ($conn = @stream_socket_accept($server, -1)) {
  stream_set_timeout($conn, 5);
  $req = '';
  while (!str_contains($req, "\r\n\r\n")) {
    $chunk = fread($conn, 8192);
    if ($chunk === false || $chunk === '') break;
    $req .= $chunk;
    if (strlen($req) > 65536) break;
  }
  $line = strtok($req, "\r\n");
  file_put_contents($tmp . '/stub.log', ($line ?: '') . "\n", FILE_APPEND);
  $fixture = json_decode(@file_get_contents($tmp . '/fixture.json'), true) ?: [];
  if (!empty($fixture['__fail500'])) {
    $status = 500; $body = 'Internal Server Error';
  } else {
    $status = 200;
    $is_page2 = str_contains($line ?: '', 'page=2');
    $body = json_encode($is_page2 ? ($fixture['page2'] ?? ['reviews' => []]) : ($fixture['page1'] ?? ['reviews' => []]));
  }
  $resp = "HTTP/1.1 $status OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
  fwrite($conn, $resp);
  fclose($conn);
}
