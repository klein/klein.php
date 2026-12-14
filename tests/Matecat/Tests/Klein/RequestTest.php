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

use Klein\Request;
use Matecat\Tests\Klein;
use Matecat\Tests\Klein\Mocks\MockRequestFactory;
use InvalidArgumentException;

/**
 * RequestTest
 */
class RequestTest extends Klein\AbstractKleinTestCase
{

    public function testConstructorAndGetters(): void
    {
        // Test data
        $params_get = ['a_get_key_name' => 'value'];
        $params_post = ['a_post_key_name' => 'value'];
        $cookies = ['a_cookie_key_name' => 'value'];
        $server = ['a_server_key_name' => 'value'];
        $files = json_decode(
            '{
                "file": {
                    "name": [
                        "ICU - EN.jsont2"
                    ],
                    "full_path": [
                        "ICU - EN.jsont2"
                    ],
                    "type": [
                        "application\/octet-stream"
                    ],
                    "tmp_name": [
                        "\/tmp\/phprv3qbM"
                    ],
                    "error": [
                        0
                    ],
                    "size": [
                        6633
                    ]
                },
                "file1": {
                    "name": "Multiple ICU cases - EN.txt",
                    "full_path": "Multiple ICU cases - EN.txt",
                    "type": "text\/plain",
                    "tmp_name": "\/tmp\/phpT7J0qV",
                    "error": 0,
                    "size": 1165
                }
            }',
            true
        );
        $body = 'body';

        // Create the request
        $request = new Request(
            $params_get,
            $params_post,
            $cookies,
            $server,
            $files,
            $body
        );

