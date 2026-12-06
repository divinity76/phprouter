<?php

declare(strict_types=1);

/**
 * dependency-free test runner: php tests/run.php
 */

require_once __DIR__ . '/../src/Divinity76/Phprouter/Phprouter.php';

use Divinity76\Phprouter\Phprouter;

$failures = [];
$passes = 0;

function check(string $label, $actual, $expected): void
{
    global $failures, $passes;
    if ($actual === $expected) {
        ++$passes;
        return;
    }
    $failures[] = "$label\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true);
}

/**
 * run one request through a fresh router.
 *
 * @return array{hit: bool|string, args: array, status: int|false}
 */
function request(string $method, string $uri, callable $register): array
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    $router = new Phprouter();
    $result = [
        'hit' => false,
        'args' => [],
        'status' => false
    ];
    $register($router, $result);
    $router->set404(function () use (&$result) {
        $result['hit'] = '404';
    });
    ob_start();
    try {
        $status = $router->run();
    } finally {
        ob_end_clean();
    }
    $result['status'] = $status;
    // "hit" is the handler outcome; the status is asserted separately, so 405
    // (no handler) is not conflated with 404 (404 handler ran).
    $result['hit'] = $status === 200 ? true : ($result['hit'] === '404' ? '404' : false);
    return $result;
}

/**
 * @param bool|string $hit true when a route handler ran, '404' when the 404
 *                         handler ran, false when neither did.
 */
function expect(string $label, string $method, string $uri, callable $register, bool|string $hit, array $args, int $status): void
{
    $r = request($method, $uri, $register);
    $expectedHit = $hit;
    if ($hit === false) {
        // false means "no route handler"; the 404 handler is only expected to
        // have run when the status is 404.
        $expectedHit = $status === 404 ? '404' : false;
    }
    check($label, $r, [
        'hit' => $expectedHit,
        'args' => $args,
        'status' => $status
    ]);
}

function pathOf(string $uri): string
{
    $_SERVER['REQUEST_URI'] = $uri;
    return (new Phprouter())->getRequestPath();
}

// --- the founding use case: the path is not normalized or decoded ---------

expect('path without query', 'GET', '/test', function ($r) {
    $r->get('/test', function () {
    });
}, true, [], 200);

expect('path with query', 'GET', '/test?x=1', function ($r) {
    $r->get('/test', function () {
    });
}, true, [], 200);

expect('%2F is preserved, not trimmed', 'GET', '/foo%2F', function ($r, &$o) {
    $r->get('/([\s\S]+)', function ($p) use (&$o) {
        $o['args'] = [$p];
    });
}, true, ['foo%2F'], 200);

expect('%2f%2f is preserved', 'GET', '/foo%2f%2f', function ($r, &$o) {
    $r->get('/([\s\S]+)', function ($p) use (&$o) {
        $o['args'] = [$p];
    });
}, true, ['foo%2f%2f'], 200);

expect('trailing slash is significant', 'GET', '/foo/', function ($r) {
    $r->get('/foo', function () {
    });
}, false, [], 404);

expect('%2F is not a separator', 'GET', '/a%2Fb', function ($r) {
    $r->get('/a/([^/]+)', function () {
    });
}, false, [], 404);

expect('real slash is a separator', 'GET', '/a/b', function ($r, &$o) {
    $r->get('/a/([^/]+)', function ($b) use (&$o) {
        $o['args'] = [$b];
    });
}, true, ['b'], 200);

// --- request target accessor ---------------------------------------------

check('getRequestPath drops the query', pathOf('/a/b?c=d'), '/a/b');
check('getRequestPath keeps // in the path', pathOf('//foo/bar?x=1'), '//foo/bar');
check('getRequestPath on absolute-form', pathOf('http://kai.loltek.net/test?x=1'), '/test');
check('getRequestPath on empty uri', pathOf(''), '');
check('getRequestPath with no query', pathOf('/test'), '/test');
check('getRequestPath keeps a raw # in origin-form', pathOf('/foo#frag'), '/foo#frag');
check('absolute-form fragment is dropped by uri parsing', pathOf('http://h/foo#frag'), '/foo');
check('getRequestPath ? before #', pathOf('/a?b#c'), '/a');
check('getRequestPath rejects unparseable target', pathOf('http:///admin'), '');

