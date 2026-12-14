# CHANGELOG

## Unreleased

### Security

- **Route match state leaked across `dispatch()` calls (H1).** The matched flag and the captured params were stored on the `Route` object, so a second `dispatch()` on the same `Klein` instance (long-running workers, tests) skipped the method check: 404, 405 and method-based guards no longer held. The state is now kept per `dispatch()` call.
- **XSS through control characters in `ServiceProvider::markdown()` links (H2).** A URL such as `"\x01javascript:..."` passed the scheme blocklist, and browsers strip the control character before parsing the scheme. Links whose URL contains a C0 control character or DEL are now dropped.
- **Script injection through the JSON-P prefix of `Response::json()` (H3).** A `?callback=` value could inject script. The prefix must now be a JavaScript identifier path (for example `cb` or `app.handlers.cb`), otherwise `json()` throws.
- **XSS through a `markdown()` arg used as a link URL.** The args were substituted after the link conversion, so with `markdown('[click](%s)', ['javascript:alert(1)'])` the URL never went through the scheme check of H2 and the output was a `javascript:` link. Each specifier is now replaced by a placeholder before the Markdown conversions, and the args are put in at the end. A link URL that comes from an arg is resolved inside the link conversion and goes through the same checks, whole: a `)` in the arg no longer ends the URL. An arg never reaches the Markdown patterns, so it cannot start bold, italic or a link, and it cannot add the URL of a template link (`'[click]%s'` with `'(https://...)'` stays text). `%c` is HTML-encoded too: before, `%c` with `60` gave a raw `<`.
- **Negated custom-regex routes (`!@...`) were not negated (H4).** The catch-all filter never rejected them, so a `!@^/admin` route ran on every URI, `/admin` included. They now apply the same negation rule as the other routes: they run only on the URIs that do not match the pattern. A namespaced `!@` pattern is compiled positive, so the negation is applied once.

### Fixes

