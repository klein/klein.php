<?php

declare(strict_types=1);

namespace Matecat\Tests\Klein;

use Exception;
use Klein\Exceptions\UnhandledException;
use Klein\Request;
use Klein\Response;
use Klein\ResponseCookie;
use Klein\ServiceProvider;
use Matecat\Tests\Klein\Mocks\MockRequestFactory;
use Throwable;

/**
 * Tests written from Infection's escaped mutants.
 *
 * Each test pins a behavior that the suite executed but did not assert, selected
 * because it affects routing, HTTP semantics, error handling, validation or
 * security. Mutants on error-message wording, pure optimizations (radix pruning,
 * regex cache, compiler fast path), fluent "return $this" and functions that
 * cannot be observed from the CLI (header(), setcookie(), flush()) are out of scope.
 */
class MutationCoverageTest extends AbstractKleinTestCase
{
    // ---------------------------------------------------------------
    // Dispatch: HTTP method semantics
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testHeadMatchesRouteDeclaringGetInMethodArray(): void
    {
        $this->klein_app->respond(['GET', 'POST'], '/res', function (): void {
            echo 'res';
        });
        $this->registerHttpErrorEcho();

        // HEAD responses carry no body: the match shows in the status code.
        $this->dispatchAndReturnOutput(MockRequestFactory::create('/res', 'HEAD'));

        $this->assertSame(200, $this->klein_app->response()->code());
    }

    /**
     * @throws Throwable
     */
    public function testHeadDoesNotMatchMethodArrayWithoutGetOrHead(): void
    {
        $this->klein_app->respond(['POST', 'PUT'], '/res', function (): void {
            echo 'res';
        });
        $this->registerHttpErrorEcho();

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/res', 'HEAD'));

        $this->assertSame(405, $this->klein_app->response()->code());
        $this->assertSame('POST, PUT', $this->klein_app->response()->headers()->get('Allow'));
    }

