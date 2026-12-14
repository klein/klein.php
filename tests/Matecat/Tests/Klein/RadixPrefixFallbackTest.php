<?php

declare(strict_types=1);

namespace Matecat\Tests\Klein;

use InvalidArgumentException;
use Klein\Exceptions\RoutePathCompilationException;
use Klein\Klein;
use Klein\Request;
use Klein\Routes\Route;
use Klein\Routes\RouteFactory;
use RuntimeException;
use Klein\Tree\RadixRouteIndex;
use Matecat\Tests\Klein\Mocks\MockRequestFactory;
use Throwable;

/**
 * Route selection across radix prefix buckets: "path first, then method".
 *
 * The dispatcher walks the literal prefixes of the URI from the longest to the shortest and
 * stops at the first bucket holding a route whose PATH matches. The HTTP method is checked only
 * after that choice. Before this rule, the first NON-EMPTY bucket was used even when none of its
 * routes matched the path, so an unrelated route could hide a valid one (false 404).
 */
class RadixPrefixFallbackTest extends AbstractKleinTestCase
{
    /**
     * @throws Throwable
     */
    public function testDeeperStaticRouteDoesNotHideShorterDynamicRoute(): void
    {
        $this->klein_app->respond('GET', '/users/[:name]/edit', function (Request $request): void {
            echo 'edit:' . $request->param('name');
        });
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'edit:new',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new/edit'))
        );
    }

    /**
     * @throws Throwable
     */
    public function testUnrelatedRouteUnderDeeperPrefixDoesNotHideDynamicRoute(): void
    {
        $this->klein_app->respond('GET', '/api/[:version]/status', function (Request $request): void {
            echo 'status:' . $request->param('version');
        });
        $this->klein_app->respond('POST', '/api/v2/jobs', function (): void {
            echo 'jobs';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'status:v1',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/api/v1/status'))
        );
        $this->assertSame(
            'status:v2',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/api/v2/status'))
        );
    }

    /**
     * @throws Throwable
     */
    public function testFallbackWorksInsideNamespace(): void
    {
        $this->klein_app->with('/api', function (): void {
            $this->klein_app->respond('GET', '/[:version]/status', function (Request $request): void {
                echo 'status:' . $request->param('version');
            });
            $this->klein_app->respond('POST', '/v2/jobs', function (): void {
                echo 'jobs';
            });
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'status:v2',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/api/v2/status'))
        );
    }

    /**
     * The deepest bucket with a path match wins: the shorter dynamic sibling is not run.
     *
     * @throws Throwable
     */
    public function testDeepestPathMatchWinsOverShorterDynamicRoute(): void
    {
        $this->klein_app->respond('GET', '/users/[:name]', function (): void {
            echo 'profile';
        });
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'new-form',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new'))
        );
        $this->assertSame(
            'profile',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/alice'))
        );
    }

    /**
     * A path match with another method stops the walk: the answer is 405, and the request is
     * not handed to a shorter dynamic route that would accept the method.
     *
     * @throws Throwable
     */
    public function testPathMatchWithOtherMethodAnswers405(): void
    {
        $this->klein_app->respond('GET', '/user/[:key]', function (Request $request): void {
            echo 'uid:' . $request->param('key');
        });
        $this->klein_app->respond('PUT', '/user/metadata', function (): void {
            echo 'metadata-saved';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            '405',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/user/metadata'))
        );
        $this->assertSame('PUT', $this->klein_app->response()->headers()->get('Allow'));

        $this->assertSame(
            'metadata-saved',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/user/metadata', 'PUT'))
        );
        $this->assertSame(
            'uid:abc-def',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/user/abc-def'))
        );
    }

    /**
     * Number of getCompiledRegex() calls made by the routes of the counting factory below.
     */
    public static int $regexLookups = 0;

    /**
     * A route is indexed under its prefix and under every ancestor prefix, so it shows up again
     * in each shorter bucket. A route that failed the path match is not tested a second time.
     *
     * @throws Throwable
     */
    public function testRouteThatFailedThePathMatchIsTestedOnce(): void
    {
        $factory = new class extends RouteFactory {
            public function build(
                callable $callback,
                ?string $path = '*',
                string|array|null $method = null,
                bool $count_match = true,
                ?string $name = null
            ): Route {
                return new class ($callback, $path, $method, $this->namespace, null, $name) extends Route {
                    /**
                     * @throws RoutePathCompilationException
                     * @throws RuntimeException
                     */
                    public function getCompiledRegex(): string
                    {
                        RadixPrefixFallbackTest::$regexLookups++;
                        return parent::getCompiledRegex();
                    }
                };
            }
        };
        $this->klein_app = new Klein(routeFactory: $factory);
        $this->klein_app->respond('GET', '/a/b/c/[i:id]', function (): void {
            echo 'never';
        });
        $this->registerHttpErrorEcho();

        self::$regexLookups = 0;
        // The URI walks the buckets "/a/b/c/", "/a/b/", "/a/" and "/": the route is in all of them.
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/a/b/c/not-an-int')));
        $this->assertSame(1, self::$regexLookups);
    }

    /**
     * @throws Throwable
     */
    public function testNoPathMatchInAnyBucketIs404(): void
    {
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->klein_app->respond('GET', '/users/[:name]/edit', function (): void {
            echo 'edit';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            '404',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new/delete'))
        );
    }

    /**
     * The fallback also applies when the path match is found in a shorter bucket: if that route
     * does not accept the method, the answer is 405 with its methods in "Allow", not 404.
     *
     * @throws Throwable
     */
    public function testPathMatchInShorterBucketWithOtherMethodAnswers405(): void
    {
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->klein_app->respond('PUT', '/users/[:name]/edit', function (Request $request): void {
            echo 'edit:' . $request->param('name');
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            '405',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new/edit'))
        );
        $this->assertSame('PUT', $this->klein_app->response()->headers()->get('Allow'));

        $this->assertSame(
            'edit:new',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new/edit', 'PUT'))
        );
    }

    /**
     * A plain negated route ("!/neg") matches every path except its own. The index stores it as a
     * catch-all, so it fires whatever bucket the dispatcher picks for the other routes: also when
     * a deeper bucket holds a path match, and when the deeper buckets hold none.
     *
     * @throws Throwable
     */
    public function testPlainNegatedRouteFiresOnEveryOtherPath(): void
    {
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form;';
        });
        $this->klein_app->respond('GET', '!/neg', function (): void {
            echo 'not-neg;';
        });
        $this->registerHttpErrorEcho();

        $expected = [
            // A deeper bucket holds a path match: both routes run, in registration order.
            '/users/new' => 'new-form;not-neg;',
            // The deeper buckets hold no path match.
            '/users/new/delete' => 'not-neg;',
            '/users/bob' => 'not-neg;',
            '/other' => 'not-neg;',
            // The negated path itself never matches.
            '/neg' => '404',
        ];

        foreach ($expected as $uri => $output) {
            $this->assertSame(
                $output,
                $this->dispatchAndReturnOutput(MockRequestFactory::create($uri)),
                $uri
            );
        }
    }

    /**
     * A negated route no longer stops the bucket walk: "!/users/new" used to sit in bucket
     * "/users/new", count as the path match there and hide the shorter "/users/[:name]/edit".
     *
     * @throws Throwable
     */
    public function testNegatedRouteDoesNotHideShorterRoute(): void
    {
        $this->klein_app->respond('GET', '!/users/new', function (): void {
            echo 'not-users-new;';
        });
        $this->klein_app->respond('GET', '/users/[:name]/edit', function (Request $request): void {
            echo 'edit:' . $request->param('name') . ';';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            'not-users-new;edit:new;',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new/edit'))
        );
        $this->assertSame(
            '404',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new'))
        );
    }

    /**
     * A negated route inside with() excludes only its full namespaced path.
     *
     * @throws Throwable
     */
    public function testNamespacedNegatedRouteFiresOnEveryOtherPath(): void
    {
        $this->klein_app->with('/ns', function (): void {
            $this->klein_app->respond('GET', '/bar', function (): void {
                echo 'bar;';
            });
            $this->klein_app->respond('GET', '!/bar', function (): void {
                echo 'not-ns-bar;';
            });
        });
        $this->registerHttpErrorEcho();

        $expected = [
            '/ns/bar' => 'bar;',
            '/ns/other' => 'not-ns-bar;',
            '/bar' => 'not-ns-bar;',
        ];

        foreach ($expected as $uri => $output) {
            $this->assertSame(
                $output,
                $this->dispatchAndReturnOutput(MockRequestFactory::create($uri)),
                $uri
            );
        }
    }

    /**
     * Catch-all routes keep running in registration order next to the fallback route.
     *
     * @throws Throwable
     */
    public function testCatchAllRunsTogetherWithFallbackRoute(): void
    {
        $this->klein_app->respond(null, '*', function (): void {
            echo 'mw;';
        });
        $this->klein_app->respond('GET', '/users/[:name]/edit', function (Request $request): void {
            echo 'edit:' . $request->param('name');
        });
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });

        $this->assertSame(
            'mw;edit:new',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new/edit'))
        );
    }

    /**
     * The same rule holds on a reused Klein instance (dispatch state must not leak).
     *
     * @throws Throwable
     */
    public function testFallbackIsStableAcrossDispatches(): void
    {
        $this->klein_app->respond('GET', '/users/[:name]/edit', function (Request $request): void {
            echo 'edit:' . $request->param('name');
        });
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('new-form', $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new')));
        $this->assertSame('edit:new', $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new/edit')));
        $this->assertSame('new-form', $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/new')));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testIndexYieldsNonEmptyBucketsLongestPrefixFirst(): void
    {
        $index = new RadixRouteIndex();
        $deep = new Route(fn() => null, '/users/new', 'GET');
        $shallow = new Route(fn() => null, '/users/[:name]/edit', 'GET');
        $index->addRoute($deep);
        $index->addRoute($shallow);

        $buckets = iterator_to_array($index->findPossibleRoutesByPrefix('/users/new/edit'), false);

        // "/users/new/edit" has no bucket and is skipped; "/users/new" holds only the deep
        // route; "/users" and "/" also reach it through the parent links.
        $this->assertCount(3, $buckets);
        $this->assertSame([$deep->hash], array_keys($buckets[0]));
        $this->assertEqualsCanonicalizing([$deep->hash, $shallow->hash], array_keys($buckets[1]));
        $this->assertEqualsCanonicalizing([$deep->hash, $shallow->hash], array_keys($buckets[2]));

        // findPossibleRoutes() keeps returning only the first non-empty bucket.
        $this->assertSame($buckets[0], $index->findPossibleRoutes('/users/new/edit'));
        $this->assertSame($buckets[0], $index->findPossibleRoutes('users/new/edit'));
        // "/" is a prefix of every URI, so any URI reaches the root bucket.
        $this->assertSame($buckets[2], $index->findPossibleRoutes('/other'));
        $this->assertSame([], (new RadixRouteIndex())->findPossibleRoutes('/other'));
        $this->assertSame([], iterator_to_array((new RadixRouteIndex())->findPossibleRoutesByPrefix('/other')));
    }

    /**
     * A negated route that accepts the request method is a matching route where it fires, so the
     * request is no longer a 405. A negated route restricted to other methods leaves the 405 and
     * the "Allow" header unchanged: negated routes never add methods to "Allow".
     *
     * @throws Throwable
     */
    public function testNegatedRouteAndMethodNotAllowed(): void
    {
        $this->klein_app->respond('GET', '/users', function (): void {
            echo 'users;';
        });
        $this->klein_app->respond('GET', '!/neg', function (): void {
            echo 'not-neg-get;';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame(
            '405',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users', 'DELETE'))
        );
        $this->assertSame('GET', $this->klein_app->response()->headers()->get('Allow'));

        $this->klein_app->respond(null, '!/neg', function (): void {
            echo 'not-neg-any;';
        });

        $this->assertSame(
            'not-neg-any;',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/users', 'DELETE'))
        );
    }
}