- A `*` route inside `with()` now matches the namespace root and every path below it, as in upstream klein (H5). It is indexed as a catch-all and checked with its compiled regex, so the radix lookup of the other routes is unchanged. A trailing `/` of the namespace is ignored: with `with("/api/", ...)` the `*` route runs on `/api`, `/api/` and `/api/foo`, not on `/apifoo`, and with `with("/", ...)` it runs on every path.
- `Request::userAgent()` reads the normalized `User-Agent` header, with the legacy `USER_AGENT` key as fallback, and returns `''` when it is absent instead of throwing a `TypeError` (M6).
- `with()` restores the outer namespace in a `finally` block, so an exception thrown while mounting routes no longer leaves the namespace set for the routes registered after it (M7).
- `with()` loads a route file with `require` instead of `require_once`, so one route file can be mounted under several namespaces (M8).
- A custom regex route (`@...`) is now validated when it is compiled, like the other routes. An invalid pattern such as `@/foo(` throws `RoutePathCompilationException`; before, `preg_match()` failed and every dispatch ended in a `TypeError`, whatever the URI (M10).
- A literal backslash in a static path is escaped. Before, `/a\b` compiled to a word-boundary assertion and matched `/a`, never `/a\b` (M11). A static path is now escaped with `preg_quote()`, the `` ` `` regex delimiter included, and so are the literal parts of a dynamic path: a path with a `` ` `` gave an invalid regex before.
- `AbstractResponse::sendHeaders()` percent-encodes CR, LF and NUL in each header value (`%0D`, `%0A`, `%00`) and strips them from the header name. PHP refuses a header line with a line break, so a redirect URL built from user input could make the `Location` header disappear (M12). Encoding instead of stripping keeps a value such as `"/\n/evil.example"` a same-site path (`/%0A/evil.example`): stripped, it would become the protocol-relative URL `//evil.example`.
- `Response::file()` builds a safe `Content-Disposition` header: control characters are removed, `"` and `\` are escaped, and a non-ASCII name is sent in `filename*` (RFC 6266), with `_` for the non-ASCII bytes in `filename`. A plain printable ASCII name gives the same header as before (M13).
- `Request::isSecure()` returns `false` when `HTTPS` is `off` (as set by IIS); any other non-empty value still means HTTPS (M16).
- A custom validator may return a value of any type: every non-integer result is cast to `bool`. Before, the negation XOR threw a `TypeError` for a string, an array or an object, and truncated a float (`0.5` failed). Integer, boolean and `null` results behave as before (M18).
- A request whose path contains a NUL byte, raw or as `%00`, answers 400 before any route runs, so a NUL can no longer reach a named param (L19).
- `Request::id()` uses `random_bytes()` instead of `uniqid()`, which could be guessed. The formats are unchanged: 40 hex chars, or 13 with `id(false)` (L20). `id()` now declares `@throws Random\RandomException`, which `random_bytes()` throws only when the system has no secure random source; code analysed with checked exceptions must declare or catch it.
- `ServiceProvider::validateParam()` validates `null` when the param is an array (e.g. `?tags[]=a`), instead of the string `"Array"` with a warning (L23).
- `Request::query()` works when `QUERY_STRING` is not set; it threw a `TypeError` (L24).
- Two README examples used the positional forms `respond('/path', $cb)` and `respond($cb)`, which throw a `TypeError` in this fork. They now use named arguments (L25).
- A HEAD request dispatched with `DISPATCH_CAPTURE_AND_RETURN` returns an empty string and clears the response body, as it already sends no body in the other modes (L27). When the response is locked (the route or an `onError()` handler locked it) the body is kept, and the return value is still `''`.
- `Request::httpMethod()` reads the method override of a POST only from the `X-HTTP-Method-Override` header or from a `_method` POST or GET param, and accepts only a known HTTP method. Before, a cookie or a named route param called `_method` could change the method, and any string was accepted (M14).
- `Request::params()` and `param()` give cookies the lowest priority: a GET or POST param wins over a cookie with the same name. Before, a cookie overrode both (M15).
- `ServiceProvider::markdown()` substitutes its `$args` one specifier at a time. A `%` that is not a specifier (`"50% off"`) stays as text, and a specifier with no matching arg stays as text instead of throwing a `ValueError` (M17).
- When an `onError()` handler throws, the response code is set to 500 before the exception leaves `dispatch()`, unless a route locked the response. Before, a caller that sent the response anyway sent a 200 (L22). The same rule now covers every exception that leaves the error path: a `RoutePathCompilationException` also marks the response as a 500, and an unhandled exception on a locked response gives the `UnhandledException` instead of a `LockedResponseException` thrown while setting the 500. An exception thrown by an `onHttpError()` handler is not covered: it still leaves `dispatch()` with the HTTP error code.
- `Validator::isLen()` counts characters, not bytes: `"é"` has length 1. Before, `strlen()` counted 2 (L29).
- Response cookies carry a `SameSite` attribute, `Lax` by default, as a defense against CSRF. `Response::cookie()` and the `ResponseCookie` constructor take a new last argument (`$samesite`, `$same_site`): `"Lax"`, `"Strict"`, `"None"`, or `""` to send no attribute. `ResponseCookie` gets `getSameSite()` and `setSameSite()`. `sendCookies()` now calls `setcookie()` with its options array (L28).
- Two different routes with the same name throw `DuplicateRouteNameException` (an `OverflowException`) from `RouteCollection::prepareNamed()`, which `dispatch()` calls first. Before, the last route silently took the name, so `getPathFor()` built the path of the other route; both routes still dispatched (L21).
- The route path `"!*"` is refused at registration with an `InvalidArgumentException`. After the `!`, the `*` compiled to a literal asterisk that no URI equals, so the negation made the route run on every request, and it counted as a match, so an unknown URI answered 200 instead of 404. Every other negated path (`!/login`, `!/users/[i:id]`, `!@regex`) is unchanged (L26).
- `ServiceProvider::startSession()` returns the ID of a session that is already active. Before, it returned `false` unless it had started the session itself (L31). A session closed with `session_write_close()` keeps its ID but is not active: `startSession()` starts it again, and gives `""` if it cannot be started (for example after the headers were sent).

- Fixed false 404s caused by the radix index. Dispatch used only the bucket of the longest indexed literal prefix of the URI, even when none of its routes matched the path, so a route with a deeper literal prefix could hide a valid route with a shorter one. Example: with `GET /users/new` and `GET /users/[:name]/edit`, the URI `/users/new/edit` answered 404. `Klein::filterMatchingRoutes()` now walks the buckets from the longest prefix to the shortest (`RadixRouteIndex::findPossibleRoutesByPrefix()`) and stops at the first bucket that holds a route whose **path** matches. The HTTP method is checked only after that choice: a path match with another method still answers 405 with the `Allow` header, and the request is not handed to a shorter dynamic route that accepts the method.

### Behavior changes

- URIs that answered 404 only because of the bug now reach the route with the shorter prefix: they answer 200, or 405 when that route has another method.
- Plain negated routes such as `!/login` are now indexed as catch-all routes, like the negated custom-regex routes (`!@...`), so they are always checked: they fire on every URI except their own path, as in upstream klein. Before, a negated route was indexed under its literal path, so it was tested only when the radix lookup happened to pick a bucket containing it. It was skipped when another route matched in a deeper bucket, and it could itself stop the lookup and hide a valid shorter route: with `!/users/new` and `/users/[:name]/edit`, the URI `/users/new/edit` ran only the negated route. Review negated routes used as guards. Inside `with()` the negated path includes the namespace, so `!/admin` mounted on `/api` fires on every URI except `/api/admin`, outside `/api` too, as the namespaced `!@` routes already did. Before, it fired outside `/api` only on the URIs whose radix bucket held it (for example `/`), not on `/other/x`.
- A negated route that accepts the request method now turns a 405 into a 200 on the URIs where it fires (the request has a matching route), and `OPTIONS` then answers without the `Allow` header. A negated route restricted to other methods does not change the 405, because negated routes never add methods to `Allow`.
- `Klein` no longer calls `RadixRouteIndex::findPossibleRoutes()` during dispatch. The method is kept (it is part of `IndexInterface`) and returns the first bucket of `findPossibleRoutesByPrefix()`, but a subclass that overrides it no longer changes dispatch; override `findPossibleRoutesByPrefix()` instead.
- A 404 for a URI with a deep indexed prefix now tests the routes of the shorter buckets too, down to the root bucket. Each route is tested once: a shorter bucket also holds the routes of the longer ones, and the routes that already failed are skipped. Requests that match a route cost the same as before.
- The hardening fixes M10 to L27 change mostly malformed input. Valid input changes in three places: a non-ASCII or quoted `file()` name gets the new `Content-Disposition` (M13), `HTTPS=off` is no longer secure (M16), and `id()` values are no longer time-ordered (L20). A path with a NUL byte answers 400 (before: the matching route, or 404), and no route runs, `*` routes included. An invalid custom regex route throws `RoutePathCompilationException` instead of an `UnhandledException` wrapping a `TypeError`. HEAD with `DISPATCH_CAPTURE_AND_RETURN` returns `''` instead of the captured output.
- The fixes M14, M15, M17, L21, L22, L26, L28, L29 and L31 change valid behavior. Review the code that depends on them:
  - **Method override (M14).** The override still applies only to POST, and only when `httpMethod()` is called with `$allow_override = true`. The real header (`HTTP_X_HTTP_METHOD_OVERRIDE`) is now read; before, only the legacy `X_HTTP_METHOD_OVERRIDE` server key was. The header wins over `_method`, and a POST `_method` wins over a GET one. A `_method` cookie or named route param is ignored. A value that is not a known HTTP method (`PURGE`, `<script>`) keeps the request a POST; an invalid header does not fall back to `_method`. The value is still upper-cased, so `put` gives `PUT`.
  - **Param priority (M15).** The merge order of `params()` is now cookies, GET, POST, named params (the last one wins); it was GET, POST, cookies, named params. `param('x')` returns the GET or POST value when a cookie `x` also exists. A cookie alone is still returned. Read a cookie that must win with `$request->cookies()->get()`.
  - **`markdown()` args (M17).** Supported specifiers: `%s %d %u %f %F %e %E %g %G %x %X %o %b %c`, with an optional `n$` position, flags `-`, `+`, `0`, a width and a precision. `%%` still gives `%`. Custom padding (`%'*10s`) is not supported, because the template is HTML-escaped first; it stays as text. Args with string keys are used in order. With no args the string is not touched, as before. A template such as `**%s**` or `[%s](https://...)` renders as before. Each arg is formatted raw and HTML-encoded afterwards, so a width counts the characters of the arg: `%5s` with `&` gives `    &amp;` (before: `&amp;`). A link URL that comes from an arg is checked whole (see Security), so an arg URL with a quote or a space now gives the plain link text. When a template has args, write a literal `%` as `%%`, percent-encoded URLs included: in `https://a.com/a%20b`, `%20b` is a valid specifier and takes an arg.
  - **`onError()` rethrow (L22).** The exception thrown by the handler still leaves `dispatch()` unchanged, so an outer handler can render it. Only the response code changes, to 500, when the response is not locked. A `RoutePathCompilationException` now leaves a 500 response too.
  - **Duplicate route names (L21).** An app that gives the same name to two different routes now fails on the first `dispatch()` (or `prepareNamed()`) with `DuplicateRouteNameException`, whose message names both paths. Rename one of the routes. Routes without a name are not affected, and adding the same `Route` instance twice is still allowed. A route file mounted with `with()` under two namespaces now runs once per mount (M8), so a fixed name in it gives two routes with that name and the first `dispatch()` throws, for every URI. Before, the second mount registered no route at all. Give each mount its own names, for example by building the name from the namespace.
  - **`"!*"` route (L26).** Registering it now throws. It ran on every request; use `"*"` for that.
  - **Cookie `SameSite` (L28).** Every cookie set through `Response::cookie()` or `cookies()->set()` is now sent with `SameSite=Lax`: the browser no longer sends it on cross-site subrequests and cross-site POSTs, only on top-level navigations. Pass `samesite: 'None'` (with `secure: true`, which browsers require) for a cookie that must be sent cross-site, or `samesite: ''` to send no attribute as before.
  - **`startSession()` (L31).** With a session already active it returns the session ID instead of `false`. A session closed for writing is started again before its ID is returned. Code that read `false` as "no session" now gets the ID.
  - **`isLen()` (L29).** Length is counted in UTF-8 characters with `mb_strlen()`. A multibyte string that passed a byte limit can now be shorter than the minimum, and one that failed the maximum can now pass.

