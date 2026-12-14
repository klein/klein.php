<?php

/**
 * The RadixRouteIndex class is responsible for managing a radix tree structure,
 * which can be used for efficient route matching and management of string paths.
 *
 * @author Domenico Lupinetti (Ostico) domenico@translated.net / ostico@gmail.com
 * Date: 18/10/25
 * Time: 13:15
 *
 */

declare(strict_types=1);

namespace Klein\Tree;

use Generator;
use Klein\Routes\Route;

class RadixRouteIndex implements IndexInterface
{
    /**
     * @var array<string,array<string,Route|array<string,Route>>> The radix tree structure for storing routes.
     * - First-level key: literal prefix (e.g., "/users", "/posts/2024")
     * - Second-level key: route hash or another prefix for nested references
     * - Value: Route instance or reference to another prefix bucket
     */
    protected array $radixTree;
    /**
     * @var array<string,   Route> The catch-all route configuration.
     * - Routes that can't be indexed by a stable literal prefix (e.g., "*", custom regex).
     * - Keyed by route hash.
     */
    protected array $catchAllRoute;

    /**
     * Constructor for initializing route indexes.
     *
     * @param array<string,array<string,Route|array<string,Route>>> $radixTree An optional array representing the
     *                                                              radix tree structure for route storage.
     * @param array<string,Route> $catchAllRoute An optional array for defining a catch-all route.
     *
     */
    public function __construct(
        array $radixTree = [],
        array $catchAllRoute = []
    ) {
        // Initialize the route indexes
        $this->radixTree = $radixTree;
        $this->catchAllRoute = $catchAllRoute;
    }

    /**
     * Retrieves the catch-all route configuration.
     *
     * @return array<string, Route> Routes that are matched without a literal prefix.
     */
    public function getCatchAllRoute(): array
    {
        return $this->catchAllRoute;
    }

    public function addRoute(Route $route): void
    {
        // Normalize the stored path:
        // - For non-wildcard paths, ensure they start with "/"
        // - Keep "*" (NULL_PATH_VALUE) as-is
        $path = $route->path != $route::NULL_PATH_VALUE ? '/' . $route->path : $route->path;

        // Extract the longest literal prefix before any dynamic/regex token.
        // Split on the first occurrence of characters that start dynamic parts:
        // [ ( . ? + * {        -> regex/meta for params/regex routes
        // Take the static prefix portion (index 0) or empty string.
        $splitResult = preg_split('`[\[(.?+*{]`', $path, 2);
        $literalPrefixParts = ($splitResult !== false && isset($splitResult[0])) ? $splitResult[0] : '';

        // If no usable literal prefix, or the route is a custom regex, a namespaced "*"
        // (it must be visible for the namespace root and every path below it) or a negated route
        // (it matches every path except its own, so it must be checked whatever bucket the
        // dispatcher picks), index it as a catch-all.
        if (
            $literalPrefixParts == ''
            || $route->isCustomRegex
            || $route->isNamespaceCatchAll
            || $route->isNegated
        ) {
            $this->catchAllRoute[$route->hash] = $route;
            return;
        }

        // Index route under its full literal prefix, keyed by its unique hash.
        $this->radixTree[$literalPrefixParts][$route->hash] = $route;

        // Build parent-prefix links so lookups can traverse shorter prefixes quickly.
        // Example: for "/users/2024", also link "/users" and "/".
        $prefix = $literalPrefixParts;

        // Split the literal prefix into path segments by "/".
        // Example: "/users/2024" -> ["", "users", "2024"]
        $segments = explode('/', $literalPrefixParts);

        // Iterate upward through the path by popping the last segment each time,
        // creating parent → child references in the radix tree.
        while (array_pop($segments) !== null) {
            // If we've removed all segments, we're at the top; stop.
            if (empty($segments)) {
                break;
            }
            // Reconstruct the parent prefix from remaining segments (ensure "/" for root).
            $parent = implode('/', $segments);
            if ($parent === '') {
                $parent = '/';
            }

            // Prevents an infinite loop when climbing the prefix chain: (Exception: recursion detected)
            // If rebuilding the "parent" prefix produced the same string as the current prefix,
            // there's no shorter path segment to move to, so we stop the loop.
            if ($parent == $prefix) {
                break;
            }

            // Create a reference from the parent bucket to the current child bucket if missing.
            // This lets lookups at shorter prefixes reuse the same child routes.
            if (!isset($this->radixTree[$parent][$prefix])) {
                // @phpstan-ignore-next-line assign.propertyType - Recursive array reference by design
                $this->radixTree[$parent][$prefix] = &$this->radixTree[$prefix];
            } else {
                // Link already exists; higher parents will also be linked, so stop.
                break;
            }

            // Move the cursor up to the parent and continue.
            $prefix = $parent;
        }
    }

