<?php
/**
 * Klein (klein.php) - A fast & flexible router for PHP
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/klein/klein.php
 * @license         MIT
 */

declare(strict_types=1);

namespace Klein;

use Klein\DataCollection\RouteCollection;
use Klein\Exceptions\DispatchHaltedException;
use Klein\Exceptions\HttpException;
use Klein\Exceptions\HttpExceptionInterface;
use Klein\Exceptions\InvalidCallableException;
use Klein\Exceptions\LockedResponseException;
use Klein\Exceptions\RoutePathCompilationException;
use Klein\Exceptions\UnhandledException;
use Klein\Routes\Route;
use Klein\Routes\RouteFactory;
use Klein\Routes\RouteRegexCompiler;
use Klein\Tree\RadixRouteIndex;
use InvalidArgumentException;
use OutOfBoundsException;
use RuntimeException;
use SplQueue;
use SplStack;
use Throwable;

/**
 * Klein
 *
 * Main Klein router class
 */
class Klein
{

    /**
     * Class constants
     */

    /**
     * Dispatch route output handling
     *
     * Don't capture anything. Behave as normal.
     *
     * @type int
     */
    public const int DISPATCH_NO_CAPTURE = 0;

    /**
     * Dispatch route output handling
     *
     * Capture all output and return it from dispatch
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_RETURN = 1;

    /**
     * Dispatch route output handling
     *
     * Capture all output and replace the response body with it
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_REPLACE = 2;

    /**
     * Dispatch route output handling
     *
     * Capture all output and prepend it to the response body
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_PREPEND = 3;

    /**
     * Dispatch route output handling
     *
     * Capture all output and append it to the response body
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_APPEND = 4;


    /**
     * Class properties
     */

    /**
     * Collection of the routes to match on dispatch
     *
     * @type RouteCollection
     */
    private RouteCollection $routes;

    /**
     * The Route factory object responsible for creating Route instances
     *
     * @type AbstractRouteFactory
     */
    private AbstractRouteFactory $routeFactory;

    /**
     * A stack of error callback callables
     *
     * @var SplStack<callable|string>
     */
    private SplStack $errorCallbacks;

    /**
     * A stack of HTTP error callback callables
     *
     * @var SplStack<callable>
     */
    private SplStack $httpErrorCallbacks;

    /**
     * A queue of callbacks to call after processing the dispatch loop
     * and before the response is sent
     *
     * @var SplQueue<callable|string>
     */
    private SplQueue $afterFilterCallbacks;

    /**
     * The output buffer level used by the dispatch process
     *
     * @type int
     */
    private int $outputBufferLevel;


    /**
     * Route objects
     */

    /**
     * The Request object passed to each matched route
     *
     * @type Request
     */
    private Request $request;

    /**
     * The Response object passed to each matched route
     *
     * @type AbstractResponse
     */
    private AbstractResponse $response;

    /**
     * The service provider object passed to each matched route
     *
     * @type ServiceProvider
     */
    private ServiceProvider $service;

    /**
     * A generic variable passed to each matched route
     *
     * @type mixed
     */
    private mixed $app;

    private RadixRouteIndex $radixRouteIndex;

    /**
     * Registration order (insertion sequence) of each route, keyed by
     * spl_object_hash(). Matched routes are dispatched in this order so that a
     * catch-all respond() registered before concrete routes still runs first —
     * the original klein.php behaviour. The radix index alone surfaces concrete
     * (tree) routes before catch-alls, which would otherwise invert the order.
     *
     * @var array<string, int>
     */
    private array $routeRegistrationOrder = [];

    /**
     * Methods
     */

    /**
     * Constructor
     *
     * Create a new Klein instance with optionally injected dependencies
     * This DI allows for easy testing, object mocking, or class extension
     *
     * @param ServiceProvider|null $service Service provider object responsible for utilitarian behaviors
     * @param App|null $app An object passed to each route callback, defaults to an App instance
     * @param RouteCollection|null $routes Collection object responsible for containing all route instances
     * @param AbstractRouteFactory|null $routeFactory A factory class responsible for creating Route instances
     * @throws InvalidArgumentException
     */
    public function __construct(
        ?ServiceProvider $service = null,
        ?App $app = null,
        ?RouteCollection $routes = null,
        ?AbstractRouteFactory $routeFactory = null,
        ?RadixRouteIndex $radixRouteIndex = null,
    ) {
        // Instantiate and fall back to defaults
        $this->service = $service ?: new ServiceProvider();
        $this->app = $app ?: new App();
        $this->routes = $routes ?: new RouteCollection();
        $this->routeFactory = $routeFactory ?: new RouteFactory();

        $this->errorCallbacks = new SplStack();
        $this->httpErrorCallbacks = new SplStack();
        $this->afterFilterCallbacks = new SplQueue();

        $this->radixRouteIndex = $radixRouteIndex ?: new RadixRouteIndex();
    }