### Deprecations

- `Route::setRouteMatchedAgainstUri()`, `Route::routeMatchedAgainstUri()` and `Route::getRegexMatchingParams()` are deprecated. The dispatcher no longer reads them, because the match state is now kept per `dispatch()` call (H1). They are kept for backward compatibility.

### CI/CD

- Added Infection mutation testing as a `mutation` job after the tests (PHP 8.3, Xdebug). Pull requests mutate only the changed lines and require MSI >= 80; pushes to `master` mutate the whole `src/` and require MSI >= 84. The report is uploaded as the `mutation-report` artifact. Run it locally with `XDEBUG_MODE=coverage ./vendor/bin/infection --threads=max`.
- Added tests that pin the observable behavior exposed by escaped mutants (dispatch, errors, request, response, `markdown()`, validator). MSI on `src/` went from 79.39% to 85.24%.

### Dependencies

- Raised `squizlabs/php_codesniffer` to `^4.0.4`: 4.0.1 is affected by CVE-2026-67434 (GHSA-hmqg-cxww-wqhq, OS command injection, fixed in 4.0.2).
- Added `ext-mbstring` to `require`: `Validator::isLen()` uses `mb_strlen()` (L29).

## 3.3.1

### Fixes

- Restored the original klein.php route dispatch order: matched routes now execute in **registration order**, so a catch-all route (`respond()` with no method/path, or `'*'`) registered before concrete routes runs first again. The radix index surfaced concrete (tree) routes before catch-all routes, which inverted the classic middleware / before-hook contract (a first-registered handler no longer ran first). Fixed by sorting the matched routes by their insertion sequence (`routeRegistrationOrder`) in `Klein::filterMatchingRoutes()`; radix pruning is preserved, so the sort is `O(k log k)` over the matched routes only.
- Added regression tests covering a catch-all route registered both **before** and **after** a concrete route, and reverted two HEAD-method tests whose expected output had been altered to mask the ordering change.

