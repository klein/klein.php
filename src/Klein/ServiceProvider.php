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
use Klein\Exceptions\LockedResponseException;

/**
 * ServiceProvider
 *
 * Service provider class for handling logic extending between
 * a request's data and a response's behavior
 *
 * @property mixed $name
 */
class ServiceProvider
{

    /**
     * Class properties
     */

    /**
     * The Request instance containing HTTP request data and behaviors
     *
     * @type ?Request
     */
    protected ?Request $request = null;

    /**
     * The Response instance containing HTTP response data and behaviors
     *
     * @type ?AbstractResponse
     */
    protected ?AbstractResponse $response = null;

    /**
     * The id of the current PHP session
     *
     * @type string|false
     */
    protected string|false $session_id = false;

    /**
     * The view layout
     *
     * @type ?string
     */
    protected ?string $layout = null;

    /**
     * The view to render
     *
     * @type ?string
     */
    protected ?string $view = null;

    /**
     * Shared data collection
     *
     * @type DataCollection
     */
    protected DataCollection $shared_data;


    /**
     * Methods
     */

    /**
     * Constructor
     *
     * @param Request|null $request Object containing all HTTP request data and behaviors
     * @param AbstractResponse|null $response Object containing all HTTP response data and behaviors
     */
    public function __construct(?Request $request = null, ?AbstractResponse $response = null)
    {
        // Bind our objects
        $this->bind($request, $response);

        // Instantiate our shared data collection
        $this->shared_data = new DataCollection();
    }

    /**
     * Bind object instances to this service
     *
     * @param Request|null $request Object containing all HTTP request data and behaviors
     * @param AbstractResponse|null $response Object containing all HTTP response data and behaviors
     *
     * @return static
     */
    public function bind(?Request $request = null, ?AbstractResponse $response = null): static
    {
        // Keep references
        $this->request = $request ?: $this->request;
        $this->response = $response ?: $this->response;

        return $this;
    }

    /**
     * Returns the shared data collection object
     *
     * @return DataCollection
     */
    public function sharedData(): DataCollection
    {
        return $this->shared_data;
    }

    /**
     * Get the current session's ID
     *
     * This will start a session if none is active. A session that is already active (started
     * by the application or by an earlier call) gives its own ID.
     *
     * @return string|false The session ID, or "" if the session could not be started
     */
    public function startSession(): false|string
    {
        // A session closed with session_write_close() keeps its ID but is not active,
        // so check the status, not the ID, before starting it.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        // Give an ID only for an active session: a session that could not be started gives "".
        $this->session_id = session_status() === PHP_SESSION_ACTIVE ? session_id() : '';

        return $this->session_id;
    }

    /**
     * Stores a flash message of $type
     *
     * @param string $msg The message to flash
     * @param ?string $type The flash message type
     * @param array<string|null> $params Optional params to be parsed by Markdown
     *
     * @return void
     */
    public function flash(string $msg, ?string $type = 'info', array $params = []): void
    {
        $this->startSession();
        if (!isset($_SESSION['__flashes'])) {
            $_SESSION['__flashes'] = [$type => []];
        } elseif (!isset($_SESSION['__flashes'][$type])) {
            $_SESSION['__flashes'][$type] = [];
        }
        $_SESSION['__flashes'][$type][] = $this->markdown($msg, $params);
    }


    /**
     * Flash an informational message with optional parameters
     *
     * @param string $msg The message to be flashed
     * @param array<string|null> $params Optional associative array of parameters for the message
     *
     * @return void
     */
    public function flashInfo(string $msg, array $params = []): void
    {
        $this->flash($msg, 'info', $params);
    }

    /**
     * Returns and clears all flashes of the optional $type
     *
     * @param string|null $type The name of the flash message type
     *
     * @return array<string, string[]>
     */
    public function flashes(?string $type = null): array
    {
        $this->startSession();

        if (!isset($_SESSION['__flashes'])) {
            return [];
        }

        if (null === $type) {
            $flashes = $_SESSION['__flashes'];
            unset($_SESSION['__flashes']);
        } else {
            $flashes = [];
            if (isset($_SESSION['__flashes'][$type])) {
                $flashes = $_SESSION['__flashes'][$type];
                unset($_SESSION['__flashes'][$type]);
            }
        }

        return $flashes;
    }

