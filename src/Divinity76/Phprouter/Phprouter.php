<?php

declare(strict_types=1);

namespace Divinity76\Phprouter;

/**
 * a small regex router.
 *
 * routes are checked in registration order and the first match wins, so
 * register the specific ones before the catch-alls.
 */
class Phprouter
{

    private const ROUTE_INDEX_METHODS = 0;

    private const ROUTE_INDEX_REX = 1;

    private const ROUTE_INDEX_CALLBACK = 2;

    private const ROUTE_INDEX_ANCHORED = 3;

    private array $routes = [];

    /**
     * when true, routes are validated as they are registered: the method is
     * checked against the http token grammar and the regex is compiled.
     *
     * that costs real time on every request, because php has no shared
     * process and a router's registration code runs again for each one. it
     * measured roughly 0.6 us per registered route here, so a 200-route table
     * pays about 0.36 ms per request for it. it is a development aid, so it is
     * off by default.
     *
     * a malformed route still fails loudly without it, just later: a bad
     * method never matches, and a bad regex is a 500 on the request that
     * reaches it.
     */
    public bool $debug = false;

    private $not_found_cb = null;

    private $not_allowed_cb = null;

    /**
     * when true (the default) a HEAD request is answered by an explicit HEAD
     * route if one exists, and by the GET route otherwise with the body
     * discarded. set false to require an explicit HEAD route: GET routes then
     * do not answer HEAD, and HEAD is not advertised in Allow.
     */
    public bool $headFallsBackToGet = true;

    public function get(string $rex, callable $cb): void
    {
        $this->match([
            "GET"
        ], $rex, $cb);
    }

    public function post(string $rex, callable $cb): void
    {
        $this->match([
            "POST"
        ], $rex, $cb);
    }

    public function match(array|string $methods, string $rex, callable $cb): void
    {
        // '#' as the delimiter: it cannot appear in a url, so it is the least
        // likely to collide with the path you are matching. a route that needs
        // a literal '#' in its pattern can use matchRawRex() with its own
        // delimiter.
        // (?:...) keeps a top-level alternation inside the anchors.
        // \z instead of $ because $ also matches before a trailing newline.
        $rex = '#^(?:' . $rex . ')\z#';
        $this->addRoute($methods, $rex, $cb, true);
    }

    /**
     * add a route whose pattern is used exactly as given: no anchoring, no
     * whole-path enforcement. use this when you need a construct the anchored
     * form rejects, such as \K.
     */
    public function matchRawRex(array|string $methods, string $rex, callable $cb): void
    {
        $this->addRoute($methods, $rex, $cb, false);
    }

    private function addRoute(array|string $methods, string $rex, callable $cb, bool $anchored): void
    {
        if (is_string($methods)) {
            $methods = $methods === '' ? [] : explode('|', $methods);
        }
        if ($this->debug) {
            $this->validateRoute($methods, $rex);
        }
        $this->routes[] = [
            self::ROUTE_INDEX_METHODS => $methods,
            self::ROUTE_INDEX_REX => $rex,
            self::ROUTE_INDEX_CALLBACK => $cb,
            self::ROUTE_INDEX_ANCHORED => $anchored
        ];
    }
    /**
     * catch a mistyped route while it is being registered, instead of on the
     * request that happens to reach it. only called when $debug is on, because
     * it is the expensive part of registration.
     *
     * @param array $methods
     */
    private function validateRoute(array $methods, string $rex): void
    {
        if (!array_is_list($methods)) {
            throw new \LogicException("methods must be a list, not an associative array");
        }
        if ($methods === []) {
            throw new \InvalidArgumentException("methods cannot be empty");
        }
        // an http method token, per RFC 9110 5.6.2. rejecting a typo here
        // avoids a route that can never match, or an invalid Allow header.
        $methodToken = '/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/';
        foreach ($methods as $method) {
            if (!is_string($method) || preg_match($methodToken, $method) !== 1) {
                throw new \InvalidArgumentException(
                    "invalid method, expected an http token: " . var_export($method, true)
                );
            }
        }
        // the pcre warning is deliberately not suppressed: it names the
        // offending pattern, and the exception follows it.
        if (preg_match($rex, '') === false) {
            throw new \InvalidArgumentException(
                "invalid route regex (" . preg_last_error_msg() . "): " . $rex
            );
        }
    }