## 3.3.0

### Security

- Hardened `ServiceProvider::markdown()` against XSS injection: input strings are now HTML-escaped before Markdown conversion, dangerous URL schemes (`javascript:`, `data:`, `vbscript:`) are blocked in links, and `rel="noopener noreferrer"` is added to all generated anchor tags.

### Features

- Full PHPStan level 8 compliance across the entire codebase (production and tests), including checked exception annotations (`@throws`).
- Migrated CI from Travis CI to GitHub Actions with parallel PHP 8.3/8.4 matrix, SonarCloud integration, and code coverage reporting.

### Fixes

- Removed `ext-xdebug` from `composer.json` `require-dev` to fix CI failures on PHP 8.4 (xdebug is a runtime tool, not a dependency).
- Fixed PHP 8.4 deprecation: explicit nullable type for implicitly nullable parameters.

### CI/CD

- Migrated from Travis CI to GitHub Actions.
- Updated all GitHub Actions to latest Node.js 24-compatible versions (`checkout@v6`, `cache@v5`, `upload-artifact@v7`, `download-artifact@v8`, `sonarqube-scan-action@v8`).
- Added SonarCloud analysis as a dedicated post-test job.

### Refactoring

- Added `@throws` PHPDoc annotations to all production and test methods for PHPStan checked exception compliance.
- Replaced `assertTrue($x instanceof Y)` with `assertInstanceOf()` across all test files.
- Added proper return types, parameter types, and PHPDoc type annotations to all test methods and helpers.

