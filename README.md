# phprouter
[![tests](https://github.com/divinity76/phprouter/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/divinity76/phprouter/actions/workflows/tests.yml)

php router
api inspried by https://github.com/bramus/router
but this router is not affected by https://github.com/bramus/router/issues/137 ... which is why i made this router

# installation
the router is just a standalone .php file, you can just copypaste it. 

another alternative is to use composer:
```
composer require 'divinity76/phprouter'
```

requires PHP 8.2 or newer.

# usage

```
<?php
require_once(__DIR__ . '/vendor/autoload.php');
$router = new \Divinity76\Phprouter\Phprouter();
$router->get('/test', function() {
    echo 'test GET page';
});
$router->post("/test",function(){
    echo "test POST page";
});
$router->match("PATCH",'/user/(\d+)/([^/]+)?',function(string $user_id, ?string $user_name_supplied){
    echo "you accessed user #" . htmlentities($user_id)
        . ", you think his name is " . htmlentities($user_name_supplied ?? 'unknown') . "...";
});
$router->set404(function(string $path, string $method){
    echo "404 not found: ".htmlentities($path);
});
$router->run();
```

# matching

routes are regular expressions, matched against the request **path**: the
request target with the query string removed. `GET /test?x=1` matches the route
`/test`; the query string is still available to the handler through `$_GET`.
the first route that matches wins, so register specific routes before
catch-alls.

for origin-form targets (the practically universal case) the path is **not
normalized and not decoded**. `%2F` stays `%2F`, a trailing `/` stays
significant, and `/foo` and `/foo%2F` are different paths. that is the
difference from bramus/router, which trims them before matching. absolute-form
targets (proxy-style) are parsed as uris instead, and are not byte-preserving.

`getRequestPath()` returns the path that routes are matched against. there is no
accessor for the raw target: read `$_SERVER['REQUEST_URI']` directly if you need
the query string. the 404 handler receives the path and the method.

routes are anchored for you: a route is wrapped as `#^(?:...)\z#`, so it has
to match the whole path and nothing else. `\z` is used rather than `$`,
because `$` also matches before a trailing newline. the wrapper is
non-capturing, so a top-level alternation stays anchored and your own capture
groups and backreferences keep their numbering.

an anchored route must match the whole path, so constructs that end the match
early or move where it appears to start do not do what you might expect: `\K`
shifts the reported start, and `(*ACCEPT)` ends the match early, and either way
the route only matches when the reported match covers the entire path. use
`matchRawRex()` for anything like that. it takes the pattern exactly as given,
with your own delimiters and anchors, and does not require whole-path coverage.

`#` is the regex delimiter, so it cannot appear unescaped in a route. that
rules out `(?#comment)`, `(?x)` mode comments and a literal `#` in the
pattern; use `matchRawRex()` with a delimiter of your own if you need one of
those. a `#` in the request path is unaffected, since the delimiter is only
about the pattern.

a leading pcre verb such as `(*UTF)` or `(*UCP)` is not supported through
`get()`/`match()`: pcre wants it before everything else, and putting it there
would mean the router parsing your pattern. write the anchored pattern yourself
and pass it to `matchRawRex()`, which accepts any delimiter:

```
$router->matchRawRex('GET', '#(*UTF)^/\p{L}+\z#', function ($name) { /* ... */ });
```

`(*UCP)` additionally makes `\w`, `\d` and `\s` unicode-aware.

if pcre refuses to evaluate a route (the backtrack or jit limit), `run()` sets
500 and returns. a path whose bytes a `u`-mode route cannot decode is 400
instead; that needs the `u` modifier, so it applies to `matchRawRex()` patterns
rather than to `(*UTF)` routes, and a byte-oriented route accepts those bytes
and matches normally. in either error case the request does not fall through to
a later route and the 404 handler is not called: this is a bug in a route rather
than a request that matched nothing, so the application's own error handling is
expected to take over. note that a limit failure produces no php warning of its
own.

`run()` returns the status it decided on: `200` when a route matched, `404`
when the 404 handler ran, `405` when the path exists but not for this method,
`400` for an unusable request (empty target, missing method, unparseable
target, or a path a `u`-mode route could not decode), `500` when pcre failed.
so if you want to handle the error cases yourself:

```
$status = $router->run();
if ($status === 405) {
    // the Allow header is already set
}
if ($status === 400 || $status === 500) {
    // your own error page
}
```

that is the router's decision, not necessarily the final response code: a
handler is free to set something else after a match.

# 404 and 405

a request whose path matches no route is a 404. the 404 handler is optional and
receives the path and the method:

```
$router->set404(function (string $path, string $method) { /* ... */ });
```

a request whose path matches a route but whose method does not is a 405, with
an `Allow` header listing the methods that path does answer, as RFC 9110
requires. the 405 handler is optional and receives the allowed methods:

```
$router->set405(function (array $allowed) { /* ... */ });
```

`HEAD` is served by an explicit `HEAD` route if one exists, and by the `GET`
route otherwise. the handler runs, its output is measured into
`Content-Length` and then discarded, so the headers are what `GET` would have
sent and the body is empty. the 404 and 405 handlers are treated the same way.
a `Content-Length` the handler sets itself is kept.

for that to work, a handler must not close output buffers it did not open. the
router notices when it happens (and never lets the body through), but it cannot
then know what `GET` would have sent, so no `Content-Length` is claimed.

`Content-Length` is only added when it would be true: not when the handler set
`Transfer-Encoding` or `Content-Encoding`, not on a 1xx, 204, 205 or 304
response, not when an outer output buffer or `zlib.output_compression`
transforms the bytes after they are measured, and not when the handler leaves
an output buffer of its own open, since php`s treatment of that depends on the
buffer flags and the sapi.

by default `Allow` lists `HEAD` wherever it lists `GET`. if a `GET` handler
must not run for a `HEAD` request (side effects, an expensive render, an audit
log), turn the fallback off:

```
$router->headFallsBackToGet = false;
```

`HEAD` then has to be registered explicitly, and `Allow` stops advertising it.
this is a deliberate departure from RFC 9110 9.1, which expects a server that
answers `GET` to answer `HEAD` too, so only turn it off when the handler really
cannot be run twice.

`OPTIONS` has no special handling, so it is either answered by an `OPTIONS`
route you register or it is a 405 naming the methods that path does answer.

capture groups are passed to the handler as arguments:

```
// positional captures become positional arguments
$router->get('/user/(\d+)/([^/]+)?', function ($id, $name) { /* ... */ });

// named captures become named arguments
$router->get('/user/(?<id>\d+)/(?<name>[^/]+)?', function ($id, $name) { /* ... */ });
```

captures are always **strings**, and an optional group that did not participate
is passed as `null`, so the handler always receives one argument per group.
type them `string` / `?string`, not `int`. with named groups, the handler must
declare every group by the same name, or php raises "Unknown named parameter".

a route uses positional captures or named captures, not both: when it has any
named group, only the named captures are passed and unnamed captures in the
same route are discarded. php cannot unpack the mixed result anyway, since
`preg_match()` reports a named group under both its name and its index.

# debug mode

```
$router->debug = true;
```

with it on, every route is checked as it is registered: the methods have to be a
list of http tokens and the regex has to compile, so a typo fails right there
instead of on whichever request reaches it.

it is off by default because php has no shared process: the code that registers
routes runs again on every request, so those checks would be paid for on every
request. the compile check alone measured about 9 us per request across 50
routes here, against roughly 0.2 us for a method check.

leaving it off does not make a bad route silent. a mistyped method simply never
matches, and a regex that does not compile is a 500 on the request that reaches
it, with the pcre warning in the log.

# upgrading from 1.x

- `$ignoreGetParams` is gone. the query string was never part of the path, so
  it is now always removed before matching; the flag only ever existed to opt
  into that. delete any line setting it. if you matched query strings in your
  route regexes, read `$_GET` in the handler instead.
- `getRequestUri()` is gone; `getRequestPath()` returns the path that is
  matched. read `$_SERVER['REQUEST_URI']` if you need the raw target.
- routes now require a whole-path match, and a route that matches only part of
  the path no longer matches.
- a route with a broken regex throws `InvalidArgumentException` at
  registration instead of silently 404ing on every request, when `$debug` is
  on (see below).
- a match that reports bytes outside the request path is refused with 400
  instead of being dispatched. this guards an out-of-bounds read around
  CVE-2026-89160: in utf mode pcre2 takes a sequence length from the lead byte
  and can consume more bytes than the subject has, returning whatever follows
  it in memory. there is no version check, because a distro can backport the
  fix without changing `PCRE_VERSION`.
- if pcre fails on a request, the response is 500 (or 400 for invalid utf-8)
  rather than 404, and the request does not fall through to a broader route.
- an empty request target, an absent one, a target that is not origin-form or
  absolute-form, or a missing request method is now 400, not 404.
- an invalid method token (an empty string from `'GET|'`, or a non-string)
  throws `InvalidArgumentException` at registration when `$debug` is on.
- a request whose path matches but whose method does not is now `405` with an
  `Allow` header, instead of `404`.
- `HEAD` is answered by the `GET` route, with the body discarded.
- `run()` now returns the status it decided on instead of `void`.
- the 404 handler receives `(string $path, string $method)`; add
  `set405()` if you want to render 405s yourself.
- php 8.2 is required.