        // Make sure our data's the same
        $this->assertSame($params_get, $request->paramsGet()->all());
        $this->assertSame($params_post, $request->paramsPost()->all());
        $this->assertSame($cookies, $request->cookies()->all());
        $this->assertSame($server, $request->server()->all());
        $this->assertSame($files, $request->files()->all());
        $this->assertSame($body, $request->body());
    }

    public function testGlobalsCreation(): void
    {
        // Create a unique key
        $key = uniqid();

        // Test data
        $_GET = array_merge($_GET, [$key => 'get']);
        $_POST = array_merge($_POST, [$key => 'post']);
        $_COOKIE = array_merge($_COOKIE, [$key => 'cookies']);
        $_SERVER = array_merge($_SERVER, [$key => 'server']);
        $_FILES = array_merge($_FILES, [$key => 'files']);

        // Create the request
        $request = Request::createFromGlobals();

        // Make sure our data's the same
        $this->assertSame($_GET[$key], $request->paramsGet()->get($key));
        $this->assertSame($_POST[$key], $request->paramsPost()->get($key));
        $this->assertSame($_COOKIE[$key], $request->cookies()->get($key));
        $this->assertSame($_SERVER[$key], $request->server()->get($key));
        $this->assertSame($_FILES[$key], $request->files()->get($key));
    }

    public function testUniversalParams(): void
    {
        // Test data
        $params_get = ['page' => '2', 'per_page' => '10', 'num' => '1', 'extra_a' => 'ok', 'empty' => '', 'blank' => ''];
        $params_post = ['first_name' => 'Trevor', 'last_name' => 'Suarez', 'num' => '2', 'extra_b' => 'hmm', 'extra_c' => 'thing'];
        $cookies = ['user' => 'Rican7', 'PHPSESSID' => 'randomstring', 'num' => '3', 'extra_d' => 'dog'];
        $named = ['id' => '1f8ae', 'num' => '4'];

        // Create the request
        $request = new Request(
            $params_get,
            $params_post,
            $cookies
        );

        // Set our named params
        $request->paramsNamed()->replace($named);

        // Merge our params for our expected results (cookies first: GET and POST override them)
        $params = array_merge($cookies, $params_get, $params_post, $named);

        $this->assertSame($params, $request->params());
        $this->assertSame($params['num'], $request->param('num'));
        $this->assertSame(null, $request->param('thisdoesntexist'));
    }

    public function testUniversalParamsWithFilter(): void
    {
        // Test data
        $params_get = ['page' => '2', 'per_page' => '10', 'num' => '1', 'extra_a' => 'ok', 'empty' => '', 'blank' => ''];
        $params_post = ['first_name' => 'Trevor', 'last_name' => 'Suarez', 'num' => '2', 'extra_b' => 'hmm', 'extra_c' => 'thing'];
        $cookies = ['user' => 'Rican7', 'PHPSESSID' => 'randomstring', 'num' => '3', 'extra_d' => 'dog'];

        // Create our filter and expected results
        $filter = ['page', 'user', 'num', 'this-key-never-showed-up-anywhere'];
        $expected = ['page' => '2', 'user' => 'Rican7', 'num' => '2', 'this-key-never-showed-up-anywhere' => null];

        // Create the request
        $request = new Request(
            $params_get,
            $params_post,
            $cookies
        );

        $this->assertSame($expected, $request->params($filter));
    }

    public function testMagic(): void
    {
        // Test data
        $params = ['page' => '2', 'per_page' => '10', 'num' => '1'];

        // Create the request
        $request = new Request($params);

        // Test Exists
        $this->assertTrue(isset($request->per_page));

        // Test Getter
        $this->assertSame($params['per_page'], $request->per_page);

        // Test Setter
        $this->assertSame($request->test = '#yup', $request->param('test')); // @phpstan-ignore property.notFound

        // Test Unsetter
        unset($request->test);
        $this->assertNull($request->param('test'));
    }

    public function testSecure(): void
    {
        $request = new Request();
        $request->server()->set('HTTPS', true);

        $this->assertTrue($request->isSecure());
    }

    public function testIp(): void
    {
        // Test data
        $ip = '127.0.0.1';

        $request = new Request();
        $request->server()->set('REMOTE_ADDR', $ip);

        $this->assertSame($ip, $request->ip());
    }

    public function testUserAgent(): void
    {
        // Test data
        $user_agent = 'phpunittt';

        $request = new Request();
        $request->headers()->set('USER_AGENT', $user_agent);

        $this->assertSame($user_agent, $request->userAgent());
    }

    public function testUri(): void
    {
        // Test data
        $uri = 'localhostofthingsandstuff';
        $query = '?q=search';

        $request = new Request();
        $request->server()->set('REQUEST_URI', $uri . $query);

        $this->assertSame($uri . $query, $request->uri());
    }

    public function testPathname(): void
    {
        // Test data
        $uri = 'localhostofthingsandstuff';
        $query = '?q=search';

        $request = new Request();
        $request->server()->set('REQUEST_URI', $uri . $query);

        $this->assertSame($uri, $request->pathname());
    }

    public function testBody(): void
    {
        // Test data
        $body = '_why is an interesting guy<br> - Trevor';

        // Blank constructor
        $request = new Request();

        $this->assertEmpty($request->body());

        // In constructor
        $request = new Request([], [], [], [], [], $body);

        $this->assertSame($body, $request->body());
    }

    public function testMethod(): void
    {
        // Test data
        $method = 'PATCH';

        $request = new Request();
        $request->server()->set('REQUEST_METHOD', $method);

        $this->assertSame($method, $request->httpMethod());
        $this->assertTrue($request->httpMethod($method));
        $this->assertTrue($request->httpMethod(strtolower($method)));
    }

    public function testMethodOverride(): void
    {
        // Test data
        $method = 'POST';
        $override_method = 'TRACE';
        $weird_override_method = 'DELETE';

        $request = new Request();
        $request->server()->set('REQUEST_METHOD', $method);
        $request->server()->set('X_HTTP_METHOD_OVERRIDE', $override_method);

        $this->assertSame($override_method, $request->httpMethod());
        $this->assertTrue($request->httpMethod($override_method));
        $this->assertTrue($request->httpMethod(strtolower($override_method)));

        $request->server()->remove('X_HTTP_METHOD_OVERRIDE');
        $request->paramsPost()->set('_method', $weird_override_method);

        $this->assertSame($weird_override_method, $request->httpMethod());
        $this->assertTrue($request->httpMethod($weird_override_method));
        $this->assertTrue($request->httpMethod(strtolower($weird_override_method)));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testQueryModify(): void
    {
        $test_uri = '/test?query';
        $query_string = 'search=string&page=2&per_page=3';
        $test_one = '';
        $test_two = '';
        $test_three = '';

        $request = new Request();
        $request->server()->set('REQUEST_URI', $test_uri);
        $request->server()->set('QUERY_STRING', $query_string);

        $this->klein_app->respond(
            callback: function (Request $request, $response, $service) use (&$test_one, &$test_two, &$test_three) {
                // Add a new var
                $test_one = $request->query('test', 'dog');

                // Modify a current var
                $test_two = $request->query('page', 7);

                // Modify a current var
                $test_three = $request->query(['per_page' => '10']);
            }
        );

        $this->klein_app->dispatch($request);

        $expected_uri = parse_url($this->klein_app->request()->uri(), PHP_URL_PATH);

        $this->assertSame(
            $expected_uri . '?' . $query_string . '&test=dog',
            $test_one
        );

        $this->assertSame(
            $expected_uri . '?' . str_replace('page=2', 'page=7', $query_string),
            $test_two
        );

        $this->assertSame(
            $expected_uri . '?' . str_replace('per_page=3', 'per_page=10', $query_string),
            $test_three
        );
    }

    /**
     * @throws \Random\RandomException
     */
    public function testId(): void
    {
        // Create two requests
        $request_one = new Request();
        $request_two = new Request();

        // Make sure the ID's aren't null
        $this->assertNotNull($request_one->id());
        $this->assertNotNull($request_two->id());

        // Make sure that multiple calls yield the same result
        $this->assertSame($request_one->id(), $request_one->id());
        $this->assertSame($request_two->id(), $request_two->id());

        // Make sure the ID's are unique to each request
        $this->assertNotSame($request_one->id(), $request_two->id());
    }

    public function testMockFactory(): void
    {
        // Test data
        $uri = '/test/uri';
        $method = 'OPTIONS';
        // Test data
        $params = ['a_get_key_name' => 'value'];
        $cookies = ['a_cookie_key_name' => 'value'];
        $server = ['a_server_key_name' => 'value'];
        $files = json_decode(
            '{
                "file": {
                    "name": [
                        "ICU - EN.jsont2"
                    ],
                    "full_path": [
                        "ICU - EN.jsont2"
                    ],
                    "type": [
                        "application\/octet-stream"
                    ],
                    "tmp_name": [
                        "\/tmp\/phprv3qbM"
                    ],
                    "error": [
                        0
                    ],
                    "size": [
                        6633
                    ]
                },
                "file1": {
                    "name": "Multiple ICU cases - EN.txt",
                    "full_path": "Multiple ICU cases - EN.txt",
                    "type": "text\/plain",
                    "tmp_name": "\/tmp\/phpT7J0qV",
                    "error": 0,
                    "size": 1165
                }
            }',
            true
        );
        $body = 'body';

        // Create the request
        $request = MockRequestFactory::create(
            $uri,
            $method,
            $params,
            $cookies,
            $server,
            $files,
            $body
        );

        // Make sure our data's the same
        $this->assertSame($uri, $request->uri());
        $this->assertSame($method, $request->httpMethod());
        $this->assertSame($params, $request->paramsGet()->all());

        $this->assertSame([], $request->paramsPost()->all());
        $this->assertSame([], $request->paramsNamed()->all());
        $this->assertSame($cookies, $request->cookies()->all());
        $this->assertContains(array_values($cookies)[0], $request->params());
        $this->assertContains(array_values($server)[0], $request->server()->all());
        $this->assertSame($files, $request->files()->all());
        $this->assertSame($body, $request->body());
    }
}