## 3.2.3

### Features

- Added abstract `json()` method to `AbstractResponse` class, enforcing a consistent JSON response contract across all response implementations.
- Added `declare(strict_types=1)` to all source files for improved type safety.
- Resolved all PHPStan static analysis errors across the codebase.

### Refactoring

- Refactored tests and benchmarks with updated namespaces and structural improvements.

### Documentation

- Added routing architecture technical documentation (`docs/routing-architecture.md`).
- Updated Packagist badge link in `README.md`.

## 3.2.0

### Features

- Lightning fast routing! From **100x to 1000x** faster dispatch. Big performance improvements for large route collections with radix Tree routing. [Benchmarks](BENCHMARKS.md)
- 100% Code Coverage
- Breaking changes, see [UPGRADING.md](UPGRADING.md)

## 3.1.0

### Features

- Support for PHP 8.3
- Dropped support for previous PHP versions
- Updated PHPUnit to version 12

## 3.0.0

### Features

- Support for PHP >= 8.1
- Dropped support for previous PHP versions
- Removed the "magical" way of inputting mask in DataCollections in favor of PHP 8 named arguments.
- Removed use of 404/405 "routes" (deprecated in previous versions). Use `$klein->onHttpError()` instead.
- Removed "magical" callback behavior in favor of PHP 8.3 named arguments. Now the function accepts an optional string path as the first parameter and a NOT optional callback.
- Removed "magical" markdown behavior. Now the function accepts a string and an optional array of values.
- Removed "magical" markdown behavior. Now the function accepts a string and an optional array of values.
- Removed "magical" behavior of `ServiceProvider::flash()` method. Now the function accepts a string and an optional array of values.
- Updated PHPUnit to version 10