// --- anchors --------------------------------------------------------------

expect('trailing newline does not match (\z not $)', 'GET', "/test\n", function ($r) {
    $r->get('/test', function () {
    });
}, false, [], 404);

expect('top-level alternation matches second branch', 'GET', '/other', function ($r) {
    $r->get('/test|/other', function () {
    });
}, true, [], 200);

expect('top-level alternation stays anchored', 'GET', '/testXYZ', function ($r) {
    $r->get('/test|/other', function () {
    });
}, false, [], 404);

expect('unbalanced ) cannot escape the anchor (prefix)', 'GET', '/adminXYZ', function ($r) {
    $r->get('/admin)|(/x', function () {
    });
}, false, [], 404);

expect('unbalanced ) cannot escape the anchor (suffix)', 'GET', '/xbar', function ($r) {
    $r->get('foo)|(bar', function () {
    });
}, false, [], 404);

expect('matchRawRex is a raw escape hatch (\\K)', 'GET', '/foobar', function ($r, &$o) {
    $r->matchRawRex("GET", '#^/foo\K(bar)\z#', function ($rest) use (&$o) {
        $o['args'] = [$rest];
    });
}, true, ['bar'], 200);

// --- # is the delimiter, so an unescaped one needs matchRawRex ------------

check('a route containing # is rejected by match() (debug)', (function () {
    $router = new Phprouter();
    $router->debug = true;
    set_error_handler(static function (): bool {
        return true; // the pcre warning is the expected failure mode
    });
    try {
        $router->get('/foo(?#note)', function () {
        });
        return 'no exception';
    } catch (\InvalidArgumentException $e) {
        return 'InvalidArgumentException';
    } finally {
        restore_error_handler();
    }
})(), 'InvalidArgumentException');

expect('matchRawRex allows a literal # in the pattern', 'GET', '/a#b', function ($r) {
    $r->matchRawRex('GET', '~^/a#b\z~', function () {
    });
}, true, [], 200);

// --- broken regexes fail at registration ----------------------------------

check('invalid regex throws at registration (debug)', (function () {
    $router = new Phprouter();
    $router->debug = true;
    // the compile warning is part of the failure mode; swallow it here so the
    // test output stays readable.
    set_error_handler(static function (): bool {
        return true;
    });
    try {
        try {
            $router->get('/admin(', function () {
            });
            return 'no exception';
        } catch (\InvalidArgumentException $e) {
            return 'InvalidArgumentException';
        }
    } finally {
        restore_error_handler();
    }
})(), 'InvalidArgumentException');

// --- a pcre failure is not a 404 ------------------------------------------