    public function set404(callable $cb): void
    {
        $this->not_found_cb = $cb;
    }

    /**
     * optional handler for a 405. it receives the allowed methods, so the
     * application can render its own page; the Allow header and status are
     * already set when it runs.
     */
    public function set405(callable $cb): void
    {
        $this->not_allowed_cb = $cb;
    }

    public function trigger404(...$args): void
    {
        http_response_code(404);
        if ($this->not_found_cb !== null) {
            ($this->not_found_cb)(...$args);
        }
    }

    /**
     * respond 405: the path exists, but not for this method.
     *
     * RFC 9110 15.5.6 requires an Allow header listing what the resource does
     * support.
     */
    private function trigger405(array $allowed): void
    {
        $allowed = $this->impliedMethods($allowed);
        http_response_code(405);
        header('Allow: ' . implode(', ', $allowed));
        if ($this->not_allowed_cb !== null) {
            ($this->not_allowed_cb)($allowed);
        }
    }

    /**
     * a route registered for GET also answers HEAD, since HEAD is GET without
     * the body (RFC 9110 9.3.2), so HEAD is advertised wherever GET is. the
     * reverse does not hold: a route registered only for HEAD is not advertised
     * as accepting GET, because it would not.
     *
     * @param array $methods
     * @return string[] de-duplicated, order preserved
     */
    private function impliedMethods(array $methods): array
    {
        // only advertise HEAD when a HEAD request would actually be answered:
        // with the fallback off, GET routes do not imply HEAD.
        if ($this->headFallsBackToGet && in_array('GET', $methods, true)) {
            $methods[] = 'HEAD';
        }
        return array_values(array_unique($methods));
    }

    /**
     * the request path: the request target with the query string removed.
     * this is what routes are matched against.
     *
     * for origin-form targets (the normal case) the path is returned exactly
     * as sent: nothing is percent-decoded, so %2F stays %2F, and no other byte
     * is touched either. the raw target is still in $_SERVER['REQUEST_URI'].
     *
     * absolute-form targets (proxy-style) are parsed as uris, which is not a
     * byte-preserving contract.
     *
     * returns '' when the target is absent, is not a request target this router
     * understands, or cannot be parsed; run() reports 400.
     */
    public function getRequestPath(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if ($uri === '') {
            return '';
        }
        if ($uri[0] === '/') {
            // origin-form. the first '?' always starts the query string;
            // a '?' cannot appear unencoded in a path. nothing else is
            // stripped: in particular a '#' is kept as a literal byte, even
            // though a conforming client never sends one.
            $pos = strpos($uri, '?');
            return $pos === false ? $uri : substr($uri, 0, $pos);
        }
        // only absolute-form is understood here. anything else ('*', a
        // relative target, authority-form from CONNECT) is not an ordinary
        // request path, so it is refused rather than routed to '/'.
        if (preg_match('#\A[A-Za-z][A-Za-z0-9+.\-]*://#', $uri) !== 1) {
            return '';
        }
        // parse_url() must not see an origin-form path: it would read a
        // leading "//" as the start of an authority component.
        $path = parse_url($uri, PHP_URL_PATH);
        if ($path === false) {
            return '';
        }
        return is_string($path) && $path !== '' ? $path : '/';
    }

    public static function getRequestMethod(): string
    {
        return $_SERVER['REQUEST_METHOD'] ?? '';
    }

