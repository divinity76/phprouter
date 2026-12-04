<?php

declare(strict_types=1);

/**
 * header behaviour that php's cli sapi cannot observe: run through the
 * built-in server with `php tests/headers.php`. exits non-zero on failure.
 */

require_once __DIR__ . '/../src/Divinity76/Phprouter/Phprouter.php';

use Divinity76\Phprouter\Phprouter;

$docroot = sys_get_temp_dir() . '/phprouter-headers-' . getmypid();
@mkdir($docroot);

file_put_contents($docroot . '/index.php', <<<'PHP'
<?php
require getenv('PHPROUTER_SRC');
$router = new \Divinity76\Phprouter\Phprouter();
$router->get('/users', function () { echo "list"; });
$router->post('/users', function () { echo "created"; });
$router->get('/page', function () { header('X-From-Route: yes'); echo "page body"; });
$router->match('HEAD', '/explicit', function () { header('X-Head-Route: yes'); });
$router->get('/explicit', function () { echo "should not be used"; });
$router->get('/togglable', function () { echo "list"; });
$router->get('/sized', function () {
    header('Content-Length: 999');
    echo "short";
});
$router->get('/leaked', function () {
    echo "outer";
    ob_start();
    echo "inner"; // never closed
});
$router->get('/big', function () {
    $chunk = str_repeat('x', 65536);
    for ($i = 0; $i < 32; ++$i) { echo $chunk; } // 2 MiB
});
$router->get('/chunked', function () {
    header('Transfer-Encoding: chunked');
    echo "hello";
});
$router->get('/nocontent', function () {
    http_response_code(204);
    echo "hello";
});
$router->get('/reopen', function () {
    // closes the router's buffer and substitutes an identical one: the length
    // must not be claimed, because the count is no longer a description of GET.
    echo 'PRE';
    ob_end_clean();
    ob_start(function ($b) { return $b; });
    echo 'POST';
});
$router->get('/cb80', function () {
    // removable but not flushable, with a transforming callback: its bytes are
    // never emitted, so a raw byte count would be a lie.
    ob_start(function ($b) { return $b . $b; }, 0,
        PHP_OUTPUT_HANDLER_REMOVABLE | PHP_OUTPUT_HANDLER_CLEANABLE);
    echo 'abc';
});
$router->get('/stuck', function () {
    // a buffer that cannot be removed. cleanup must break out, not spin.
    ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE);
    echo "stuck";
});
$router->get('/nested', function () {
    echo "aaa";
    ob_start();
    echo "bbbb";
    $inner = ob_get_clean();
    echo $inner . "cc";
});
$router->set404(function () { echo "not found"; });
// ?nohead=1 turns the automatic HEAD fallback off for this instance, so the
// Allow header can be observed both ways against the same route.
if (($_GET['nohead'] ?? '') === '1') {
    $router->headFallsBackToGet = false;
}
$router->run();
PHP);

$src = realpath(__DIR__ . '/../src/Divinity76/Phprouter/Phprouter.php');
$port = 9000 + (getmypid() % 500);

$proc = proc_open(
    ['php', '-S', '127.0.0.1:' . $port, $docroot . '/index.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['PHPROUTER_SRC' => $src] + getenv()
);

function request(int $port, string $method, string $path): array
{
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        // HEAD must not wait for a body that never comes.
        CURLOPT_NOBODY => $method === 'HEAD',
        CURLOPT_TIMEOUT => 5,
    ]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $head = substr($raw, 0, (int) strpos($raw, "\r\n\r\n") + 4);
    $body = substr($raw, (int) strpos($raw, "\r\n\r\n") + 4);
    return ['code' => $code, 'head' => $head, 'body' => ltrim($body, "\r\n")];
}

// wait for the server to accept connections
for ($i = 0; $i < 50; ++$i) {
    $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($sock !== false) {
        fclose($sock);
        break;
    }
    usleep(100000);
}

$failures = [];
function check(string $label, $actual, $expected): void
{
    global $failures;
    if ($actual !== $expected) {
        $failures[] = "$label: expected " . var_export($expected, true) . ", got " . var_export($actual, true);
    }
}

function allowHeader(string $head): ?string
{
    return (bool) preg_match('/^Allow:\s*(.+?)\r$/mi', $head, $m) ? trim($m[1]) : null;
}

