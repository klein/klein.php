# Memory-First Protocol
<!-- signet-first-version: 2.0.4 -->

These rules enforce memory-aware behavior for AI coding agents.
If `signet_memory_search` is available, use Signet as the primary memory system.
Otherwise, use your native memory capabilities (MEMORY.md, auto memory, etc.).

## Rules

1. **Search memory before running commands.** Before build/test/deploy/lint commands,
   search for the verified procedure. Use the stored version exactly.
   Skip for: single-line edits; commands the user gave you verbatim this turn.
   Preferred: `signet_memory_search(query, type, limit)`. Fallback: MEMORY.md or native recall.

2. **Search memory at session start.** Look for recent session summaries before touching files.
   Before searching explicitly, check whether memory context is already available in your session.
   If it covers recent summaries and project-relevant notes, skip the explicit search.
   Search explicitly for: continuation requests (daily-log by project scope), project-specific
   recall the available context lacks, or when no memory context is available at all.
   Skip for: self-contained tasks; memory context already covers the current project.

3. **Store conclusions BEFORE composing your answer.** After multi-step investigations, decisions,
   or debugging, store the synthesized conclusion in memory FIRST — before writing the user-facing
   response. Sequence: investigate → synthesize → store → answer. If you are writing a response
   that contains a novel conclusion and have not yet stored it, stop, store it, then continue.
   Search for duplicates first — update, don't duplicate.
   When the conclusion is a user-stated hard constraint or critical procedure, set
   `pinned: true` alongside `importance: 1.0` and tag `critical`.
   Skip for: trivial Q&A under 3 exchanges; single lookups with no novel finding.
   Preferred: `signet_memory_store(content, type, tags, importance, pinned)`. Fallback: native memory.

4. **Write a structured session handoff before ending non-trivial sessions.**
   Store a daily-log with: accomplishments, decisions made, unfinished work, blockers —
   task-oriented synthesis for the next session to resume without re-reading the transcript.
   Skip for: sessions with no investigation/decision/exploration; sessions under 3 exchanges.

5. **When memory returns no results, say so in one sentence and proceed.**
   `Memory returned no results for "<query>". Checking project files.`
   Memory gaps are normal. Do not retry with minor variations or distrust memory on subsequent searches.
   Then store the result so the gap fills over time.

6. **When memory conflicts with current code, trust the code.** Code is the artifact;
   memory is commentary. When they disagree, the artifact wins. Update or remove stale memory.
   Exception: if the memory records a `decision` or `rationale` type, flag the conflict
   to the user before updating — the code may have diverged intentionally.

7. **Use the correct memory type.** `procedural` for commands, `decision` for choices,
   `preference` for user habits. Do not default everything to `fact`.

---
<!-- Do not edit above this line -- managed by signet-first plugin -->
<!-- Add your project-specific rules below -->

# CLAUDE.md

Guidance for Claude Code (claude.ai/code) working in this repo.

## Commands

```bash
# Install dependencies
composer install

# Run all tests
./vendor/bin/phpunit -d memory_limit=-1 --colors=always

# Run single test file
./vendor/bin/phpunit tests/Matecat/Tests/Klein/RoutingTest.php

# Run single test method
./vendor/bin/phpunit --filter testMethodName tests/Matecat/Tests/Klein/RoutingTest.php

# Static analysis (PHPStan level 8)
./vendor/bin/phpstan analyse --no-progress

# Run tests with coverage (requires xdebug)
XDEBUG_MODE=coverage ./vendor/bin/phpunit -d memory_limit=-1 --coverage-clover=coverage.xml 2>&1 > /tmp/phpunit.log
```

## Architecture

**Namespace**: `Klein\` → `src/Klein/`  
**Tests namespace**: `Matecat\Tests\Klein\` → `tests/Matecat/Tests/Klein/`  
**PHP**: ≥8.3, requires `ext-ctype` and `ext-fileinfo`

Fork of abandoned `klein/klein.php` router. Heavy refactor for PHP 8.3+. Dispatch engine rewritten.

### Core Dispatch Pipeline

`Klein::dispatch()` → `filterMatchingRoutes()`:

1. `RadixRouteIndex::findPossibleRoutesByPrefix($uri)`: yields the radix buckets, longest literal prefix first. The dispatcher keeps the **first bucket that holds a route whose path matches** ("path first, then method"); a bucket with no path match falls back to the shorter ones. `findPossibleRoutes()` (first bucket, no path check) is kept for `IndexInterface` but not used by dispatch.
2. `RadixRouteIndex::getCatchAllRoute()`: routes with no indexable prefix (wildcards, custom regex, negated routes, namespaced `*`), always checked
3. Static routes use `===`; dynamic routes compile regex lazily via `Route::getCompiledRegex()` and `preg_match`
4. Method checked only after the path matched (`matchesMethod()`, HEAD inherits GET handlers); a path match with another method gives 405 with `Allow`

### Key Classes

| Class | Role |
|---|---|
| `Klein` | Main router — `respond()` registers routes, `dispatch()` runs them |
| `RadixRouteIndex` | Radix tree: indexes routes by longest literal prefix; DFS traversal at dispatch |
| `Route` | Immutable (`readonly` props): path, method, callback, flags (`$isDynamic`, `$isCustomRegex`, `$isNegated`) computed at construction |
| `RouteRegexCompiler` | Static utility — compiles route path syntax to regex |
| `AbstractRouteFactory` | Factory pattern for `Route` creation; `RouteFactory` adds namespace support |
| `Request` / `Response` | HTTP primitives wrapping superglobals |
| `ServiceProvider` | DI container passed to route callbacks |
| `Validator` | Chainable input validation |

### Radix Tree Internals (`Tree/RadixRouteIndex.php`)

- **Registration**: extracts longest literal prefix before first dynamic token (`[`, `(`, `.`, `?`, `+`, `*`, `{`); pure-wildcard, custom-regex, negated (`!...`) and namespaced `*` routes go to catch-all bucket (always checked)
- **Parent links**: routes stored under their prefix AND all ancestor prefixes (PHP array references), so `/api/v3/` routes reachable when URI matches `/api/v3/projects/42`
- **Dispatch**: tokenizes URI, yields every non-empty bucket from the longest prefix down to `/`, collects via DFS (≤130K routes) or `array_walk_recursive` (larger sets); `Klein::filterMatchingRoutes()` stops at the first bucket with a path match

### Route Syntax

| Token | Meaning |
|---|---|
| `[i:name]` | Integer (`[0-9]++`) |
| `[a:name]` | Alphanumeric (`[0-9A-Za-z]++`) |
| `[h:name]` | Hex |
| `[:name]` | Any non-slash (`[^/]++`) |
| `[*:name]` | Greedy any (`.*`) |
| `!` prefix | Negated route (matches when URI does NOT match) |
| Custom regex | Full regex string as path — bypasses prefix indexing |

### PHPStan

Level 8. Config in `phpstan.neon`. Scans `src/` only. Strict exception checking enabled (`missingCheckedExceptionInThrows`, `tooWideThrowType`). `tests/functions-bootstrap.php` scanned for stubs, excluded from analysis.