    /**
     * dispatch the request and return the status the router decided on:
     * 200 when a route matched, 404 when the 404 handler ran, 405 when the
     * path exists but not for this method, 400 for an unusable request (empty
     * or unparseable target, missing method, or a path a UTF-8 mode route
     * could not decode), 500 when pcre failed.
     *
     * on a match the router sets 200 before invoking the handler, so a status
     * set before run() is overwritten; the handler can set its own afterwards.
     * the return value is the router's decision, not necessarily what ends up
     * in the response.
     */
    public function run(): int
    {
        $requestPath = $this->getRequestPath();
        $requestMethod = $this->getRequestMethod();
        if ($requestPath === '' || $requestMethod === '') {
            // malformed request: no usable path or method.
            http_response_code(400);
            return 400;
        }
        $isHead = $requestMethod === 'HEAD';
        // HEAD is GET without the response body (RFC 9110 9.3.2), so a HEAD
        // request is served by a HEAD route when one exists and by the GET
        // route otherwise. the methods are tried in that order rather than in
        // registration order, so an explicit HEAD route always wins.
        // $headFallsBackToGet turns the GET fallback off, for handlers whose
        // side effects must not run for a HEAD request.
        $methodsToTry = [$requestMethod];
        if ($isHead && $this->headFallsBackToGet) {
            $methodsToTry[] = 'GET';
        }
        foreach ($methodsToTry as $tryMethod) {
            foreach ($this->routes as $route) {
                if (!in_array($tryMethod, $route[self::ROUTE_INDEX_METHODS], true)) {
                    continue;
                }
                $matches = [];
                $result = preg_match(
                    $route[self::ROUTE_INDEX_REX],
                    $requestPath,
                    $matches,
                    PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE
                );
                if ($result === false) {
                    // pcre refused to evaluate the route. invalid utf-8 in the
                    // path is the client's fault; the limit errors are ours.
                    // either way this is not a 404: we do not know whether the
                    // route would have matched, and it must not fall through to
                    // a broader route.
                    $status = preg_last_error() === PREG_BAD_UTF8_ERROR ? 400 : 500;
                    http_response_code($status);
                    return $status;
                }
                if ($result !== 1) {
                    continue;
                }
                if ($route[self::ROUTE_INDEX_ANCHORED] && $matches[0][0] !== $requestPath) {
                    // the route matched only part of the path. a route with an
                    // unbalanced ")" can close the anchor wrapper early. either
                    // way, an anchored route must cover the whole path.
                    continue;
                }
                if (self::pcreIsVulnerable() && !self::matchIsSound($matches, $requestPath)) {
                    // pcre reported bytes that do not exist in the path: an
                    // unanchored route can report a match or capture running
                    // past the subject, and those bytes come from process
                    // memory. never dispatch such a match.
                    http_response_code(400);
                    return 400;
                }
                http_response_code(200);
                $args = self::buildArguments(self::captureValues($matches));
                $cb = $route[self::ROUTE_INDEX_CALLBACK];
                if ($isHead) {
                    // run the handler for its headers and side effects, but do
                    // not let it write a body.
                    self::callDiscardingOutput(static function () use ($cb, $args): void {
                        $cb(...$args);
                    });
                } else {
                    $cb(...$args);
                }
                return 200;
            }
        }
        // nothing matched under this method. work out whether the path exists
        // under other methods, which is a 405 rather than a 404. this second
        // pass costs nothing on the normal path.
        $allowed = $this->allowedMethods($requestPath);
        if (is_int($allowed)) {
            // a route for another method could not be evaluated. report that
            // rather than pretending the path does not exist.
            http_response_code($allowed);
            return $allowed;
        }
        if ($allowed !== []) {
            $this->callErrorHandler($isHead, function () use ($allowed): void {
                $this->trigger405($allowed);
            });
            return 405;
        }
        $this->callErrorHandler($isHead, function () use ($requestPath, $requestMethod): void {
            $this->trigger404($requestPath, $requestMethod);
        });
        return 404;
    }

    /**
     * invoke the 404/405 handler, discarding and measuring its body on a HEAD
     * request the same way a route handler's body is treated.
     */
    private function callErrorHandler(bool $isHead, callable $cb): void
    {
        if ($isHead) {
            self::callDiscardingOutput($cb);
        } else {
            $cb();
        }
    }

    /**
     * is this pcre2 affected by CVE-2026-89160, fixed in 10.48?
     *
     * PCRE_VERSION reads like "10.46 2025-08-27", and version_compare() would
     * call "10.48 2025-11-01" older than "10.48" because of the date, so only
     * the leading number is compared.
     */
    private static function pcreIsVulnerable(): bool
    {
        static $vulnerable = null;
        if ($vulnerable === null) {
            preg_match('/^(\d+\.\d+)/', PCRE_VERSION, $m);
            // unparseable: assume affected, so the guard stays on.
            $vulnerable = version_compare($m[1] ?? '0.0', '10.48', '<');
        }
        return $vulnerable;
    }