    /**
     * @throws Throwable
     */
    public function testAllowHeaderListsMethodsOfAllRoutesOnThePath(): void
    {
        $this->klein_app->respond('GET', '/res', function (): void {
        });
        $this->klein_app->respond('POST', '/res', function (): void {
        });
        $this->klein_app->respond('GET', '/res', function (): void {
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('405', $this->dispatchAndReturnOutput(MockRequestFactory::create('/res', 'DELETE')));
        $this->assertSame('GET, POST', $this->klein_app->response()->headers()->get('Allow'));
    }

    /**
     * A custom-regex route that does not match the URI must not turn a 404 into a 405.
     *
     * @throws Throwable
     */
    public function testNonMatchingCustomRegexRouteDoesNotCauseMethodNotAllowed(): void
    {
        $this->klein_app->respond('GET', '@^/re$', function (): void {
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/other', 'POST')));
        $this->assertNull($this->klein_app->response()->headers()->get('Allow'));
    }

    // ---------------------------------------------------------------
    // Dispatch: route matching
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testNegatedDynamicRouteDoesNotFireOnMatchingUri(): void
    {
        $this->klein_app->respond(path: '!/users/[i:id]', callback: function (): void {
            echo 'not-user';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/5')));
        $this->assertSame('not-user', $this->dispatchAndReturnOutput(MockRequestFactory::create('/other')));
    }

    /**
     * A static path whose second character is "@" is not a custom regex.
     *
     * @throws Throwable
     */
    public function testStaticPathWithAtSignIsMatchedLiterally(): void
    {
        $this->klein_app->respond(path: '/@me', callback: function (): void {
            echo 'me';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('me', $this->dispatchAndReturnOutput(MockRequestFactory::create('/@me')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/x@me')));
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedCustomRegexAnchoring(): void
    {
        $this->klein_app->with('/ns', function (): void {
            $this->klein_app->respond(path: '@^/posts$', callback: function (): void {
                echo 'anchored;';
            });
            $this->klein_app->respond(path: '@/tags$', callback: function (): void {
                echo 'floating;';
            });
            $this->klein_app->respond(path: '!@/foo', callback: function (): void {
                echo 'not-foo;';
            });
        });
        $this->registerHttpErrorEcho();

        // "@^..." anchors right after the namespace
        $this->assertSame('anchored;not-foo;', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/posts')));
        $this->assertSame('not-foo;', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/a/posts')));
        // "@/..." may appear deeper, but the leading "/" of the pattern is kept
        $this->assertSame('floating;not-foo;', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/a/tags')));
        $this->assertSame('not-foo;', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/atags')));
        // "!@/foo" keeps its leading "/" too: "/ns/xfoo" does not match, so the route fires
        $this->assertSame('not-foo;', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/xfoo')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/foo')));
    }

    /**
     * Named params already on the Request must not leak into a route that captures none.
     *
     * @throws Throwable
     */
    public function testDispatchResetsNamedParamsOfTheRequest(): void
    {
        $this->klein_app->respond(path: '/plain', callback: function (Request $request): void {
            echo var_export($request->param('id'), true);
        });

        $request = MockRequestFactory::create('/plain');
        $request->paramsNamed()->set('id', 'stale');

        $this->assertSame('NULL', $this->dispatchAndReturnOutput($request));
    }

    // ---------------------------------------------------------------
    // Error handling
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testUnhandledExceptionSetsStatus500(): void
    {
        $this->klein_app->respond(callback: function (): void {
            throw new Exception('boom');
        });

        try {
            $this->klein_app->dispatch(MockRequestFactory::create('/'));
            $this->fail('UnhandledException expected');
        } catch (UnhandledException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(500, $this->klein_app->response()->code());
    }

    /**
     * @throws Throwable
     */
    public function testErrorCallbackLocksTheResponse(): void
    {
        $this->klein_app->onError(function (): void {
            echo 'handled';
        });
        $this->klein_app->respond(callback: function (): void {
            throw new Exception('boom');
        });

        $this->assertSame('handled', $this->dispatchAndReturnOutput(MockRequestFactory::create('/')));
        $this->assertTrue($this->klein_app->response()->isLocked());
    }

    /**
     * A string error callback is a redirect target. Error callbacks form a stack, so the
     * last one registered runs, and it is the only one.
     *
     * @throws Throwable
     */
    public function testStringErrorCallbackRedirectsToLastRegisteredTargetAndLocks(): void
    {
        $this->klein_app->onError('/first');
        $this->klein_app->onError('/second');
        $this->klein_app->respond(callback: function (): void {
            throw new Exception('boom');
        });

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/'));

        $this->assertSame(302, $this->klein_app->response()->code());
        $this->assertSame('/second', $this->klein_app->response()->headers()->get('Location'));
        $this->assertTrue($this->klein_app->response()->isLocked());
        $this->assertSame(['info' => ['boom']], $this->klein_app->service()->flashes());

        session_destroy();
    }

    // ---------------------------------------------------------------
    // Request
    // ---------------------------------------------------------------

    public function testMethodOverrideAppliesOnlyToPost(): void
    {
        $get = MockRequestFactory::create('/', 'GET', ['_method' => 'DELETE']);
        $this->assertSame('GET', $get->httpMethod());

        $post = MockRequestFactory::create('/', 'POST', ['_method' => 'delete']);
        $this->assertSame('DELETE', $post->httpMethod());
        $this->assertSame('POST', $post->httpMethod(null, false));
    }

    public function testParamsMaskWithoutNullFillOmitsMissingKeys(): void
    {
        $request = MockRequestFactory::create('/', 'GET', ['a' => '1']);

        $this->assertSame(['a' => '1'], $request->params(['a', 'missing'], false));
        $this->assertSame(['a' => '1', 'missing' => null], $request->params(['a', 'missing']));
    }

    /**
     * @throws \Random\RandomException
     */
    public function testRequestIdIsHashedByDefault(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string)(new Request())->id());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{13}$/', (string)(new Request())->id(false));
    }

    public function testHeadersCollectOnlyHttpAndContentServerKeys(): void
    {
        $request = new Request([], [], [], [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'example.com',
            'CONTENT_TYPE' => 'text/plain',
            'SERVER_NAME' => 'srv',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.1',
        ]);

        $this->assertSame(
            ['Host' => 'example.com', 'Content-Type' => 'text/plain', 'X-Forwarded-For' => '10.0.0.1'],
            $request->headers()->all()
        );
    }

    // ---------------------------------------------------------------
    // Response
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testFileReplacesBodyDetectsMimeTypeAndDisablesCache(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'klein');
        $this->assertNotFalse($path);
        file_put_contents($path, "plain text content\n");

        try {
            $response = new Response('previous body');

            ob_start();
            $response->file($path, 'report.txt');
            $output = (string)ob_get_clean();

            $this->assertSame("plain text content\n", $output);
            $this->assertSame('text/plain', $response->headers()->get('Content-Type'));
            $this->assertSame('attachment; filename="report.txt"', $response->headers()->get('Content-Disposition'));
            $this->assertSame('no-cache', $response->headers()->get('Pragma'));
            $this->assertSame('no-store, no-cache', $response->headers()->get('Cache-Control'));
        } finally {
            unlink($path);
        }
    }

    /**
     * @throws Throwable
     */
    public function testCookieDefaults(): void
    {
        $response = new Response();

        $response->cookie('session_like', 'v');
        /** @var ResponseCookie $session */
        $session = $response->cookies()->get('session_like');
        $this->assertSame(0, $session->getExpire());
        $this->assertSame('/', $session->getPath());
        $this->assertFalse($session->getSecure());
        $this->assertFalse($session->getHttpOnly());

        $before = time();
        $response->cookie('persistent', 'v', null);
        /** @var ResponseCookie $persistent */
        $persistent = $response->cookies()->get('persistent');
        $thirtyDays = 3600 * 24 * 30;
        $this->assertGreaterThanOrEqual($before + $thirtyDays, $persistent->getExpire());
        $this->assertLessThanOrEqual(time() + $thirtyDays, $persistent->getExpire());

        $bare = new ResponseCookie('bare');
        $this->assertSame(0, $bare->getExpire());
        $this->assertFalse($bare->getSecure());
        $this->assertFalse($bare->getHttpOnly());

        // An explicit null "secure" flag means "not secure"
        $response->cookie('null_secure', 'v', 0, '/', null, null);
        /** @var ResponseCookie $nullSecure */
        $nullSecure = $response->cookies()->get('null_secure');
        $this->assertFalse($nullSecure->getSecure());
    }

    /**
     * @throws Throwable
     */
    public function testRedirectDefaultsTo302(): void
    {
        $response = new Response();
        $response->redirect('/target');

        $this->assertSame(302, $response->code());
    }

    /**
     * @throws Throwable
     */
    public function testFirstChunkSwitchesResponseToChunkedTransfer(): void
    {
        $response = new Response();

        ob_start();
        $response->chunk();
        ob_end_clean();

        $this->assertTrue($response->chunked);
        $this->assertSame('chunked', $response->headers()->get('Transfer-Encoding'));
    }

    // ---------------------------------------------------------------
    // markdown(): XSS hardening
    // ---------------------------------------------------------------

    public function testMarkdownBlocksDangerousSchemesCaseInsensitively(): void
    {
        $this->assertSame('x', ServiceProvider::markdown('[x](JavaScript:void0)'));
        $this->assertSame('x', ServiceProvider::markdown('[x](DATA:text/html,hi)'));
    }

    public function testMarkdownAllowsSchemeNameInsideSafeUrl(): void
    {
        $this->assertSame(
            '<a href="https://example.com/?q=javascript:1" rel="noopener noreferrer">x</a>',
            ServiceProvider::markdown('[x](https://example.com/?q=javascript:1)')
        );
    }

    public function testMarkdownEscapesArguments(): void
    {
        $this->assertSame(
            'Hi &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;',
            ServiceProvider::markdown('Hi %s', ['<script>alert("x")</script>'])
        );
    }

    // ---------------------------------------------------------------
    // Validation
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testIsNullAcceptsEmptyAndMissingValues(): void
    {
        $this->klein_app->respond(callback: function (Request $_request, Response $_response, ServiceProvider $service): void {
            $service->validateParam('empty')->isNull();
            $service->validateParam('missing')->isNull();
            echo 'valid';
        });

        $this->assertSame(
            'valid',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/', 'GET', ['empty' => '']))
        );
    }
}
