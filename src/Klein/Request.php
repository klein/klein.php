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

use Klein\DataCollection\DataCollection;
use Klein\DataCollection\HeaderDataCollection;
use Klein\DataCollection\ServerDataCollection;
use Random\RandomException;

/**
 * Request
 */
class Request
{

    /**
     * Class properties
     */

    /**
     * Unique identifier for the request
     *
     * @type string|null
     */
    protected ?string $id = null;

    /**
     * GET (query) parameters
     *
     * @type DataCollection
     */
    protected DataCollection $params_get;

    /**
     * POST parameters
     *
     * @type DataCollection
     */
    protected DataCollection $params_post;

    /**
     * Named parameters
     *
     * @type DataCollection
     */
    protected DataCollection $params_named;

    /**
     * Client cookie data
     *
     * @type DataCollection
     */
    protected DataCollection $cookies;

    /**
     * Server created attributes
     *
     * @type ServerDataCollection
     */
    protected ServerDataCollection $server;

    /**
     * HTTP request headers
     *
     * @type HeaderDataCollection
     */
    protected HeaderDataCollection $headers;

    /**
     * Uploaded temporary files
     *
     * @type DataCollection
     */
    protected DataCollection $files;

    /**
     * The request body
     *
     * @type string|null
     */
    protected ?string $body = null;


    /**
     * Methods
     */

    /**
     * Constructor
     *
     * Create a new Request object and define all of its request data
     *
     * @param array<string, string> $params_get
     * @param array<string, string> $params_post
     * @param array<string, string> $cookies
     * @param array<string, string> $server
     * @param array<string, array{
     *      name: string|array<string>,
     *      full_path: string|array<string>,
     *      type: string|array<string>,
     *      tmp_name: string|array<string>,
     *      error: int|array<int>,
     *      size: int|array<int>
     *  }> $files
     * @param string|null $body
     */
    public function __construct(
        array $params_get = [],
        array $params_post = [],
        array $cookies = [],
        array $server = [],
        array $files = [],
        ?string $body = null
    ) {
        // Assignment city...
        $this->params_get = new DataCollection($params_get);
        $this->params_post = new DataCollection($params_post);
        $this->cookies = new DataCollection($cookies);
        $this->server = new ServerDataCollection($server);
        $this->headers = new HeaderDataCollection($server);
        $this->files = new DataCollection($files);
        $this->body = $body;

        // Non-injected assignments
        $this->params_named = new DataCollection();
    }

    /**
     * Create a new request object using the built-in "superglobals"
     *
     * @link http://php.net/manual/en/language.variables.superglobals.php
     * @return Request
     */
    public static function createFromGlobals(): Request
    {
        // Create and return a new instance of this
        return new self(
            $_GET,
            $_POST,
            $_COOKIE,
            $_SERVER,
            $_FILES,
            null, // Let our content getter take care of the "body"
        );
    }

    /**
     * Gets a unique ID for the request
     *
     * Generates one on the first call
     *
     * @param boolean $hash Whether to hash the ID on creation
     *
     * @return string|null
     * @throws RandomException If no source of randomness is available
     */
    public function id(bool $hash = true): ?string
    {
        if (null === $this->id) {
            // Random, not time-based (uniqid() can be guessed). Same lengths as before:
            // 40 hex chars (sha1) when hashed, 13 (uniqid()) when not.
            $id = bin2hex(random_bytes(20));
            $this->id = $hash ? $id : substr($id, 0, 13);
        }

        return $this->id;
    }

    /**
     * Returns the GET parameters collection
     *
     * @return DataCollection
     */
    public function paramsGet(): DataCollection
    {
        return $this->params_get;
    }

    /**
     * Returns the POST parameters collection
     *
     * @return DataCollection
     */
    public function paramsPost(): DataCollection
    {
        return $this->params_post;
    }

    /**
     * Returns the named parameters collection
     *
     * @return DataCollection
     */
    public function paramsNamed(): DataCollection
    {
        return $this->params_named;
    }

    /**
     * Returns the cookie's collection
     *
     * @return DataCollection
     */
    public function cookies(): DataCollection
    {
        return $this->cookies;
    }

    /**
     * Returns the server collection
     *
     * @return ServerDataCollection
     */
    public function server(): ServerDataCollection
    {
        return $this->server;
    }

    /**
     * Returns the header's collection
     *
     * @return HeaderDataCollection
     */
    public function headers(): HeaderDataCollection
    {
        return $this->headers;
    }

    /**
     * Returns the file's collection
     *
     * @return DataCollection
     */
    public function files(): DataCollection
    {
        return $this->files;
    }

    /**
     * Gets the request body
     *
     * @return string|null
     */
    public function body(): ?string
    {
        // Only get it once
        if (null === $this->body) {
            $this->body = @file_get_contents('php://input') ?: '';
        }

        return $this->body;
    }

    /**
     * Returns all parameters (GET, POST, named, and cookies) that match the mask
     *
     * Takes an optional mask param that contains the names of any params
     * you'd like this method to exclude in the returned array
     *
     * @param string[]|null $mask The parameter mask array
     * @param boolean $fill_with_nulls Whether to fill the returned array
     *                                    with null values to match the given mask
     *
     * @return array<string|int, mixed>
     * @see DataCollection::all
     */
    public function params(?array $mask = null, bool $fill_with_nulls = true): array
    {
        /*
         * Make sure that each key in the mask has at least a
         * null value, since the user will expect the key to exist
         */
        if (null !== $mask && $fill_with_nulls) {
            $attributes = array_fill_keys($mask, null);
        } else {
            $attributes = [];
        }

        // Merge our params in the cookies, get, post, named order (the last one wins).
        // Cookies come first, so a cookie can never override a GET or POST value with the same name.
        return array_merge(
            $attributes,
            $this->cookies->all($mask, false),
            $this->params_get->all($mask, false),
            $this->params_post->all($mask, false),
            $this->params_named->all($mask, false) // Add our named params last
        );
    }