    /**
     * Returns the route's collection object
     *
     * @return RouteCollection
     */
    public function routes(): RouteCollection
    {
        return $this->routes;
    }

    /**
     * Returns the request object
     *
     * @return Request
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * Returns the response object
     *
     * @return AbstractResponse
     */
    public function response(): AbstractResponse
    {
        return $this->response;
    }

    /**
     * Returns the service object
     *
     * @return ServiceProvider
     */
    public function service(): ServiceProvider
    {
        return $this->service;
    }

    /**
     * Returns the app object
     *
     * @return App
     */
    public function app(): App
    {
        return $this->app;
    }

    /**
     * Add a new route to be matched on dispatch
     *
     * Essentially, this method is a standard "Route" builder/factory,
     * allowing a loose argument format and a standard way of creating
     * Route instances
     *
     * This method takes its arguments in a very loose format
     * The only "required" parameter is the callback (which is very strange considering the argument definition order)
     *
     * <code>
     * $router = new Klein();
     *
     * $router->respond( function() {
     *     echo 'this works';
     * });
     * $router->respond('/endpoint', function() {
     *     echo 'this also works';
     * });
     * $router->respond('POST', '/endpoint', function() {
     *     echo 'this also works!!!!';
     * });
     * </code>
     *
     * @param string|string[]|null $method HTTP Method to match
     * @param string|null $path Route URI path to match
     * @param callable|null $callback Callable callback method to execute on route match
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    public function respond(string|array|null $method = null, ?string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        $route = $this->routeFactory->build($callback, $path ?? '*', $method);
        $this->routes->add($route);

        $this->radixRouteIndex->addRoute($route);
        $this->routeRegistrationOrder[spl_object_hash($route)] = count($this->routeRegistrationOrder);

        return $route;
    }

    /**
     * Collect a set of routes under a common namespace
     *
     * The routes may be passed in as either a callable (which holds the route definitions),
     * or as a string of a filename, of which to "include" under the Klein router scope
     *
     * <code>
     * $router = new Klein();
     *
     * $router->with('/users', function($router) {
     *     $router->respond('/', function() {
     *         // do something interesting
     *     });
     *     $router->respond('/[i:id]', function() {
     *         // do something different
     *     });
     * });
     *
     * $router->with('/cars', __DIR__ . '/routes/cars.php');
     * </code>
     *
     * @param string $namespace The namespace under which to collect the routes
     * @param callable|string $routes The defined routes callable or filename to collect under the namespace
     *
     * @return void
     */
    public function with(string $namespace, callable|string $routes): void
    {
        $previous = $this->routeFactory->getNamespace();

        $this->routeFactory->appendNamespace($namespace);

        try {
            if (is_callable($routes)) {
                call_user_func($routes, $this);
            } else {
                // Plain "require": the same route file may legitimately be mounted under
                // several namespaces. "require_once" would silently skip every mount but the first.
                require $routes; // NOSONAR php:S2003: plain "require" is intended (M8), see above
            }
        } finally {
            // Always restore the outer namespace, even when the route block throws;
            // otherwise later registrations would silently inherit the wrong prefix.
            $this->routeFactory->setNamespace($previous);
        }
    }