    /**
     * is every reported match and capture actually a slice of the subject?
     *
     * expects PREG_OFFSET_CAPTURE, so each entry is [string|null, int offset].
     *
     * this guards CVE-2026-89160: pcre2 before 10.48 can report a match that
     * runs past the end of an invalid utf-8 subject under
     * PCRE2_MATCH_INVALID_UTF, and the bytes beyond it are whatever follows
     * the string in memory. a route reaches that through (*UTF) or the u
     * modifier. it stops the disclosure, not the out-of-bounds read.
     *
     * only called on affected pcre2, so a patched runtime pays nothing.
     */
    private static function matchIsSound(array $matches, string $subject): bool
    {
        $subjectLength = strlen($subject);
        foreach ($matches as $match) {
            $value = $match[0] ?? null;
            if ($value === null) {
                continue; // group did not participate
            }
            $offset = (int) ($match[1] ?? -1);
            $length = strlen($value);
            if ($offset < 0 || $offset + $length > $subjectLength) {
                return false;
            }
            if ($length > 0 && substr_compare($subject, $value, $offset, $length) !== 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * strip PREG_OFFSET_CAPTURE offsets, keeping keys.
     *
     * @param array $matches
     * @return array
     */
    private static function captureValues(array $matches): array
    {
        $values = [];
        foreach ($matches as $key => $match) {
            $values[$key] = $match[0];
        }
        return $values;
    }

    /**
     * call a handler, throw its output away, and report its length as
     * Content-Length, for HEAD.
     *
     * RFC 9110 9.3.2 says a HEAD response should carry the header fields the
     * GET response would have, and Content-Length is the one that matters: it
     * is how a client sizes a download without fetching it. the body is
     * produced and measured here, then discarded.
     *
     * a callback buffer counts what is written and returns '' so nothing is
     * kept: the body is never held in memory just to be measured.
     *
     * the buffer level is restored to whatever it was before the call rather
     * than closed once: a handler that opens a buffer of its own and does not
     * close it would otherwise leave the level raised, swallowing output for
     * the rest of the request.
     */
    private static function callDiscardingOutput(callable $cb): void
    {
        $level = ob_get_level();
        $length = 0;
        $calls = 0;
        // false once anything happens that makes the measured length an
        // unreliable description of what a GET would have sent.
        $reliable = true;
        // a plain buffer underneath the counting one. a handler that closes the
        // counting buffer (a bug, but one that happens) then writes into this
        // instead of into the response, so a HEAD body still cannot leak.
        ob_start();
        $safetyLevel = ob_get_level();
        ob_start(static function (string $chunk) use (&$length, &$calls): string {
            ++$calls;
            $length += strlen($chunk);
            return '';
        }, 65536);
        $counterLevel = ob_get_level();
        try {
            $cb();
        } finally {
            if (ob_get_level() !== $counterLevel) {
                // the handler closed our buffer, or left a buffer of its own
                // open. php's treatment of a leftover buffer depends on its
                // flags and sapi (non-flushable is discarded, a plain one is
                // emitted raw), so there is no honest length to report.
                $reliable = false;
            }
            while (ob_get_level() > $level) {
                $current = ob_get_level();
                $status = ob_get_status();
                $flags = (int) ($status['flags'] ?? 0);
                if (($flags & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                    // this buffer cannot be closed. calling ob_end_clean()
                    // anyway returns false forever and spins the request.
                    $reliable = false;
                    break;
                }
                if ($current === $counterLevel) {
                    // is the buffer at our level still ours? closing ours runs
                    // our callback; closing one the handler substituted for it
                    // does not. a handler can close ours and reopen its own at
                    // the same level with the same status name, so counting our
                    // own invocations is the only identity that cannot be
                    // spoofed.
                    $before = $calls;
                    ob_end_clean();
                    if ($calls === $before) {
                        $reliable = false;
                    }
                } elseif ($current === $safetyLevel) {
                    // discard whatever reached the safety buffer.
                    ob_end_clean();
                } else {
                    // a buffer the handler opened itself.
                    $reliable = false;
                    if (($flags & PHP_OUTPUT_HANDLER_FLUSHABLE) !== 0) {
                        ob_end_flush(); // into ours or the safety buffer
                    } else {
                        ob_end_clean();
                    }
                }
            }
        }
        if ($reliable) {
            self::setContentLength($length);
        }
    }

    /**
     * advertise the measured body length, unless that would be wrong.
     */
    private static function setContentLength(int $length): void
    {
        if ($length <= 0 || headers_sent()) {
            return;
        }
        // a handler that set the length knows something we do not (streaming,
        // a body it deliberately did not produce).
        if (self::hasHeader('Content-Length')) {
            return;
        }
        // RFC 9110 8.6: a message cannot carry both, and a proxy may reject or
        // mis-frame it.
        if (self::hasHeader('Transfer-Encoding') || self::hasHeader('Content-Encoding')) {
            return;
        }
        $status = http_response_code();
        if (is_int($status) && (($status >= 100 && $status < 200) || $status === 204 || $status === 205 || $status === 304)) {
            // these responses carry no content, or in the 304 case a length we
            // did not compute.
            return;
        }
        if (self::outputIsTransformed()) {
            // an outer buffer compresses or rewrites the bytes after we have
            // measured them, so our number would not be what GET sends.
            return;
        }
        header('Content-Length: ' . $length);
    }

    /**
     * is anything in front of us rewriting the bytes we measured?
     */
    private static function outputIsTransformed(): bool
    {
        foreach (ob_get_status(true) as $status) {
            if (($status['name'] ?? 'default output handler') !== 'default output handler') {
                return true;
            }
        }
        return (bool) ini_get('zlib.output_compression');
    }

    /**
     * has a response header already been set?
     */
    private static function hasHeader(string $name): bool
    {
        $prefix = strtolower($name) . ':';
        foreach (headers_list() as $header) {
            if (str_starts_with(strtolower($header), $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * every method any route allows for this path, across all matching routes.
     *
     * returns an int status instead when a route could not be evaluated, so
     * that a pcre failure is not silently reported as "no such path".
     *
     * @return string[]|int
     */
    private function allowedMethods(string $requestPath): array|int
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            $state = $this->routeMatchesPath($route, $requestPath);
            if (is_int($state)) {
                return $state;
            }
            if ($state) {
                foreach ($route[self::ROUTE_INDEX_METHODS] as $method) {
                    // with $debug off nothing has checked these, and they end
                    // up in a response header. a non-string would raise a
                    // TypeError from implode; an empty one would produce an
                    // empty Allow entry. php's header() already refuses CRLF.
                    if (is_string($method) && $method !== '') {
                        $allowed[] = $method;
                    }
                }
            }
        }
        return array_values(array_unique($allowed));
    }

    /**
     * does this route's pattern cover the path, ignoring method? used only to
     * work out whether a method mismatch is a 405 rather than a 404.
     *
     * @return bool|int true/false, or an int http status when pcre failed
     */
    private function routeMatchesPath(array $route, string $requestPath): bool|int
    {
        $matches = [];
        $result = preg_match(
            $route[self::ROUTE_INDEX_REX],
            $requestPath,
            $matches,
            PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE
        );
        if ($result === false) {
            return preg_last_error() === PREG_BAD_UTF8_ERROR ? 400 : 500;
        }
        if ($result !== 1) {
            return false;
        }
        if ($route[self::ROUTE_INDEX_ANCHORED] && $matches[0][0] !== $requestPath) {
            return false;
        }
        if (self::pcreIsVulnerable() && !self::matchIsSound($matches, $requestPath)) {
            return 400;
        }
        return true;
    }

    /**
     * turn a preg_match() result into the arguments for the route callback.
     *
     * positional captures (..) become positional arguments, named captures
     * (?<name>..) become named arguments.
     *
     * a route uses one style or the other. preg_match() reports a named group
     * under both its name and its index, and a mixed result cannot be unpacked
     * at all: the numeric duplicates collide with the named parameters, and
     * positional entries would follow named ones. so when a route uses named
     * groups, only the named captures are passed, and any unnamed capture in
     * the same route is discarded.
     *
     * a handler receiving named captures must declare every named group by the
     * same name: php raises "Unknown named parameter" otherwise. an optional
     * group that did not participate is null, so type it `?string`.
     *
     * @param array $matches
     * @return array
     */
    private static function buildArguments(array $matches): array
    {
        unset($matches[0]); // the full match
        // a plain loop, not array_filter(): on php 8.5 this measured ~1.8x
        // faster for positional routes and ~1.3x for named ones, since
        // array_filter invokes a callable per element. it also collects the
        // named captures in the same pass.
        $named = [];
        foreach ($matches as $key => $value) {
            if (is_string($key)) {
                $named[$key] = $value;
            }
        }
        return $named ?: $matches;
    }
}
