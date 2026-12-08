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
request target with the query string removed. the first matching route wins, so
register specific routes before catch-alls.

the path is **not normalized and not decoded**. `%2F` stays `%2F`, a trailing
`/` stays significant. that is the difference from bramus/router, which trims
them before matching. `getRequestPath()` returns the matched path; read
`$_SERVER['REQUEST_URI']` for the raw target.

a route is anchored for you as `#^(?:...)\z#`, so it has to cover the whole
path. `\z` rather than `$`, because `$` also matches before a trailing
newline. the wrapper is non-capturing, so a top-level alternation stays
anchored and your groups keep their numbering.

```
// positional captures become positional arguments
$router->get('/user/(\d+)/([^/]+)?', function ($id, $name) { /* ... */ });

// named captures become named arguments
$router->get('/user/(?<id>\d+)/(?<name>[^/]+)?', function ($id, $name) { /* ... */ });
```

captures are always **strings**; an optional group that did not participate is
`null`. type them `string` / `?string`. a route uses positional captures or
named ones, not both: with any named group, only the named ones are passed.

`matchRawRex()` takes a pattern exactly as given, with your own delimiters and
anchors, and without the whole-path requirement. use it for `\K`, for
`(?#...)`/`(?x)` comments or a literal `#` in a pattern (since `#` is the
delimiter), and for a leading verb like `(*UTF)`:

```
$router->matchRawRex('GET', '#(*UTF)^/\p{L}+\z#', function ($name) { /* ... */ });
```

# 404 and 405

no route matched is a 404; the path matched but not the method is a 405 with an
`Allow` header (RFC 9110 15.5.6). both handlers are optional:

```
$router->set404(function (string $path, string $method) { /* ... */ });
$router->set405(function (array $allowed) { /* ... */ });
```

`HEAD` is served by an explicit `HEAD` route, or by the `GET` route with the
body measured into `Content-Length` and discarded. `Allow` lists `HEAD`
wherever it lists `GET`. set `$headFallsBackToGet = false` to require an
explicit `HEAD` route; `Allow` then stops advertising it. a handler must not
close output buffers it did not open, or the length is dropped as unknowable.

`OPTIONS` has no special handling: register an `OPTIONS` route, or it is a 405.

# run()

`run()` returns the status it decided on:

| status | when |
| --- | --- |
| `200` | a route matched |
| `404` | the 404 handler ran |
| `405` | the path exists, not for this method |
| `400` | unusable request: empty/absent/unparseable target, missing method, or a path a `u`-mode route cannot decode |
| `500` | pcre failed (the backtrack or jit limit) |

a pcre failure never falls through to a later route and does not call the 404
handler, so a broken route cannot be silently shadowed by a catch-all.

the return value is the router's decision, not the final response: a handler can
set its own status afterwards.

# debug mode

```
$router->debug = true;
```

compiles each route and checks the method when it is registered, so a typo
fails there instead of on the request that reaches it. off by default, because
registration runs on every request.

# upgrading from 1.x

- `$ignoreGetParams` is gone; the query string is always removed before
  matching. delete any line setting it. read `$_GET` for query data.
- `getRequestUri()` is gone; `getRequestPath()` returns the matched path.
- routes must cover the whole path; a partial match no longer matches. if you
  relied on a prefix match, append `[\s\S]*` to the route (`/admin` becomes
  `/admin[\s\S]*`). `.*` will not do: it stops at a newline, and a path
  containing one would then fall short.
- a method mismatch is `405` with `Allow`, not `404`.
- `HEAD` is answered by the `GET` route, with the body discarded.
- captures are always strings and optional groups are `null`.
- `run()` returns `int` instead of `void`.
- a broken regex is a `500` rather than a silent 404, and no longer falls
  through; with `$debug` it throws at registration.
- an unusable request target or missing method is `400`, not `404`.
- php >=8.2 is required.