check('bad utf-8 in the path is 400', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = "/\xFF";
    $router = new Phprouter();
    $router->matchRawRex('GET', '/.*/u', function () {
    });
    $router->set404(function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 400);

check('a byte-oriented route accepts invalid utf-8', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = "/\xFF";
    $router = new Phprouter();
    $router->get('/.*', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 200);

check('a pcre limit is 500, not 404', (function () {
    $old = ini_set('pcre.backtrack_limit', '1');
    try {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/' . str_repeat('ab', 2000) . '!';
        $router = new Phprouter();
        $router->matchRawRex('GET', '/(a+)+b/', function () {
        });
        $router->set404(function () {
        });
        ob_start();
        try {
            return $router->run();
        } finally {
            ob_end_clean();
        }
    } finally {
        ini_set('pcre.backtrack_limit', (string) $old);
    }
})(), 500);

check('an unparseable request target is 400', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = 'http:///admin';
    $router = new Phprouter();
    $router->get('/.*', function () {
    });
    $router->set404(function () {
        return 'unexpected 404';
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 400);

// --- positional captures --------------------------------------------------

expect('positional captures', 'GET', '/user/42/bob', function ($r, &$o) {
    $r->get('/user/(\d+)/([^/]+)', function ($id, $name) use (&$o) {
        $o['args'] = [$id, $name];
    });
}, true, ['42', 'bob'], 200);

expect('optional positional capture present', 'GET', '/user/42/bob', function ($r, &$o) {
    $r->get('/user/(\d+)/([^/]+)?', function ($id, $name) use (&$o) {
        $o['args'] = [$id, $name];
    });
}, true, ['42', 'bob'], 200);

expect('optional positional capture absent is null', 'GET', '/user/42/', function ($r, &$o) {
    $r->get('/user/(\d+)/([^/]+)?', function ($id, $name) use (&$o) {
        $o['args'] = [$id, $name];
    });
}, true, ['42', null], 200);

expect('no capture groups passes no arguments', 'GET', '/test', function ($r) {
    $r->get('/test', function () {
    });
}, true, [], 200);

// --- named captures -------------------------------------------------------

expect('named captures', 'GET', '/user/42/bob', function ($r, &$o) {
    $r->get('/user/(?<id>\d+)/(?<name>[^/]+)', function ($id, $name) use (&$o) {
        $o['args'] = [$id, $name];
    });
}, true, ['42', 'bob'], 200);

expect('named captures, out of order', 'GET', '/user/42/bob', function ($r, &$o) {
    $r->get('/user/(?<id>\d+)/(?<name>[^/]+)', function ($name, $id) use (&$o) {
        $o['args'] = [$name, $id];
    });
}, true, ['bob', '42'], 200);

expect('optional named capture absent is null', 'GET', '/user/42/', function ($r, &$o) {
    $r->get('/user/(?<id>\d+)/(?<name>[^/]+)?', function ($id, $name) use (&$o) {
        $o['args'] = [$id, $name];
    });
}, true, ['42', null], 200);

expect('named captures do not leak integer keys', 'GET', '/user/42/bob', function ($r, &$o) {
    $r->get('/user/(?<id>\d+)/(?<name>[^/]+)', function (...$args) use (&$o) {
        $o['args'] = $args;
    });
}, true, ['id' => '42', 'name' => 'bob'], 200);

expect('mixed captures forward the named ones', 'GET', '/user/42/bob', function ($r, &$o) {
    $r->get('/user/(?<id>\d+)/([^/]+)', function ($id) use (&$o) {
        $o['args'] = [$id];
    });
}, true, ['42'], 200);

// --- methods --------------------------------------------------------------

// --- 405 vs 404 -----------------------------------------------------------

expect('method mismatch on an existing path is 405', 'POST', '/test', function ($r) {
    $r->get('/test', function () {
    });
}, false, [], 405);

expect('unknown path is still 404', 'POST', '/nope', function ($r) {
    $r->get('/test', function () {
    });
}, false, [], 404);

check('allowed methods are collected across routes', (function () {
    $_SERVER['REQUEST_METHOD'] = 'DELETE';
    $_SERVER['REQUEST_URI'] = '/thing';
    $router = new Phprouter();
    $router->get('/thing', function () {
    });
    $router->post('/thing', function () {
    });
    $router->match('PUT', '/thing', function () {
    });
    ob_start();
    try {
        $status = $router->run();
    } finally {
        ob_end_clean();
    }
    return $status;
})(), 405);

check('path match for 405 respects anchors', (function () {
    // a route that only covers a prefix must not make the path exist.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/adminXYZ';
    $router = new Phprouter();
    $router->get('/admin)|(/x', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 404);

expect('pipe separated methods', 'PATCH', '/test', function ($r) {
    $r->match('GET|PATCH', '/test', function () {
    });
}, true, [], 200);

// --- HEAD -----------------------------------------------------------------

check('HEAD is dispatched to the GET route', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/page';
    $router = new Phprouter();
    $router->get('/page', function () {
        echo "body should not survive";
    });
    ob_start();
    try {
        $status = $router->run();
        $body = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return [$status, $body];
})(), [200, '']);

check('HEAD still runs the handler for its headers', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/page';
    $router = new Phprouter();
    $ran = false;
    $router->get('/page', function () use (&$ran) {
        $ran = true;
        echo "discarded";
    });
    ob_start();
    try {
        $router->run();
    } finally {
        ob_end_clean();
    }
    return $ran;
})(), true);

check('HEAD restores the buffer level after a handler leaks one', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/page';
    $router = new Phprouter();
    $router->get('/page', function () {
        ob_start();
        echo "opened a buffer and never closed it";
    });
    $before = ob_get_level();
    ob_start(); // the test's own buffer
    try {
        $status = $router->run();
        // run() must leave exactly the test's buffer, not the handler's.
        $after = ob_get_level() - $before;
    } finally {
        while (ob_get_level() > $before) {
            ob_end_clean();
        }
    }
    return [$status, $after];
})(), [200, 1]);

check('HEAD on a GET-less path is 405, not 404', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/submit';
    $router = new Phprouter();
    $router->post('/submit', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 405);

check('HEAD fallback can be switched off', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/page';
    $router = new Phprouter();
    $router->headFallsBackToGet = false;
    $ran = false;
    $router->get('/page', function () use (&$ran) {
        $ran = true;
        echo "body";
    });
    ob_start();
    try {
        $status = $router->run();
    } finally {
        ob_end_clean();
    }
    return [$status, $ran];
})(), [405, false]);

check('with the fallback off an explicit HEAD route still works', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/page';
    $router = new Phprouter();
    $router->headFallsBackToGet = false;
    $ran = false;
    $router->match('HEAD', '/page', function () use (&$ran) {
        $ran = true;
        echo "discarded";
    });
    ob_start();
    try {
        $status = $router->run();
    } finally {
        ob_end_clean();
    }
    return [$status, $ran];
})(), [200, true]);