/** Allow order is not significant (RFC 9110 10.2.1), so compare as a set. */
function allowSet(string $head): ?array
{
    $value = allowHeader($head);
    if ($value === null) {
        return null;
    }
    $parts = array_map('trim', explode(',', $value));
    sort($parts);
    return $parts;
}

function contentLength(string $head): ?string
{
    return (bool) preg_match('/^Content-Length:\s*(\d+)\r$/mi', $head, $m) ? $m[1] : null;
}

$r = request($port, 'GET', '/users');
check('GET /users status', $r['code'], 200);

// 405 must carry Allow (RFC 9110 15.5.6), and HEAD is implied by GET.
$r = request($port, 'DELETE', '/users');
check('DELETE /users status', $r['code'], 405);
check('DELETE /users Allow header', allowSet($r['head']), ['GET', 'HEAD', 'POST']);

$r = request($port, 'GET', '/nope');
check('GET /nope status', $r['code'], 404);

// with the GET->HEAD fallback on, HEAD is advertised next to GET.
$r = request($port, 'DELETE', '/togglable');
check('Allow advertises HEAD by default', allowSet($r['head']), ['GET', 'HEAD']);

// with it off, HEAD is not advertised, because HEAD would not be answered.
$r = request($port, 'DELETE', '/togglable?nohead=1');
check('Allow omits HEAD when the fallback is off', allowSet($r['head']), ['GET']);

// HEAD falls back to the GET route, keeps its headers, and sends no body.
$r = request($port, 'HEAD', '/page');
check('HEAD /page status', $r['code'], 200);
check('HEAD /page keeps the GET route headers', (bool) preg_match('/^X-From-Route:\s*yes\r$/mi', $r['head']), true);
// body discard is asserted at the php layer in tests/run.php: neither
// CURLOPT_NOBODY nor php -S exposes a HEAD body, so asserting it here would
// pass even if the router leaked one.

// HEAD must advertise the length GET would have sent (RFC 9110 9.3.2).
$r = request($port, 'HEAD', '/page');
check('HEAD /page reports Content-Length', contentLength($r['head']), '9'); // "page body"

// a handler that sets Content-Length itself is not overruled.
$r = request($port, 'HEAD', '/sized');
check('handler-set Content-Length is kept', contentLength($r['head']), '999');

// nested buffers still sum to the full body length.
$r = request($port, 'HEAD', '/nested');
check('nested buffers are measured', contentLength($r['head']), '9');

// a buffer the handler opens and never closes makes the length unknowable, so
// no Content-Length is claimed rather than a wrong one.
$r = request($port, 'HEAD', '/leaked');
check('a leaked handler buffer suppresses Content-Length', contentLength($r['head']), null);

// a large body is streamed through the counting buffer, not held in memory.
$r = request($port, 'HEAD', '/big');
check('large body length is exact', contentLength($r['head']), (string) (2 * 1024 * 1024));

// RFC 9110 8.6: a message must not carry both, so no length is invented.
$r = request($port, 'HEAD', '/chunked');
check('no Content-Length with Transfer-Encoding', contentLength($r['head']), null);

// 204 carries no content, so no length either.
$r = request($port, 'HEAD', '/nocontent');
check('no Content-Length on 204', contentLength($r['head']), null);

// a handler that swaps out the router's buffer makes the count unknowable.
$r = request($port, 'HEAD', '/reopen');
check('close-then-reopen suppresses Content-Length', contentLength($r['head']), null);

// a non-flushable transforming buffer never reaches the wire, so no length.
$r = request($port, 'HEAD', '/cb80');
check('non-flushable transforming buffer suppresses Content-Length', contentLength($r['head']), null);

// a non-removable handler buffer must not hang the server.
$r = request($port, 'HEAD', '/stuck');
check('non-removable buffer still answers', $r['code'], 200);

// an explicit HEAD route wins over the GET fallback.
$r = request($port, 'HEAD', '/explicit');
check('explicit HEAD route status', $r['code'], 200);
check('explicit HEAD route was used', (bool) preg_match('/^X-Head-Route:\s*yes\r$/mi', $r['head']), true);

proc_terminate($proc);
proc_close($proc);
@unlink($docroot . '/index.php');
@rmdir($docroot);

if ($failures !== []) {
    echo "FAIL\n";
    foreach ($failures as $failure) {
        echo "  $failure\n";
    }
    exit(1);
}
echo "headers ok\n";