    /**
     * Dispatch the request to the appropriate route(s)
     *
     * Dispatch with optionally injected dependencies
     * This DI allows for easy testing, object mocking, or class extension
     *
     * @param Request|null $request The request to give it to each callback
     * @param AbstractResponse|null $response The response object to give to each callback
     * @param boolean $send_response Whether to "send" the response after the last route has been matched
     * @param int $capture Specify a DISPATCH_* constant to change the output capturing behavior
     *
     * @return void|string
     * @throws Throwable
     */
    public function dispatch(
        ?Request $request = null,
        ?AbstractResponse $response = null,
        bool $send_response = true,
        int $capture = self::DISPATCH_NO_CAPTURE
    ) {
        // Set/Initialize our objects to be sent in each callback
        $this->request = $request ?: Request::createFromGlobals();
        $this->response = $response ?: new Response();

        // Access the current Request object, get its "named parameters" collection,
        // and replace its internal attributes with an empty array (i.e., clear/reset them).
        // paramsNamed() returns a DataCollection;
        // replace([]) sets its attributes to [] and returns the same collection.
        $this->request->paramsNamed()->replace();

        // Bind our objects to our service
        $this->service->bind($this->request, $this->response);

        // Prepare any named routes
        $this->routes->prepareNamed();

        // Grab some data from the request
        $uri = $this->request->pathname();

        /** @var string $requestMethod */
        /** @type string $requestMethod */
        $requestMethod = $this->request->httpMethod();

        // Set up some variables for matching
        $skipRemaining = 0;
        $matched = $this->routes->cloneEmpty(); // Get a clone of the route's collection, as it may have been injected
        $matchedMethods = [];

        // Start output buffering
        ob_start();
        $this->outputBufferLevel = ob_get_level();

        // Per-dispatch match state: route hash => captured regex params.
        // Kept local to this call so that no match result can survive into a later
        // dispatch (long-running workers reuse the same Klein instance).
        $matchedParams = [];

        try {
            // A NUL byte (raw or "%00") has no use in a path, and once decoded into a named param
            // it can truncate the value in C-based sinks (file system, some DB drivers).
            // Reject the request before any route runs.
            if (str_contains($uri, "\0") || str_contains($uri, '%00')) {
                throw HttpException::createFromCode(400);
            }

            $routes = $this->filterMatchingRoutes($uri, $requestMethod, $matchedParams);

            foreach ($routes as $route) {
                // Are we skipping any matches?
                if ($skipRemaining > 0) {
                    $skipRemaining--;
                    continue;
                }

                // The route matched both path (negation already applied) and method in this dispatch.
                if (isset($matchedParams[$route->hash])) {
                    // If the pattern captured params, decode per RFC 3986 and merge into request.
                    if (!empty($matchedParams[$route->hash])) {
                        // RFC 3986: decode percent-encoded octets without converting '+' to space.
                        // Only merge string-keyed (named) captures; numeric keys are positional
                        // regex groups (full match, unnamed groups) and not meaningful named params.
                        $paramsNamed = $this->request->paramsNamed()->all();
                        foreach ($matchedParams[$route->hash] as $key => $value) {
                            if (is_numeric($key)) {
                                continue;
                            }
                            $paramsNamed[$key] = rawurldecode($value);
                        }
                        $this->request->paramsNamed()->replace($paramsNamed);
                    }

                    try {
                        // Execute the route callback/middleware chain.
                        $this->handleRouteCallback($route, $matched, $matchedMethods);
                    } catch (DispatchHaltedException $e) {
                        // Control-flow exceptions to alter dispatch:
                        switch ($e->getCode()) {
                            case DispatchHaltedException::SKIP_THIS:
                                // Skip this route and continue with the next one.
                                continue 2;
                            case DispatchHaltedException::SKIP_NEXT:
                                // Skip a number of further routes.
                                $skipRemaining = $e->getNumberOfSkips();
                                break;
                            case DispatchHaltedException::SKIP_REMAINING:
                                // Stop processing any more routes.
                                break 2;
                            default:
                                // Unknown control code: rethrow.
                                throw $e;
                        }
                    }

                    // Record this route as matched unless it's the catch-all '*'.
                    $route->countMatch && $matched->addRoute($route);
                }

                if ($route->countMatch ^ $route->isNegated) {
                    // Aggregate all methods from regex-matching routes into $matchedMethods.
                    // This is useful for reporting which methods are allowed when no exact method match is found.
                    $merged = array_merge($matchedMethods, (array)$route->method);
                    $matchedMethods = array_values(array_unique(array_filter($merged)));
                }
            }

            // Handle our 404/405 conditions
            if ($matched->isEmpty() && count($matchedMethods) > 0) {
                // Add our methods to our allowed headers
                $this->response->header('Allow', implode(', ', $matchedMethods));

                if ($requestMethod != HttpMethod::OPTIONS->name) {
                    throw HttpException::createFromCode(405);
                }
            } elseif ($matched->isEmpty()) {
                throw HttpException::createFromCode(404);
            }
        } catch (HttpExceptionInterface $e) {
            // Grab our original response lock state
            $locked = $this->response->isLocked();

            // Call our http error handlers
            $this->httpError($e, $matched, $matchedMethods);

            // Make sure we return our response to its original lock state
            if (!$locked) {
                $this->response->unlock();
            }
        } catch (Throwable $e) {
            $this->error($e);
        }

        try {
            // If the response is configured for chunked transfer-encoding, send the next chunk now
            if ($this->response->chunked) {
                $this->response->chunk();
            } else {
                // Apply a capture strategy (e.g., capture output to return/replace/append)
                // If the strategy decides to return content immediately, short-circuit here
                $captured = $this->handleCaptureStrategy($capture);
                if ($captured !== null) {
                    // A HEAD response has no body: return no output and clear the body, as the
                    // HEAD block below does for the other modes. A locked response (the route
                    // or an error handler locked it) keeps its body, but still returns no output.
                    if ($requestMethod == HttpMethod::HEAD->name) {
                        if (!$this->response->isLocked()) {
                            $this->response->body('');
                        }

                        return '';
                    }

                    return $captured;
                }
                // Normalize unknown capture modes to "no capture"
                if (
                    !in_array($capture, [
                        self::DISPATCH_CAPTURE_AND_RETURN,
                        self::DISPATCH_CAPTURE_AND_REPLACE,
                        self::DISPATCH_CAPTURE_AND_PREPEND,
                        self::DISPATCH_CAPTURE_AND_APPEND,
                    ], true)
                ) {
                    $capture = self::DISPATCH_NO_CAPTURE;
                }
            }

            // Special handling for HEAD requests: send headers only, no body content
            if ($requestMethod == HttpMethod::HEAD->name) {
                $this->response->body(''); // Ensure an empty body for HEAD
                // Discard any buffered output so nothing is sent
                $this->endBuffersToLevel($this->outputBufferLevel, 'ob_end_clean');
            } elseif ($capture === self::DISPATCH_NO_CAPTURE) {
                // If not capturing output, flush any buffered output to the client
                $this->endBuffersToLevel($this->outputBufferLevel, 'ob_end_flush');
            }
            // @codeCoverageIgnoreStart
        } catch (LockedResponseException) {
            // Do nothing, since this is an automated behavior
        }
        // @codeCoverageIgnoreEnd

        // Run our after dispatch callbacks
        $this->callAfterDispatchCallbacks();

        if ($send_response && !$this->response->isSent()) {
            $this->response->send();
        }
    }