check('explicit HEAD route is used as-is', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/meta';
    $router = new Phprouter();
    $which = null;
    $router->get('/meta', function () use (&$which) {
        $which = 'get';
    });
    $router->match('HEAD', '/meta', function () use (&$which) {
        $which = 'head';
    });
    ob_start();
    try {
        $router->run();
    } finally {
        ob_end_clean();
    }
    return $which;
})(), 'head');

// --- HEAD: error handlers -------------------------------------------------

check('HEAD discards the 404 handler body', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/nope';
    $router = new Phprouter();
    $router->set404(function () {
        echo "NOTFOUND";
    });
    ob_start();
    try {
        $status = $router->run();
        $body = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return [$status, $body];
})(), [404, '']);

check('HEAD does not leak output after the handler closes its buffer', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/x';
    $router = new Phprouter();
    $router->get('/x', function () {
        echo "PRE";
        ob_end_flush(); // closes the router's own buffer
        echo "POST";
    });
    ob_start();
    try {
        $status = $router->run();
        $body = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return [$status, $body];
})(), [200, '']);

check('HEAD does not leak after ob_end_clean on the router buffer', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/x';
    $router = new Phprouter();
    $router->get('/x', function () {
        echo "PRE";
        ob_end_clean();
        echo "POST";
    });
    ob_start();
    try {
        $status = $router->run();
        $body = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return [$status, $body];
})(), [200, '']);

check('HEAD survives close-then-reopen of the router buffer', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/x';
    $router = new Phprouter();
    $router->get('/x', function () {
        echo "PRE";
        ob_end_clean();                        // closes the router's buffer
        ob_start(static function ($b) {        // substitutes one at the same level
            return $b;
        });
        echo "POST";
    });
    ob_start();
    try {
        $status = $router->run();
        $body = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return [$status, $body];
})(), [200, '']);

check('HEAD discards the 405 handler body', (function () {
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    $_SERVER['REQUEST_URI'] = '/submit';
    $router = new Phprouter();
    $router->post('/submit', function () {
    });
    $router->set405(function () {
        echo "METHOD";
    });
    ob_start();
    try {
        $status = $router->run();
        $body = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return [$status, $body];
})(), [405, '']);

check('GET keeps the 404 handler body', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/nope';
    $router = new Phprouter();
    $router->set404(function () {
        echo "NOTFOUND";
    });
    ob_start();
    try {
        $status = $router->run();
        $body = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return [$status, $body];
})(), [404, 'NOTFOUND']);