    /**
     * Render a text string as Markdown
     *
     * Supports basic Markdown syntax (bold, italic, links).
     * The input string is HTML-escaped before conversion to prevent XSS.
     * Dangerous URL schemes (javascript:, data:, vbscript:) are blocked in links.
     *
     * @param string $str The text string to parse
     * @param array<mixed> $args Optional arguments to be substituted into the string
     * @return string
     */
    public static function markdown(string $str, array $args = []): string
    {
        // 1. Escape the raw template string FIRST to neutralize any injected HTML
        $str = htmlspecialchars($str, ENT_QUOTES, 'UTF-8');

        // 2. Replace each specifier with a placeholder ("<0>", "<1>", ...) and keep the formatted
        // arg aside. The escaped template cannot contain "<", so a placeholder is unambiguous, and
        // an arg never reaches the Markdown patterns: it cannot start bold, italic or a link.
        $values = [];
        if (!empty($args)) {
            $str = self::substituteArgs($str, $args, $values);
        }

        // 3. Apply Markdown-to-HTML conversions on the now-safe string
        $md = [
            '/\*\*([^\*]++)\*\*/' => '<strong>$1</strong>',
            '/\*([^\*]++)\*/' => '<em>$1</em>',
        ];
        $str = preg_replace(array_keys($md), $md, $str) ?? $str;

        // 4. Convert Markdown links with dangerous-scheme blocklist
        $str = preg_replace_callback(
            '/\[([^]]++)]\(([^)]++)\)/',
            static function (array $matches) use ($values): string {
                $text = $matches[1];
                $url = $matches[2];

                // Decode HTML entities to check the real URL value. A URL placeholder gets the
                // raw arg after decoding, so the checks below see the whole arg value.
                $decodedUrl = strtr(html_entity_decode($url, ENT_QUOTES, 'UTF-8'), $values);

                // Block dangerous URL schemes
                if (preg_match('/^\s*(javascript|data|vbscript)\s*:/i', $decodedUrl)) {
                    return $text;
                }

                // Only allow safe URL characters — reject URLs with quotes, spaces, or angle brackets
                if (preg_match('/["\'<>\s]/', $decodedUrl)) {
                    return $text;
                }

                // Reject C0 control characters and DEL anywhere in the URL. Browsers strip them
                // (e.g. "\x01javascript:"), which would let a dangerous scheme slip past the check above.
                if (preg_match('/[\x00-\x1F\x7F]/', $decodedUrl)) {
                    return $text;
                }

                return '<a href="' .
                    htmlspecialchars($decodedUrl, ENT_QUOTES, 'UTF-8') .
                    '" rel="noopener noreferrer">' .
                    $text .
                    '</a>';
            },
            $str
        ) ?? $str;

        // 5. Put the HTML-encoded args in place of the remaining placeholders
        return strtr($str, array_map(
            static fn(string $value): string => htmlentities($value, ENT_QUOTES, 'UTF-8'),
            $values
        ));
    }

    /**
     * Replace the printf-style specifiers of $str with placeholders, one specifier at a time
     *
     * A specifier is "%", an optional "N$" position, optional "-", "+", "0" flags, an optional
     * width and precision, and a conversion letter (b c d e E f F g G o s u x X). "%%" gives "%".
     * Positional specifiers do not move the sequential counter. Anything else, and a specifier
     * with no matching arg, is left as is: vsprintf() would mangle a stray "%" ("50% off") and
     * throw a ValueError on a missing arg. (The "'c" padding char is not supported: the
     * template is HTML-escaped first, so its quote is already "&#039;".)
     *
     * Each substituted specifier becomes "<N>", and $values["<N>"] holds the raw arg formatted
     * by sprintf(). The caller encodes the values.
     *
     * @param string $str
     * @param array<mixed> $args The raw args, used in order (keys are ignored)
     * @param array<string, string> $values Receives the formatted args, keyed by placeholder
     * @param-out array<string, string> $values
     * @return string
     */
    private static function substituteArgs(string $str, array $args, array &$values): string
    {
        $args = array_values($args);
        $next = 0;

        return preg_replace_callback(
            '/%(?:%|(?:([1-9][0-9]*+)\$)?+([-+0]*+[0-9]*+(?:\.[0-9]++)?+[bcdeEfFgGosuxX]))/',
            static function (array $m) use ($args, &$next, &$values): string {
                // No specifier group: the match is "%%".
                if ($m[2] === null) {
                    return '%';
                }

                $index = $m[1] !== null ? (int)$m[1] - 1 : $next++;
                if (!array_key_exists($index, $args)) {
                    return $m[0];
                }

                $placeholder = '<' . count($values) . '>';
                $values[$placeholder] = sprintf('%' . $m[2], (string)($args[$index] ?? ''));

                return $placeholder;
            },
            $str,
            flags: PREG_UNMATCHED_AS_NULL
        ) ?? $str;
    }

    /**
     * Escapes a string for UTF-8 HTML displaying
     *
     * This is a quick macro for escaping strings designed
     * to be shown in a UTF-8 HTML environment. Its options
     * are otherwise limited by design
     *
     * @param string $str The string to escape
     * @param int $flags A bitmask of `htmlentities()` compatible flags
     *
     * @return string
     */
    public static function escape(string $str, int $flags = ENT_QUOTES): string
    {
        return htmlentities($str, $flags, 'UTF-8');
    }

