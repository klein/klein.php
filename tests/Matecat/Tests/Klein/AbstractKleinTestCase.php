<?php
/**
 * Klein (klein.php) - A fast & flexible router for PHP
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/klein/klein.php
 * @license     MIT
 */

namespace Matecat\Tests\Klein;

use Klein\Exceptions\ValidationException;
use Klein\Klein;
use Klein\Request;
use Klein\Response;
use PHPUnit\Framework\TestCase;
use Throwable;
use InvalidArgumentException;

/**
 * AbstractKleinTestCase
 *
 * Base test class for PHP Unit testing
 */
abstract class AbstractKleinTestCase extends TestCase
{

    /**
     * The automatically created test Klein instance
     * (for easy testing and less boilerplate)
     *
     * @type Klein
     */
    protected Klein $klein_app;


    /**
     * Setup our test
     * (runs before each test)
     *
     * @return void
     * @throws InvalidArgumentException
     */
    protected function setUp(): void
    {
        // Create a new klein app,
        // since we need one pretty much everywhere
        $this->klein_app = new Klein();
    }

    protected static function getTestFile(string $file): string
    {
        return (string)file_get_contents(static::getTestFilePath($file));
    }

    protected static function getTestFilePath(string $file): string
    {
        return __DIR__ . '/../Fixtures/' . $file;
    }

    protected function markTestSkippedInCoverage(): void
    {
        $isCoverage = (bool)count(
            array_filter(
                $_SERVER['argv'],
                fn($arg) => str_contains($arg, 'coverage') && !str_contains($arg, 'no-coverage')
            )
        );

        if ($isCoverage) {
            $this->markTestSkipped(
                'This test is very expensive when coverage is enabled.',
            );
        }
    }

    /**
     * Makes the shared Klein instance echo the HTTP error code (404, 405, ...) it ends with,
     * so a test can assert on the dispatch output alone.
     */
    protected function registerHttpErrorEcho(): void
    {
        $this->klein_app->onHttpError(
            function (int $code): void {
                echo $code;
            }
        );
    }

    /**
     * Quick method for dispatching and returning our output from our shared Klein instance
     *
     * This is mostly useful, since the tests would otherwise have to make a bunch of calls
     * concerning the argument order and constants. DRY, bitch. ;)
     *
     * @param Request $request Custom Klein "Request" object
     * @param Response $response Custom Klein "Response" object
     *
     * @return mixed The output of the dispatch call
     * @throws Throwable
     */
    protected function dispatchAndReturnOutput($request = null, $response = null)
    {
        return $this->klein_app->dispatch(
            $request,
            $response,
            false,
            Klein::DISPATCH_CAPTURE_AND_RETURN
        );
    }

    /**
     * Runs a callable and asserts that the output from the executed callable
     * matches the passed in expected output
     *
     * @param mixed $expected The expected output
     * @param callable $callback The callable function
     * @param string $message (optional) A message to display if the assertion fails
     * @return void
     */
    protected function assertOutputSame($expected, $callback, $message = '')
    {
        // Start our output buffer so we can capture our output
        ob_start();

        call_user_func($callback);

        // Grab our output from our buffer
        $out = ob_get_contents();

        // Clean our buffer and destroy it, so its like no output ever happened. ;)
        ob_end_clean();

        // Use PHPUnit's built in assertion
        $this->assertSame($expected, $out, $message);
    }

    /**
     * Runs a validator check and tells whether it passed
     *
     * @param callable(): mixed $check A call that throws ValidationException when the check fails
     * @return bool
     */
    protected static function validationPasses(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Loads externally defined routes under the filename's namespace
     *
     * @param Klein $app_context The application context to attach the routes to
     * @return array<string>
     */
    protected function loadExternalRoutes(?Klein $app_context = null): array
    {
        // Did we not pass an instance?
        if (is_null($app_context)) {
            $app_context = $this->klein_app;
        }

        $route_directory = __DIR__ . '/routes/';
        $route_files = scandir($route_directory);
        $route_namespaces = array();

        foreach ($route_files as $file) {
            if (is_file($route_directory . $file)) {
                $route_namespace = '/' . basename($file, '.php');
                $route_namespaces[] = $route_namespace;

                $app_context->with($route_namespace, $route_directory . $file);
            }
        }

        return $route_namespaces;
    }
}