check('set405 receives the allowed methods', (function () {
    $_SERVER['REQUEST_METHOD'] = 'DELETE';
    $_SERVER['REQUEST_URI'] = '/thing';
    $router = new Phprouter();
    $router->get('/thing', function () {
    });
    $router->post('/thing', function () {
    });
    $got = null;
    $router->set405(function (array $allowed) use (&$got) {
        $got = $allowed;
    });
    ob_start();
    try {
        $router->run();
    } finally {
        ob_end_clean();
    }
    sort($got);
    return $got;
})(), ['GET', 'HEAD', 'POST']);

// --- pcre failures on the 405 pass ---------------------------------------

check('pcre failure on a non-matching method is 400, not 404', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = "/\xFF";
    $router = new Phprouter();
    // only a POST route, in utf-8 mode, so the second pass must evaluate it
    $router->matchRawRex('POST', '#^/.*#u', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 400);

// CVE-2026-89160 only misbehaves on pcre2 < 10.48, so these assert the
// invariant (no over-long capture reaches a handler) rather than a status: on
// a patched runtime the match is sound and simply dispatches.

check('an over-long capture never reaches the handler (short path)', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = "/\xFF";
    $pathLength = strlen($_SERVER['REQUEST_URI']);
    $router = new Phprouter();
    $seen = 'no dispatch';
    $router->matchRawRex('GET', '#(*UTF)^/(.*)#', function ($capture) use (&$seen, $pathLength) {
        $seen = strlen($capture) > $pathLength ? 'over-long' : 'sound';
    });
    ob_start();
    try {
        $router->run();
    } finally {
        ob_end_clean();
    }
    return $seen;
})(), 'no dispatch');

check('an over-long capture never reaches the handler (late offset)', (function () {
    // the match starts at offset > 0 via \K, so the capture is short in
    // absolute terms but can still run past the end of the path.
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/' . str_repeat('A', 100) . "\xFF";
    $pathLength = strlen($_SERVER['REQUEST_URI']);
    $router = new Phprouter();
    $seen = 'no dispatch';
    $router->matchRawRex('GET', "#(*UTF)/A{100}\K(.*)#", function ($capture) use (&$seen, $pathLength) {
        $seen = strlen($capture) > $pathLength ? 'over-long' : 'sound';
    });
    ob_start();
    try {
        $router->run();
    } finally {
        ob_end_clean();
    }
    return $seen;
})(), 'no dispatch');

// --- method validation ----------------------------------------------------

check('an associative methods array throws at registration (debug)', (function () {
    try {
        $router = new Phprouter();
        $router->debug = true;
        $router->match(['GET' => true], '/x', function () {
        });
        return 'no exception';
    } catch (\LogicException $e) {
        return 'LogicException';
    }
})(), 'LogicException');

check('empty methods throw at registration (debug)', (function () {
    $router = new Phprouter();
    $router->debug = true;
    try {
        $router->match('', '/x', function () {
        });
        return 'no exception';
    } catch (\InvalidArgumentException $e) {
        return 'InvalidArgumentException';
    }
})(), 'InvalidArgumentException');

check('empty methods register a dead route without debug', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/x';
    $router = new Phprouter();
    $router->match('', '/x', function () {
        echo "should never run";
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 404);

check('an empty method token throws at registration (debug)', (function () {
    try {
        $router = new Phprouter();
        $router->debug = true;
        $router->match('GET|', '/x', function () {
        });
        return 'no exception';
    } catch (\InvalidArgumentException $e) {
        return 'InvalidArgumentException';
    }
})(), 'InvalidArgumentException');

// --- debug off is the default and skips validation -----------------------

check('an invalid regex is not compiled without debug', (function () {
    try {
        (new Phprouter())->get('/admin(', function () {
        });
        return 'no exception';
    } catch (\InvalidArgumentException $e) {
        return 'InvalidArgumentException';
    }
})(), 'no exception');

check('an invalid regex is a 500 on the request that reaches it', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/admin';
    $router = new Phprouter();
    set_error_handler(static function (): bool {
        return true; // the pcre warning is expected here
    });
    try {
        $router->get('/admin(', function () {
        });
        ob_start();
        try {
            return $router->run();
        } finally {
            ob_end_clean();
        }
    } finally {
        restore_error_handler();
    }
})(), 500);