    /**
     * Handle the capture strategy based on the provided mode.
     *
     * This method processes output buffers according to the specified capture mode.
     * Depending on the mode, it can return the last drained output chunk, replace the response body,
     * prepend to the response body, or append to the response body. If the mode is unknown, no action is performed.
     *
     * @param int $captureMode The mode that determines how the captured output is handled.
     *                          Must match one of the defined constants such as
     *                              DISPATCH_CAPTURE_AND_RETURN,
     *                              DISPATCH_CAPTURE_AND_REPLACE,
     *                              DISPATCH_CAPTURE_AND_PREPEND, or
     *                              DISPATCH_CAPTURE_AND_APPEND.
     *
     * @return ?string Returns the last drained chunk if the mode is DISPATCH_CAPTURE_AND_RETURN.
     *                 Otherwise, returns null.
     */
    private function handleCaptureStrategy(int $captureMode): ?string
    {
        // Handle different strategies for dealing with any content currently sitting in PHP's output buffers.
        // All cases use drainBuffersToLevel($this->output_buffer_level, $callback)
        // to consume buffered chunks up to a target level
        // and then decide what to do with each chunk (return it, replace, prepend, or append to the response).

        switch ($captureMode) {
            case self::DISPATCH_CAPTURE_AND_RETURN:
                // Collect the last drained chunk and return it to the caller.
                // Note: if multiple chunks are drained, only the most recent (last) one is returned.
                // If no output exists, null is returned.
                $lastCaptured = null;
                $this->drainBuffersToLevel(
                    $this->outputBufferLevel,
                    function (string $chunk) use (&$lastCaptured): void {
                        // Overwrite on each chunk so the final value is the last drained piece.
                        $lastCaptured = $chunk;
                    }
                );
                return $lastCaptured;

            case self::DISPATCH_CAPTURE_AND_REPLACE:
                // Replace the entire response body with the drained output.
                // If multiple chunks are drained, the response body is set for each chunk in order,
                // resulting in the final chunk becoming the response body.
                $this->drainBuffersToLevel($this->outputBufferLevel, function (string $chunk): void {
                    $this->response->body($chunk);
                });
                return null;

            case self::DISPATCH_CAPTURE_AND_PREPEND:
                // Prepend drained output to the beginning of the existing response body.
                // If multiple chunks are drained, each is prepended in the order they are drained,
                // which can affect final ordering depending on a drain sequence.
                $this->drainBuffersToLevel($this->outputBufferLevel, function (string $chunk): void {
                    $this->response->prepend($chunk);
                });
                return null;

            case self::DISPATCH_CAPTURE_AND_APPEND:
                // Append drained output to the end of the existing response body.
                // Multiple chunks will be appended sequentially in the order they are drained.
                $this->drainBuffersToLevel($this->outputBufferLevel, function (string $chunk): void {
                    $this->response->append($chunk);
                });
                return null;

            default:
                // Unknown capture mode: do nothing and return null.
                return null;
        }
    }