    /**
     * Returns the candidate routes of the longest indexed literal prefix of the URI: the first
     * bucket of findPossibleRoutesByPrefix(). It does not check whether any of them matches the
     * path; the dispatcher walks findPossibleRoutesByPrefix() instead, so it can fall back to
     * shorter prefixes.
     *
     * @param string $uri The URI to match (normalized to start with "/").
     * @return Route[] Candidate routes keyed by route hash; empty when no prefix is indexed.
     */
    public function findPossibleRoutes(string $uri): array
    {
        // The first non-empty bucket is the one for the longest indexed prefix of the URI.
        foreach ($this->findPossibleRoutesByPrefix($uri) as $candidates) {
            return $candidates;
        }

        // No matching prefix found.
        return [];
    }

    /**
     * Yields the candidate routes of every indexed literal prefix of the URI, longest prefix first.
     *
     * Each yielded bucket holds the routes indexed under that prefix and under all its children
     * (through the parent links), so a shorter prefix's bucket is a superset of a longer one's.
     * Empty buckets are skipped. The dispatcher walks the buckets and stops at the first one
     * that holds a route whose path matches the URI; this lets a request fall back to a route
     * with a shorter literal prefix when the deeper buckets hold no path match.
     *
     * Example: "/a/b/c" is searched as "/a/b/c", "/a/b", "/a", "/".
     *
     * @param string $uri The URI to match (normalized to start with "/").
     * @return Generator<int, array<string, Route>> Non-empty buckets keyed by route hash.
     */
    public function findPossibleRoutesByPrefix(string $uri): Generator
    {
        // Normalize: ensure the URI begins with "/" so prefix lookups are consistent.
        if (!str_starts_with($uri, '/')) {
            $uri = '/' . $uri;
        }

        // Tokenize the path to allow building decreasing prefixes.
        // Example: "/a/b/c" -> ["", "a", "b", "c"]
        $paths = explode('/', $uri);

        // Search from the longest path down to the root.
        $arraySize = count($paths);
        for ($i = 0; $i < $arraySize; $i++) {
            // Build the current prefix by slicing off i trailing segments.
            $prefix = implode('/', array_slice($paths, 0, $arraySize - $i));
            if ($prefix == '') {
                $prefix = '/';
            }

            // Query the radix index for all routes under this prefix (deep collection).
            // array_walk_recursive is slower for small sets,
            // it has some kind of optimization for large sets,
            // so we use a faster manual, non-recursive Depth First Search algorithm for shorter radix trees
            if (count($this->radixTree) > 130000) {
                // @codeCoverageIgnoreStart
                // use array_walk_recursive for VERY large sets
                $candidates = $this->lookupByArrayWalk($prefix);
                // @codeCoverageIgnoreEnd
            } else {
                // use a faster manual, non-recursive Depth-First Search algorithm for shorter sets
                $candidates = $this->lookupByDFS($prefix);
            }

            if (count($candidates) !== 0) {
                yield $candidates;
            }
        }
    }

    /**
     * Explores the given prefix in the radix tree and collects associated routes.
     *
     * @param string $prefix The literal prefix to search.
     * @return array<string,Route> Flat map of routes under the prefix (recursively via references).
     * @codeCoverageIgnore
     */
    protected function lookupByArrayWalk(string $prefix): array
    {
        $collector = [];
        // Fetch the subtree (or empty) for the given prefix.
        $indexedPrefix = $this->radixTree[$prefix] ?? [];
        // Walk the nested arrays and collect Route instances keyed by their hash.
        array_walk_recursive($indexedPrefix, function (Route $route) use (&$collector) {
            $collector[$route->hash] = $route;
        });
        return $collector;
    }

    /**
     * Explores the given prefix in the radix tree and collects associated routes.
     *
     * It's faster to use a manual, non-recursive Depth First Search algorithm when the route number is below 50,000
     *
     * @param string $prefix The literal prefix to search.
     * @return array<string,Route> Flat map of routes under the prefix (recursively via references).
     */
    protected function lookupByDFS(string $prefix): array
    {
        // Fast path: nothing indexed for this prefix
        if (!isset($this->radixTree[$prefix])) {
            return [];
        }

        $collector = [];

        $stack = [$this->radixTree[$prefix]];

        // Manual, non-recursive DFS to avoid array_walk_recursive overhead/closures
        while ($stack) {
            /** @var array{Route[]|Route|string} $node */
            $node = array_pop($stack);

            // Iterate with type checks minimized; Route vs. arrays
            foreach ($node as $v) {
                if ($v instanceof Route) {
                    // Key by route hash (avoid duplicate writes if already set)
                    $collector[$v->hash] = $v;
                    continue;
                }
                // $v is a child bucket (array); push for further traversal
                if (is_array($v)) {
                    $stack[] = $v;
                } else {
                    // Skip unexpected scalars (defensive; should not happen)
                    // no-op
                }
            }
        }

        return $collector;
    }
}