    /**
     * Redirects the request to the current URL
     *
     * @return static
     * @throws LockedResponseException If the response is locked
     */
    public function refresh(): static
    {
        assert($this->response !== null);
        assert($this->request !== null);

        $this->response->redirect(
            $this->request->uri()
        );

        return $this;
    }

    /**
     * Redirects the request back to the referrer
     *
     * @return static
     * @throws LockedResponseException If the response is locked
     */
    public function back(): static
    {
        assert($this->request !== null);
        assert($this->response !== null);

        $referer = $this->request->server()->get('HTTP_REFERER');

        if (null !== $referer) {
            $this->response->redirect($referer);
        } else {
            $this->refresh();
        }

        return $this;
    }

    /**
     * Get (or set) the view's layout
     *
     * Simply calling this method without any arguments returns the current layout.
     * Calling with an argument, however, sets the layout to what was provided by the argument.
     *
     * @param ?string $layout The layout of the view
     *
     * @return string|null|static
     */
    public function layout(?string $layout = null): string|null|static
    {
        if (null !== $layout) {
            $this->layout = $layout;

            return $this;
        }

        return $this->layout;
    }

    /**
     * Renders the current view
     *
     * @return void
     */
    public function yieldView(): void
    {
        require $this->view;
    }

    /**
     * Renders a view + optional layout
     *
     * @param string $view The view to render
     * @param array<string, mixed> $data The data to render in the view
     *
     * @return void
     * @throws LockedResponseException If the response is locked
     */
    public function render(string $view, array $data = []): void
    {
        $original_view = $this->view;

        if (!empty($data)) {
            $this->shared_data->merge($data);
        }

        $this->view = $view;

        if (null === $this->layout) {
            $this->yieldView();
        } else {
            require $this->layout;
        }

        if (null !== $this->response && false !== $this->response->chunked) {
            $this->response->chunk();
        }

        // restore state for parent render()
        $this->view = $original_view;
    }

    /**
     * Renders a view without a layout
     *
     * @param string $view The view to render
     * @param array<string, mixed> $data The data to render in the view
     *
     * @return void
     * @throws LockedResponseException
     */
    public function partial(string $view, array $data = []): void
    {
        $layout = $this->layout;
        $this->layout = null;
        $this->render($view, $data);
        $this->layout = $layout;
    }

    /**
     * Add a custom validator for our validation method
     *
     * @param string $method The name of the validator method
     * @param callable $callback The callback to perform on validation
     *
     * @return void
     */
    public function addValidator(string $method, callable $callback): void
    {
        Validator::addValidator($method, $callback);
    }

    /**
     * Start a validator chain for the specified string
     *
     * @param string|null $string $string The string to validate
     * @param string|null $err The custom exception message to throw
     *
     * @return Validator
     */
    public function validate(?string $string, ?string $err = null): Validator
    {
        return new Validator($string, $err);
    }

    /**
     * Start a validator chain for the specified parameter
     *
     * @param string|null $param The name of the parameter to validate
     * @param string|null $err The custom exception message to throw
     *
     * @return Validator
     */
    public function validateParam(?string $param, ?string $err = null): Validator
    {
        assert($this->request !== null);

        $value = $param !== null ? $this->request->param($param) : null;
        // An array (e.g. "?id[]=1") has no string form: casting it gives "Array" (with a warning),
        // and that string would be validated. Validate null instead.
        return $this->validate(is_scalar($value) ? (string)$value : null, $err);
    }


    /**
     * Magic "__isset" method
     *
     * Allows the ability to arbitrarily check the existence of shared data
     * from this instance while treating it as an instance property
     *
     * @param string $key The name of the shared data
     *
     * @return boolean
     */
    public function __isset(string $key)
    {
        return $this->shared_data->exists($key);
    }

    /**
     * Magic "__get" method
     *
     * Allows the ability to arbitrarily request shared data from this instance
     * while treating it as an instance property
     *
     * @param string $key The name of the shared data
     *
     * @return string
     */
    public function __get(string $key)
    {
        return $this->shared_data->get($key);
    }

    /**
     * Magic "__set" method
     *
     * Allows the ability to arbitrarily set shared data from this instance
     * while treating it as an instance property
     *
     * @param string $key The name of the shared data
     * @param mixed $value The value of the shared data
     *
     * @return void
     */
    public function __set(string $key, mixed $value)
    {
        $this->shared_data->set($key, $value);
    }

    /**
     * Magic "__unset" method
     *
     * Allows the ability to arbitrarily remove shared data from this instance
     * while treating it as an instance property
     *
     * @param string $key The name of the shared data
     *
     * @return void
     */
    public function __unset(string $key)
    {
        $this->shared_data->remove($key);
    }
}