check('an invalid method is not validated without debug', (function () {
    try {
        (new Phprouter())->match('GET|', '/x', function () {
        });
        return 'no exception';
    } catch (\InvalidArgumentException $e) {
        return 'InvalidArgumentException';
    }
})(), 'no exception');

check('an invalid method never matches and does not fatal on 405', (function () {
    $_SERVER['REQUEST_METHOD'] = 'DELETE';
    $_SERVER['REQUEST_URI'] = '/x';
    $router = new Phprouter();
    $router->match(['GET' => true], '/x', function () {
    });
    $router->match('GET|', '/x', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 405);

// --- request target forms -------------------------------------------------

check('an absent REQUEST_URI is 400', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['REQUEST_URI']);
    $router = new Phprouter();
    $router->get('/.*', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 400);

check('a relative request target is 400', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = 'foo';
    $router = new Phprouter();
    $router->get('/.*', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 400);

// --- 404 ------------------------------------------------------------------

check('404 handler receives path and method', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/nope';
    $router = new Phprouter();
    $got = [];
    $router->set404(function ($path, $method) use (&$got) {
        $got = [$path, $method];
    });
    ob_start();
    try {
        $router->run();
    } finally {
        ob_end_clean();
    }
    return [$got, http_response_code()];
})(), [['/nope', 'GET'], 404]);

expect('404 handler with no parameters still works', 'GET', '/nope', function ($r) {
}, false, [], 404);

expect('empty router 404s', 'GET', '/', function () {
}, false, [], 404);

check('missing REQUEST_METHOD is 400', (function () {
    $_SERVER['REQUEST_URI'] = '/test';
    unset($_SERVER['REQUEST_METHOD']);
    $router = new Phprouter();
    $hit = false;
    $router->get('/test', function () use (&$hit) {
        $hit = true;
    });
    ob_start();
    try {
        $status = $router->run();
    } finally {
        ob_end_clean();
    }
    return [$hit, $status];
})(), [false, 400]);

check('empty request target is 400', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '';
    $router = new Phprouter();
    $router->get('/.*', function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 400);

// a leading verb cannot be hoisted through match(), because that would mean
// parsing the pattern. the developer writes it themselves via matchRawRex().
check('a leading verb is rejected by match() (debug)', (function () {
    $router = new Phprouter();
    $router->debug = true;
    set_error_handler(static function (): bool {
        return true; // the pcre warning is the expected failure mode
    });
    try {
        $router->get('(*UTF)/\p{L}+', function () {
        });
        return 'no exception';
    } catch (\InvalidArgumentException $e) {
        return 'InvalidArgumentException';
    } finally {
        restore_error_handler();
    }
})(), 'InvalidArgumentException');

check('matchRawRex() takes a leading verb', (function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/héllo';
    $router = new Phprouter();
    $router->matchRawRex('GET', "#(*UTF)^/\p{L}+\z#", function () {
    });
    ob_start();
    try {
        return $router->run();
    } finally {
        ob_end_clean();
    }
})(), 200);

// --- the return value and the response code agree -------------------------

check('http status matches the run() return value', (function () {
    $seen = [];
    foreach ([
        ['GET', '/hit', 200],
        ['GET', '/miss', 404],
        ['GET', 'http:///bad', 400],
    ] as [$method, $uri, $expected]) {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $router = new Phprouter();
        $router->get('/hit', function () {
        });
        $router->set404(function () {
        });
        ob_start();
        try {
            $returned = $router->run();
        } finally {
            ob_end_clean();
        }
        $seen[] = [$expected, $returned, http_response_code()];
    }
    return $seen;
})(), [[200, 200, 200], [404, 404, 404], [400, 400, 400]]);

echo "\n$passes passed, " . count($failures) . " failed\n";
foreach ($failures as $failure) {
    echo "FAIL: $failure\n";
}
exit(empty($failures) ? 0 : 1);