    /**
     * Drain output buffers down to a specific level, applying a handler to each drained chunk.
     *
     * @param int $targetLevel
     * @param callable(string):void $onChunk
     */
    private function drainBuffersToLevel(int $targetLevel, callable $onChunk): void
    {
        while (ob_get_level() >= $targetLevel) {
            $content = ob_get_clean();
            if ($content === false) {
                // @codeCoverageIgnoreStart
                break; // ob_get_clean() returns false if the output buffer is not active. In a normal operation, this should never happen.
                // @codeCoverageIgnoreEnd
            }
            $onChunk($content);
        }
    }

    /**
     * Flush or clean output buffers down to a specific level using the provided endFn.
     *
     * @param int $targetLevel
     * @param callable():bool $endFn ob_end_flush or ob_end_clean
     */
    private function endBuffersToLevel(int $targetLevel, callable $endFn): void
    {
        while (ob_get_level() >= $targetLevel) {
            $endFn();
        }
    }

    /**
     * Determines if the incoming HTTP method matches the method(s) defined by a route.
     *
     * This method checks if the HTTP request method corresponds to the allowed method(s)
     * for the given route. It supports case-insensitive comparisons, handles multiple
     * allowed methods, and considers special cases like treating HEAD requests as
     * matching routes that declare either HEAD or GET.
     *
     * @param string $requestMethod The HTTP method of the incoming request.
     * @param mixed $routeMethod The HTTP method(s) defined by the route. Can be a string,
     *                            an array of strings, or null if the route does not restrict methods.
     *
     * @return bool Returns true if the method matches, false if the method does not match,
     *               or null if the route does not restrict methods.
     */
    private function matchesMethod(string $requestMethod, mixed $routeMethod): bool
    {
        // Determine if the incoming HTTP method matches the method(s) defined by a route.
        // Returns:
        // - true  => method matches
        // - false => method does not match
        // - true => when the method is NULL, route did not specify any method (i.e., matches any method), treated as true

        // If the route defines multiple allowed methods (e.g., ['GET', 'POST'])
        if (is_array($routeMethod)) {
            foreach ($routeMethod as $candidate) {
                // Exact, case-insensitive match (e.g., GET === get)
                if ($candidate === $requestMethod) {
                    return true;
                }
                // Special-case: HTTP/1.1 allows servers to treat HEAD like GET without a body.
                // Consider HEAD matching routes that declare HEAD or GET.
                if (
                    $requestMethod == HttpMethod::HEAD->name &&
                    ($candidate == HttpMethod::HEAD->name || $candidate == HttpMethod::GET->name)
                ) {
                    return true;
                }
            }
            // None of the declared methods matched
            return false;
        }

        // Route did not specify a method: indicate "no constraint"
        if ($routeMethod === null) {
            return true;
        }

        // Single method declared: exact, case-insensitive match
        if ($requestMethod == $routeMethod) {
            return true;
        }

        // Allow HEAD requests to match routes that declare HEAD or GET
        if (
            $requestMethod == HttpMethod::HEAD->name &&
            ($routeMethod == HttpMethod::HEAD->name || $routeMethod == HttpMethod::GET->name)
        ) {
            return true;
        }

        // No match
        return false;
    }

    /**
     * Filters and returns the routes that match a given URI. This method combines
     * routes derived from a radix-tree lookup and catch-all routes, applying
     * regex matching to determine matches for the specified URI.
     *
     * @param string $uri The URI to be matched against the routes.
     * @param string $requestMethod
     * @param array<string, array<int|string, string>> $matchedParams Filled with route hash => captured
     *                                                                params for every route whose path AND
     *                                                                method both match this request.
     * @return Route[] An associative array of route objects that match the given URI
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    private function filterMatchingRoutes(string $uri, string $requestMethod, array &$matchedParams): array
    {
        /**
         * Applies the path rule to a route once its path was tested against the incoming $uri,
         * for the radix-tree candidates and for the regex catch-all routes alike.
         *
         * Returns whether the route matches the PATH (whatever the method). Routes that match the
         * path with another method are kept: they feed the "405 Method Not Allowed" handling.
         * It also records the captured params for the routes whose path AND method both match,
         * so the dispatch loop knows which routes to run.
         *
         * @param array<int|string, string> $params
         */
        $acceptPathMatch = function (
            Route $route,
            bool $matched,
            array $params
        ) use (
            $requestMethod,
            &$matchedParams
        ): bool {
            // If the regex match result equals the route's negation flag, the route should not match:
            // - When $matched is true and the route is negated (isNegated = true), reject it.
            // - When $matched is false and the route is not negated (isNegated = false), reject it.
            // Only the opposite combinations are considered a valid path match.
            if ($matched === $route->isNegated) {
                return false;
            }

            // If the method matches too, record params and mark this URI as matched for the route.
            // matchesMethod(...) returns true if $requestMethod is permitted by $route->method
            // (supports arrays of methods and special HEAD/GET handling). It is checked only
            // after the path matched, so the routes rejected by path skip this work.
            if ($this->matchesMethod($requestMethod, $route->method)) {
                $matchedParams[$route->hash] = $params;
            }

            return true;
        };