## 2.1.2

### Features

- PHP 7 `Throwable`s will now properly be caught and sent up the exception handling chain.
- Expanded compatibility with other exception types in some method signatures

### Bug fixes

- Broad exception catch statements will now properly handle PHP 7 `Throwable` types


## 2.1.1

### Features

- Header keys are now normalized, by default, to their canonical MIME format for consistency
- Header key normalization is now customizable
- Internal callback data-structures were moved from arrays to more appropriate SplQueue and SplStack instances, providing performance and memory footprint improvements
- The PHPUnit version used for tests has been updated for HHVM compatibility
- PHP 7.0 and HHVM compatibility!

### Bug fixes

- A few internal property/attribute names have been updated for consistency
- An iteration bug effecting tests run under certain HHVM runtime versions has been fixed
- The README document has been updated to fix a few errors
- The `file()` method in the `Response` class has been updated to fix an issue found when run under PHP-FPM
- The `file()` method in the `Response` class will no longer send the `Content-Length` header when the response has been chunked, to comply with the HTTP requirements defined in RFC 2616
- References to the old https://github.com/chriso/klein.php repository URL have been updated to the new repository URL home of Klein: https://github.com/klein/klein.php
- Tests were updated to pass under an expanded number of PHP runtime versions and configurations
- A potential output buffer stack miss-handling in the dispatch process has been fixed


## 2.1.0

### Features

- New exception and helper methods to help control the dispatch flow
- New `abort()` method to allow stopping the routing process and returning a response code
- Routes are now instances of a new `Route` class, instead of just being a set of meta properties and a callback
- Routes are now stored in a `RouteCollection` class, which extends the `DataCollection` class
- New `keys()` and `clear()` methods for the `DataCollection` class
- Added the capability of reverse routing!
- Now allowing for route callbacks to change the response object by returning a new ApiResponse instance
- New "slug" type for route param matching
- New `isEmpty()` and `cloneEmpty()` methods for the `DataCollection` class
- The `$matched` route callback parameter is now an instance of a `RouteCollection`, instead of just an integer
- Route callbacks are now passed the Klein instance for easier closure/class-scope use
- Regular expression routing is now more accurate and will match more special characters in a similar way to Sinatra
- Routes are now built with a dependency injected `AbstractRouteFactory` instance, allowing the building of routes to be customized more easily
- New `options()` and `head()` alias methods for matching OPTIONS and HEAD requests respectively
- The `Response` class has been abstracted into an `AbstractResponse` and a separate `Response` class for cleaner 3rd-party extension
- New "after dispatch" callbacks can be registered for firing a series of callbacks after the dispatch loop has completed
- New `patch()` alias method for matching PATCH requests
- New HTTP error handling via exceptions and callback registration for a more direct (and less magical) API for controlling HTTP errors
- The `escape()` method in the `ServiceProvider` class now allows for the passing of entity escaping flags
- Route regular expressions are now validated and provide helpful errors upon a validation failure
- Routes can now contain an empty string path
- The composer autoloader is now compatible with the PSR-4 standard.
- Regular expression compilation performance has been improved
- 100% Code Coverage

### Bug fixes

- The README document has been updated to fix a few typos and inconsistencies
- Route params are now properly URL decoded
- 404/405 routes now properly set the appropriate status code automatically
- Silencing the locked response exceptions as the behavior is designed to be transparent/automatic
- Allow route callables to be an array suitable for `call_user_func()` callable behavior
- More proper handling for 404's that also call the 404 error handlers
- The `file()` and `json()` methods in the `Response` class no longer override system-configured time processing limits
- Now checking if the output buffer is open before attempting to close it
- The methods matched counter (`$methods_matched`) is now much more accurate, not counting methods that shouldn't have been considered matches
- Various PHPdoc inaccuracies and inconsistencies have been fixed
- Regular expressions are now quoted during compilation in a much safer manner
- The PHPdoc tags have been updated to use the more modern syntax
