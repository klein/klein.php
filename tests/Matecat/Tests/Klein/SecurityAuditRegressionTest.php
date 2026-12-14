<?php

declare(strict_types=1);

namespace Matecat\Tests\Klein;

use InvalidArgumentException;
use Klein\Exceptions\RoutePathCompilationException;
use Klein\Request;
use Klein\Response;
use Klein\ServiceProvider;
use Matecat\Tests\Klein\Mocks\MockRequestFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * Regression tests for the findings of the 2026-12-08 security audit
 * (H1-H5, M6-M8). Each test reproduces the verified exploit or failure.
 */
class SecurityAuditRegressionTest extends AbstractKleinTestCase
{
    // ---------------------------------------------------------------
    // H1: route match state must not leak across dispatch() calls
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testMethodRestrictionHoldsOnSecondDispatchOfSameUri(): void
    {
        $this->klein_app->respond(
            'POST',
            '/admin/purge',
            function (Request $request): void {
                echo 'purge-ran-on:' . $request->httpMethod();
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'purge-ran-on:POST',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin/purge', 'POST'))
        );

        $this->assertSame(
            '405',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin/purge', 'GET'))
        );
        $this->assertSame('POST', $this->klein_app->response()->headers()->get('Allow'));
    }

    /**
     * @throws Throwable
     */
    public function testMethodRestrictionHoldsForDynamicRouteOnSecondDispatch(): void
    {
        $this->klein_app->respond(
            'DELETE',
            '/users/[i:id]',
            function (Request $request): void {
                echo 'deleted-' . $request->param('id');
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'deleted-7',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/7', 'DELETE'))
        );
        $this->assertSame(
            '405',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/7', 'GET'))
        );
    }

    /**
     * @throws Throwable
     */
    public function testMethodRestrictionHoldsForCustomRegexRouteOnSecondDispatch(): void
    {
        $this->klein_app->respond(
            'POST',
            '@^/rpc/(?P<op>[a-z]+)$',
            function (Request $request): void {
                echo 'rpc-' . $request->param('op');
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'rpc-wipe',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/rpc/wipe', 'POST'))
        );
        $this->assertSame(
            '405',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/rpc/wipe', 'GET'))
        );
    }

    // ---------------------------------------------------------------
    // H2: markdown() must block dangerous schemes hidden behind C0 controls
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function controlCharSchemeProvider(): array
    {
        return [
            'leading SOH' => ["[c](\x01javascript:alert(1))"],
            'leading NUL' => ["[c](\x00javascript:alert(1))"],
            'leading US' => ["[c](\x1Fjavascript:alert(1))"],
            'leading ESC data' => ["[c](\x1Bdata:text/html;base64,PHNjcmlwdD4=)"],
            'embedded tab' => ["[c](java\tscript:alert(1))"],
            'embedded DEL' => ["[c](\x7Fvbscript:msgbox(1))"],
        ];
    }

    #[DataProvider('controlCharSchemeProvider')]
    public function testMarkdownBlocksSchemesHiddenBehindControlChars(string $input): void
    {
        $result = ServiceProvider::markdown($input);

        $this->assertStringNotContainsString('<a ', $result);
        $this->assertStringNotContainsString('href', $result);
    }

    public function testMarkdownStillRendersSafeLinks(): void
    {
        $this->assertSame(
            '<a href="https://example.com/a?b=c" rel="noopener noreferrer">x</a>',
            ServiceProvider::markdown('[x](https://example.com/a?b=c)')
        );
    }

    // ---------------------------------------------------------------
    // H3: JSONP prefix must be a JavaScript identifier path
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function maliciousJsonpPrefixProvider(): array
    {
        return [
            'script breakout' => ['alert(1)//</script><script>alert(2)'],
            'call expression' => ['alert(1)'],
            'statement injection' => ['x;alert(1);y'],
            'empty' => [''],
            'leading digit' => ['1abc'],
            'trailing dot' => ['a.'],
            'whitespace' => ['a b'],
            'newline' => ["cb\nalert(1)"],
            'trailing newline' => ["cb\n"],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('maliciousJsonpPrefixProvider')]
    public function testJsonRejectsMaliciousJsonpPrefix(string $prefix): void
    {
        $response = new Response();

        $this->expectException(InvalidArgumentException::class);

        $response->json(['a' => 1], $prefix);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validJsonpPrefixProvider(): array
    {
        return [
            'plain' => ['callback'],
            'jquery style' => ['jQuery3410_1733680000000'],
            'dollar' => ['$cb'],
            'namespaced' => ['app.handlers.onData'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('validJsonpPrefixProvider')]
    public function testJsonAcceptsValidJsonpPrefix(string $prefix): void
    {
        $this->klein_app->respond(
            callback: function (Request $_request, Response $response) use ($prefix): void {
                $response->json(['a' => 1], $prefix);
            }
        );

        $this->assertSame(
            $prefix . '({"a":1});',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/'))
        );
    }

    // ---------------------------------------------------------------
    // H4: negated custom-regex routes must negate
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testNegatedCustomRegexDoesNotFireOnMatchingUri(): void
    {
        $this->klein_app->respond(
            path: '!@^/internal',
            callback: function (): void {
                echo 'gate';
            }
        );
        $this->klein_app->respond(
            path: '/[**:rest]',
            callback: function (): void {
                echo 'page';
            }
        );

        $this->assertSame('page', $this->dispatchAndReturnOutput(MockRequestFactory::create('/internal/x')));
        $this->assertSame('gatepage', $this->dispatchAndReturnOutput(MockRequestFactory::create('/public')));
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedNegatedCustomRegexDoesNotFireOnMatchingUri(): void
    {
        $this->klein_app->with(
            '/ns',
            function (): void {
                $this->klein_app->respond(
                    path: '!@/foo',
                    callback: function (): void {
                        echo 'gate';
                    }
                );
                $this->klein_app->respond(
                    path: '/[*:rest]',
                    callback: function (): void {
                        echo 'page';
                    }
                );
            }
        );

        $this->assertSame('page', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/foo')));
        $this->assertSame('gatepage', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/bar')));
    }

    // ---------------------------------------------------------------
    // H5: a namespaced "*" route matches the whole namespace
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testNamespacedCatchAllGuardsEveryRouteInNamespace(): void
    {
        $this->klein_app->with(
            '/admin',
            function (): void {
                $this->klein_app->respond(
                    callback: function (): void {
                        echo 'gate-';
                    }
                );
                $this->klein_app->respond(
                    path: '/users',
                    callback: function (): void {
                        echo 'users';
                    }
                );
                $this->klein_app->respond(
                    path: '/users/[i:id]',
                    callback: function (Request $request): void {
                        echo 'user' . $request->param('id');
                    }
                );
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame('gate-users', $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin/users')));
        $this->assertSame('gate-user9', $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin/users/9')));
        $this->assertSame('gate-404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin')));
        $this->assertSame('gate-404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin/')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/administrator')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/other')));
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedCatchAllUnderDynamicNamespace(): void
    {
        $this->klein_app->with(
            '/org/[i:org_id]',
            function (): void {
                $this->klein_app->respond(
                    callback: function (Request $request): void {
                        echo 'gate' . $request->param('org_id') . '-';
                    }
                );
                $this->klein_app->respond(
                    path: '/projects',
                    callback: function (): void {
                        echo 'projects';
                    }
                );
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'gate42-projects',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/org/42/projects'))
        );
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/org/abc/projects')));
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedCatchAllWithTrailingSlashNamespace(): void
    {
        $this->klein_app->with(
            '/admin/',
            function (): void {
                $this->klein_app->respond(
                    callback: function (): void {
                        echo 'gate-';
                    }
                );
                $this->klein_app->respond(
                    path: 'users',
                    callback: function (): void {
                        echo 'users';
                    }
                );
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame('gate-users', $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin/users')));
        $this->assertSame('gate-404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin')));
        $this->assertSame('gate-404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/admin/')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/administrator')));
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedCatchAllUnderRootNamespaceMatchesEveryPath(): void
    {
        $this->klein_app->with(
            '/',
            function (): void {
                $this->klein_app->respond(
                    callback: function (): void {
                        echo 'gate-';
                    }
                );
                $this->klein_app->respond(
                    path: 'users',
                    callback: function (): void {
                        echo 'users';
                    }
                );
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame('gate-users', $this->dispatchAndReturnOutput(MockRequestFactory::create('/users')));
        $this->assertSame('gate-404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/other/path')));
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedCatchAllWithInvalidNamespaceRegexFailsToCompile(): void
    {
        $this->klein_app->with(
            '/users/[i:id]/friends/[i:id]',
            function (): void {
                $this->klein_app->respond(
                    callback: function (): void {
                        echo 'never';
                    }
                );
            }
        );

        $this->expectException(RoutePathCompilationException::class);

        $this->klein_app->dispatch(MockRequestFactory::create('/users/1/friends/2'));
    }

    /**
     * Namespaced custom regex routes stay anchored at the namespace (unchanged behavior,
     * the H4 compiler change shares this code path).
     *
     * @throws Throwable
     */
    public function testNamespacedCustomRegexIsAnchoredAtNamespace(): void
    {
        $this->klein_app->with(
            '/ns',
            function (): void {
                $this->klein_app->respond(
                    path: '@/re',
                    callback: function (): void {
                        echo 're';
                    }
                );
            }
        );
        $this->registerHttpErrorEcho();

        $this->assertSame('re', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/re')));
        $this->assertSame('re', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/a/re')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/x/ns/re')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/x/re')));
    }

    // ---------------------------------------------------------------
    // M6: userAgent() reads the normalized header
    // ---------------------------------------------------------------

    public function testUserAgentFromServerGlobals(): void
    {
        $request = new Request([], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 test']);

        $this->assertSame('Mozilla/5.0 test', $request->userAgent());
    }

    public function testUserAgentPrefersNormalizedHeaderOverLegacyKey(): void
    {
        $request = new Request([], [], [], ['HTTP_USER_AGENT' => 'from-server']);
        $request->headers()->set('USER_AGENT', 'legacy-key');

        $this->assertSame('from-server', $request->userAgent());
    }

    public function testUserAgentLegacyKeyStillWorks(): void
    {
        $request = new Request();
        $request->headers()->set('USER_AGENT', 'legacy-key');

        $this->assertSame('legacy-key', $request->userAgent());
    }

    public function testUserAgentMissingReturnsEmptyString(): void
    {
        $request = new Request();

        $this->assertSame('', $request->userAgent());
    }

    // ---------------------------------------------------------------
    // M7: with() restores the namespace when the route block throws
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testWithRestoresNamespaceAfterException(): void
    {
        try {
            $this->klein_app->with(
                '/api',
                function (): void {
                    throw new RuntimeException('boom');
                }
            );
            $this->fail('Exception expected');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $route = $this->klein_app->respond(
            path: '/ping',
            callback: function (): void {
                echo 'pong';
            }
        );

        $this->assertSame('', $route->namespace);
        $this->assertSame('pong', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ping')));
    }

    // ---------------------------------------------------------------
    // M8: with() includes a route file once per namespace
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testWithIncludesSameRouteFileUnderTwoNamespaces(): void
    {
        $file = static::getTestFilePath('/routes/random.php');

        $this->klein_app->with('/first', $file);
        $this->klein_app->with('/second', $file);

        $this->assertSame('yup', $this->dispatchAndReturnOutput(MockRequestFactory::create('/first/testing')));
        $this->assertSame('yup', $this->dispatchAndReturnOutput(MockRequestFactory::create('/second/testing')));
    }
}