        // Keep the radix-tree candidates whose PATH matches the incoming $uri.
        $treeFilter = function ($route) use ($uri, $acceptPathMatch) {
            // If the route is NOT dynamic (i.e., it has no parameter placeholders like [id]),
            // we consider it a valid/eligible match immediately without compiling a regex.
            // Negated routes are never in the tree: the index stores them as catch-alls.
            if ($route->isDynamic) {
                // Test the route's compiled regex against the URI and capture params if it matches.
                $matched = (bool)preg_match($route->getCompiledRegex(), $uri, $params);
            } else {
                $params = [];
                $matched = $route->namespace ?
                    $route->namespace . $route->originalPath === $uri :
                    $route->originalPath === $uri;
            }

            return $acceptPathMatch($route, $matched, $params);
        };

        // Walk the radix buckets from the longest literal prefix of the URI to the shortest,
        // and stop at the first bucket that holds a route whose PATH matches. The method is
        // checked only after that choice: a path match with another method still stops the
        // walk and leads to a 405, instead of falling through to a route with a shorter prefix.
        // A bucket whose routes all fail the path match no longer hides the shorter buckets.
        // A shorter bucket also holds the routes of the longer ones (they are indexed under every
        // ancestor prefix), and those already failed the path match: test each route only once.
        $routesByTree = [];
        $testedRoutes = [];
        foreach ($this->radixRouteIndex->findPossibleRoutesByPrefix($uri) as $candidates) {
            $candidates = array_diff_key($candidates, $testedRoutes);
            $routesByTree = array_filter($candidates, $treeFilter);
            if ($routesByTree !== []) {
                break;
            }
            $testedRoutes += $candidates;
        }

        // Fetch catch-all routes (those without a literal prefix) as fallbacks.
        $catchAllRoutes = $this->radixRouteIndex->getCatchAllRoute();
        // Filter the catch-all routes down to those that:
        // 1) allow the incoming HTTP method, and
        // 2) are marked as matched for this URI (recording no regex params for catch-alls).
        $catchAllRoutes = array_filter(
            $catchAllRoutes,
            function ($route) use ($uri, $requestMethod, &$matchedParams, $acceptPathMatch) {
                if ($route->isCustomRegex || $route->isNamespaceCatchAll || $route->isNegated) {
                    // Test the route's compiled regex against the URI and capture params if it matches.
                    // Same path rule as the tree routes: a plain route needs a match, a negated
                    // ("!/path" or "!@regex") route needs a non-match.
                    $matched = (bool)preg_match($route->getCompiledRegex(), $uri, $params);

                    return $acceptPathMatch($route, $matched, $params);
                }

                // matchesMethod(...) returns true if $requestMethod is permitted by $route->method
                // (supports arrays of methods and special HEAD/GET handling).
                $methodMatches = $this->matchesMethod($requestMethod, $route->method);
                if ($methodMatches) {
                    $matchedParams[$route->hash] = [];
                }
                return $methodMatches;
            }
        );

        // Merge the two matched sets (the union operator dedupes routes present
        // in both, preserving the spl_object_hash keys), then restore
        // registration order: the radix index surfaces tree (concrete) routes
        // before catch-all routes, but klein.php dispatches matched routes in
        // the order they were registered — so a catch-all registered first runs
        // first. Sort by the recorded insertion sequence; O(k log k) over the
        // matched routes only, so radix pruning is preserved.
        $matched = $routesByTree + $catchAllRoutes;

        uasort(
            $matched,
            fn(Route $a, Route $b): int => ($this->routeRegistrationOrder[spl_object_hash($a)] ?? PHP_INT_MAX)
                <=> ($this->routeRegistrationOrder[spl_object_hash($b)] ?? PHP_INT_MAX)
        );