    /**
     * Return a request parameter, or $default if it doesn't exist
     *
     * @param string $key The name of the parameter to return
     * @param mixed $default The default value of the parameter if it contains no value
     *
     * @return mixed
     */
    public function param(string $key, mixed $default = null): mixed
    {
        // Get all of our request params
        $params = $this->params();

        return $params[$key] ?? $default;
    }

    /**
     * Magic "__isset" method
     *
     * Allows the ability to arbitrarily check the existence of a parameter
     * from this instance while treating it as an instance property
     *
     * @param string $param The name of the parameter
     *
     * @return boolean
     */
    public function __isset(string $param)
    {
        // Get all of our request params
        $params = $this->params();

        return isset($params[$param]);
    }

    /**
     * Magic "__get" method
     *
     * Allows the ability to arbitrarily request a parameter from this instance
     * while treating it as an instance property
     *
     * @param string $param The name of the parameter
     *
     * @return mixed
     */
    public function __get(string $param)
    {
        return $this->param($param);
    }

    /**
     * Magic "__set" method
     *
     * Allows the ability to arbitrarily set a parameter from this instance
     * while treating it as an instance property
     *
     * NOTE: This currently sets the "named" parameters, since that's the
     * one collection that we have the most sane control over
     *
     * @param string $param The name of the parameter
     * @param mixed $value The value of the parameter
     *
     * @return void
     */
    public function __set(string $param, mixed $value)
    {
        $this->params_named->set($param, $value);
    }

    /**
     * Magic "__unset" method
     *
     * Allows the ability to arbitrarily remove a parameter from this instance
     * while treating it as an instance property
     *
     * @param string $param The name of the parameter
     *
     * @return void
     */
    public function __unset(string $param)
    {
        $this->params_named->remove($param);
    }

    /**
     * Is the request secure?
     *
     * @return boolean
     */
    public function isSecure(): bool
    {
        // $_SERVER['HTTPS'] is non-empty for HTTPS requests, but some servers (IIS) set it to "off"
        // for plain HTTP, and "off" is a truthy string.
        $https = $this->server->get('HTTPS');

        return !empty($https) && (!is_string($https) || strtolower($https) !== 'off');
    }

    /**
     * Gets the request IP address
     *
     * @return string
     */
    public function ip(): string
    {
        return $this->server->get('REMOTE_ADDR');
    }

    /**
     * Gets the request user agent
     *
     * @return string
     */
    public function userAgent(): string
    {
        // HeaderDataCollection normalizes server keys (HTTP_USER_AGENT => "User-Agent").
        // "USER_AGENT" is kept as a fallback for callers that set the header by that key.
        return (string)($this->headers->get('User-Agent') ?? $this->headers->get('USER_AGENT') ?? '');
    }

    /**
     * Gets the request URI
     *
     * @return string
     */
    public function uri(): string
    {
        return $this->server->get('REQUEST_URI', '/');
    }

    /**
     * Get the request's pathname
     *
     * @return string
     */
    public function pathname(): string
    {
        $uri = $this->uri();

        // Strip the query string from the URI
        return strstr($uri, '?', true) ?: $uri;
    }

    /**
     * Gets the request method or checks it against $is
     *
     * <code>
     * // POST request example
     * $request->method() // returns 'POST'
     * $request->method('post') // returns true
     * $request->method('get') // returns false
     * </code>
     *
     * @param string|null $is The method to check the current request method against
     * @param boolean $allow_override Whether to allow HTTP method overriding via header or params
     *
     * @return string|boolean
     */
    public function httpMethod(?string $is = null, bool $allow_override = true): bool|string
    {
        $method = $this->server->get('REQUEST_METHOD', HttpMethod::GET->name);

        // Override
        if ($allow_override && $method === HttpMethod::POST->name) {
            // Sources, in order: the X-HTTP-Method-Override header (or the legacy X_HTTP_METHOD_OVERRIDE
            // server key), then a POST or GET "_method" param. Cookies and named params are not read.
            // Only a known HTTP method is accepted, otherwise the request stays a POST.
            $override = $this->headers->get('X-Http-Method-Override')
                ?? $this->server->get('X_HTTP_METHOD_OVERRIDE')
                ?? $this->params_post->get('_method')
                ?? $this->params_get->get('_method');

            if (is_string($override)) {
                $method = HttpMethod::tryFrom(strtoupper($override))->value ?? $method;
            }
        }

        // We're doing a check
        if (null !== $is) {
            return strcasecmp($method, $is) === 0;
        }

        return $method;
    }

    /**
     * Adds to or modifies the current query string
     *
     * @param string|string[] $key The name of the query param
     * @param mixed|null $value The value of the query param
     *
     * @return string
     */
    public function query(string|array $key, mixed $value = null): string
    {
        $query = [];

        // QUERY_STRING is missing on some SAPIs (e.g. CLI); parse_str() does not accept null.
        parse_str(
            (string)($this->server()->get('QUERY_STRING') ?? ''),
            $query
        );

        if (is_array($key)) {
            $query = array_merge($query, $key);
        } else {
            $query[$key] = $value;
        }

        $request_uri = $this->uri();

        if (str_contains($request_uri, '?')) {
            $request_uri = strstr($request_uri, '?', true);
        }

        return $request_uri . (!empty($query) ? '?' . http_build_query($query) : null);
    }
}