        return $matched;
    }

    /**
     * Generate a URL path for a named route.
     *
     * Looks up a route by name and reconstructs its path by reversing the route definition:
     * - Named placeholders (e.g. `[i:id]`, `[a:slug]`, `[h:hex]`, `[s:name]`) are replaced using values from $params.
     * - Optional segments are removed if a placeholder value is not provided.
     * - If no replacement occurs and the route was defined as a custom regex (starts with `@`), the result is:
     *   - "/" when $flatten_regex is true (default),
     *   - the original regex string when $flatten_regex is false.
     *
     * Note: Values in $params should be pre-encoded as needed (this method does not URL-encode).
     *
     * @param string $route_name The route's registered name.
     * @param array<string, string>|null $params Key-value map of placeholder names to substitute into the route.
     *                                                Missing values for optional placeholders remove their segment;
     *                                                missing values for required placeholders keep the original token.
     * @param bool $flatten_regex When true, flattens custom-regex routes (prefixed with "@") to "/" if
     *                            no substitutions occur.
     *
     * @return string The generated path string for the named route.
     *
     * @throws OutOfBoundsException If no route exists with the given name.
     * @throws RuntimeException
     */
    public function getPathFor(string $route_name, ?array $params = null, bool $flatten_regex = true): string
    {
        return RouteRegexCompiler::getPathFor(
            $this->routes->getOrThrow($route_name, 'No such route with name: ' . $route_name),
            $params,
            $flatten_regex
        );
    }

    /**
     * Handle a route's callback
     *
     * This handles common exceptions and their output
     * to keep the "dispatch()" method DRY
     *
     * @param Route $route
     * @param RouteCollection $matched
     * @param string[] $methods_matched
     *
     * @return void
     */
    private function handleRouteCallback(Route $route, RouteCollection $matched, array $methods_matched): void
    {
        // Handle the callback
        $returned = call_user_func(
            $route->callback, // Instead of relying on the slower "invoke" magic
            $this->request,
            $this->response,
            $this->service,
            $this->app,
            $this, // Pass the Klein instance
            $matched,
            $methods_matched
        );

        if ($returned instanceof AbstractResponse) {
            $this->response = $returned;
        } else {
            // Otherwise, attempt to append the returned data
            try {
                $buffer = (string)($returned ?? '');
                if ($buffer !== '') {
                    $this->response->append($buffer);
                }
                // @codeCoverageIgnoreStart
            } catch (LockedResponseException) {
                // Do nothing, since this is an automated behavior
            }
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * Adds an error callback to the stack of error handlers
     *
     * @param callable|string $callback The callable function to execute in the error handling chain
     *
     * @return void
     */
    public function onError(callable|string $callback): void
    {
        $this->errorCallbacks->push($callback);
    }

    /**
     * Routes an exception through the error callbacks
     *
     * @param Throwable $throwable
     * @return void
     * @throws Throwable
     */
    private function error(Throwable $throwable): void
    {
        $exceptionClass = get_class($throwable);
        $message = $throwable->getMessage();

        try {
            if (!$this->errorCallbacks->isEmpty()) {
                foreach ($this->errorCallbacks as $callback) {
                    if (is_callable($callback)) {
                        /** @var callable $callback */
                        call_user_func($callback, $this, $message, $exceptionClass, $throwable);
                    } else {
                        // Non-callable callbacks are treated as redirect targets
                        $this->service->flash($message);
                        $this->response->redirect((string)$callback);
                    }
                    // Lock our response: nothing else should change our error code/body
                    $this->response->lock();
                    return;
                }
            } elseif ($throwable instanceof RoutePathCompilationException) {
                throw $throwable;
            } else {
                throw new UnhandledException($message, $throwable->getCode(), $throwable);
            }
        } catch (Throwable $e) {
            // Every exception leaving here, including one thrown by an error handler (a handler may
            // rethrow on purpose, to hand the error to an outer handler), marks the response as a 500
            // unless a route locked it, so a caller that sends the response anyway does not send a 200.
            // Then clean the output buffer before bailing.
            if (!$this->response->isLocked()) {
                $this->response->code(500);
            }
            $this->endBuffersToLevel($this->outputBufferLevel, 'ob_end_clean');
            throw $e;
        }
    }

    /**
     * Adds an HTTP error callback to the stack of HTTP error handlers
     *
     * @param callable $callback The callable function to execute in the error handling chain
     *
     * @return void
     */
    public function onHttpError(callable $callback): void
    {
        $this->httpErrorCallbacks->push($callback);
    }

    /**
     * Handles an HTTP error exception through our HTTP error callbacks
     *
     * @param HttpExceptionInterface $http_exception The exception that occurred
     * @param RouteCollection $matched The collection of routes that were matched in dispatch
     * @param string[] $methods_matched The HTTP methods that were matched in dispatch
     *
     * @return void
     * @throws LockedResponseException
     */
    private function httpError(
        HttpExceptionInterface $http_exception,
        RouteCollection $matched,
        array $methods_matched
    ): void {
        if (!$this->response->isLocked()) {
            $this->response->code($http_exception->getCode());
        }

        if (!$this->httpErrorCallbacks->isEmpty()) {
            foreach ($this->httpErrorCallbacks as $callback) {
                if ($callback instanceof Route) {
                    $this->handleRouteCallback($callback, $matched, $methods_matched);
                } elseif (is_callable($callback)) {
                    call_user_func(
                        $callback,
                        $http_exception->getCode(),
                        $this,
                        $matched,
                        $methods_matched,
                        $http_exception
                    );
                }
            }
        }

        // Lock our response, since we probably don't want
        // anything else messing with our error code/body
        $this->response->lock();
    }

    /**
     * Adds a callback to the stack of handlers to run after the dispatch
     * loop has handled all of the route callbacks and before the response
     * is sent
     *
     * @param callable $callback The callable function to execute in the after route chain
     *
     * @return void
     */
    public function afterDispatch(callable $callback): void
    {
        $this->afterFilterCallbacks->enqueue($callback);
    }

    /**
     * Runs through and executes the after dispatch callbacks
     *
     * @return void
     * @throws Throwable
     */
    private function callAfterDispatchCallbacks(): void
    {
        try {
            foreach ($this->afterFilterCallbacks as $callback) {
                if (is_callable($callback)) {
                    call_user_func($callback, $this);
                }
            }
        } catch (Throwable $e) {
            $this->error($e);
        }
    }

    /**
     * Method aliases
     */

    /**
     * Quick alias to skip the current callback/route method from executing
     *
     * @return void
     * @throws DispatchHaltedException To halt/skip the current dispatch loop
     */
    public function skipThis(): void
    {
        throw new DispatchHaltedException('', DispatchHaltedException::SKIP_THIS);
    }

    /**
     * Quick alias to skip the next callback/route method from executing
     *
     * @param int $num The number of next matches to skip
     *
     * @return void
     * @throws DispatchHaltedException To halt/skip the current dispatch loop
     */
    public function skipNext(int $num = 1): void
    {
        $skip = new DispatchHaltedException('', DispatchHaltedException::SKIP_NEXT);
        $skip->setNumberOfSkips($num);

        throw $skip;
    }

    /**
     * Quick alias to stop the remaining callbacks/route methods from executing
     *
     * @return void
     * @throws DispatchHaltedException To halt/skip the current dispatch loop
     */
    public function skipRemaining(): void
    {
        throw new DispatchHaltedException('', DispatchHaltedException::SKIP_REMAINING);
    }

    /**
     * Alias to set a response code, lock the response, and halt the route matching/dispatching
     *
     * @param int|null $code Optional HTTP status code to send
     *
     * @return void
     * @throws DispatchHaltedException To halt/skip the current dispatch loop
     * @throws HttpException
     */
    public function abort(?int $code = null): void
    {
        if (null !== $code) {
            throw HttpException::createFromCode($code);
        }

        throw new DispatchHaltedException();
    }

    /**
     * OPTIONS alias for "respond()"
     *
     * @param string $path
     * @param callable|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Klein::respond()
     */
    public function options(string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        return $this->respond(HttpMethod::OPTIONS->name, $path, $callback);
    }

    /**
     * HEAD alias for "respond()"
     *
     * @param string $path
     * @param callable|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Klein::respond()
     */
    public function head(string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        return $this->respond(HttpMethod::HEAD->name, $path, $callback);
    }

    /**
     * GET alias for "respond()"
     *
     * @param string $path
     * @param callable|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Klein::respond()
     */
    public function get(string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        return $this->respond(HttpMethod::GET->name, $path, $callback);
    }

    /**
     * POST alias for "respond()"
     *
     * @param string $path
     * @param callable|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Klein::respond()
     */
    public function post(string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        return $this->respond(HttpMethod::POST->name, $path, $callback);
    }

    /**
     * PUT alias for "respond()"
     *
     * @param string $path
     * @param callable|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Klein::respond()
     */
    public function put(string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        return $this->respond(HttpMethod::PUT->name, $path, $callback);
    }

    /**
     * DELETE alias for "respond()"
     *
     * @param string $path
     * @param callable|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Klein::respond()
     */
    public function delete(string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        return $this->respond(HttpMethod::DELETE->name, $path, $callback);
    }

    /**
     * PATCH alias for "respond()"
     *
     * PATCH was added to HTTP/1.1 in RFC5789
     *
     * @link http://tools.ietf.org/html/rfc5789
     * @see  Klein::respond()
     *
     * @param string $path
     * @param callable|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    public function patch(string $path = '*', ?callable $callback = null): Route
    {
        if (!is_callable($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }

        return $this->respond(HttpMethod::PATCH->name, $path, $callback);
    }
}
