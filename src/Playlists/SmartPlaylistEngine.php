<?php

/**
 * Phlix media server component: Playlists.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Playlists;

use Phlix\Media\Library\ItemRepository;

/**
 * Core rule evaluator for smart playlists.
 *
 * Parses JSON DSL into a RuleNode tree, evaluates media items against
 * the rule tree, and serializes rules back to JSON.
 *
 * @since 0.14.0
 */
class SmartPlaylistEngine
{
    /**
     * Default cap for {@see self::evaluateOnScan()} when a caller supplies no
     * positive limit (phlix-server-library-007). Before this cap a limit of
     * {@code 0} meant "materialise the whole library" — every stored smart
     * playlist defaults to limit 0, so each post-scan refresh hydrated every
     * row of the library. Values {@code <= 0} now fall back to this bound.
     */
    public const DEFAULT_SCAN_LIMIT = 1000;

    /**
     * Hard ceiling on DSL group nesting for {@see self::buildNodeFromDsl()}.
     * A malformed rules document must surface as a validation error, not as
     * an unbounded recursion that overruns the stack (SIGSEGV) on a resident
     * worker (phlix-server-library-002).
     */
    private const MAX_RULE_DEPTH = 64;

    /**
     * Page size for the SQL pushdown in {@see self::pushdownCandidates()}.
     * The vocabulary query defaults to a smaller page, so mid-size match
     * sets are paged through to a complete superset; this is the repo-wide
     * page clamp (one bounded round of hydration never exceeds
     * {@see self::DEFAULT_SCAN_LIMIT} rows).
     */
    private const PUSHDOWN_PAGE_SIZE = 100;

    public function __construct(
        private readonly ItemRepository $itemRepository,
    ) {
    }

    /**
     * Parses JSON DSL into an immutable RuleNode tree.
     *
     * DSL format:
     * ```json
     * {
     *   "logic": "and",
     *   "rules": [
     *     { "field": "genres", "op": "contains", "value": "Drama" },
     *     { "field": "year", "op": "gt", "value": 2010 }
     *   ]
     * }
     * ```
     *
     * `genres` is the real hydrated metadata key — a `list<string>` that the
     * containment/equality operators match with any-of semantics (M2).
     *
     * @param array<string, mixed> $dsl Decoded JSON DSL
     * @return RuleNode Root node of the parsed tree
     *
     * @since 0.14.0
     */
    public function buildFromDsl(array $dsl): RuleNode
    {
        $logic = is_string($dsl['logic'] ?? null) ? $dsl['logic'] : 'and';
        $rules = self::normaliseRuleList($dsl['rules'] ?? null);

        return $this->buildNodeFromDsl($logic, $rules);
    }

    /**
     * Normalise an opaque DSL `rules` value into a list of rule maps.
     *
     * The DSL is decoded JSON, so each entry could be anything; we only
     * keep entries that are themselves string-keyed arrays.
     *
     * @param mixed $rules Raw `rules` value from the DSL.
     * @return list<array<string, mixed>>
     */
    private static function normaliseRuleList(mixed $rules): array
    {
        if (!is_array($rules)) {
            return [];
        }
        $out = [];
        foreach ($rules as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $normalized = [];
            foreach ($entry as $key => $value) {
                if (is_string($key)) {
                    $normalized[$key] = $value;
                }
            }
            $out[] = $normalized;
        }
        return $out;
    }

    /**
     * Recursively builds a RuleNode from DSL structure.
     *
     * Fail-closed on malformed input (phlix-server-library-002): a `not`
     * whose child is GROUP-shaped (carries a `logic` key) but has no `rules`
     * list previously re-fed the identical one-element array into this same
     * branch forever — a stack-overflow (exit 139) on any worker that
     * evaluates stored rules. Such a document now throws an
     * {@see \InvalidArgumentException}; the same fuzz class caught by
     * depth: nesting beyond {@see self::MAX_RULE_DEPTH} throws too. A `not`
     * wrapping a bare leaf rule stays legal (the legacy single-rule form,
     * also what {@see self::nodeToDsl()} round-trips).
     *
     * @param string $logic 'and' | 'or' | 'not'
     * @param array<array<string, mixed>> $rules Array of rule/group definitions
     * @param int $depth Current nesting level (root call passes 0)
     * @return RuleNode Built rule node tree
     * @throws \InvalidArgumentException On a malformed or over-deep rules document.
     */
    private function buildNodeFromDsl(string $logic, array $rules, int $depth = 0): RuleNode
    {
        if ($depth > self::MAX_RULE_DEPTH) {
            throw new \InvalidArgumentException(
                'Smart playlist rules exceed the maximum nesting depth.'
            );
        }

        if ($logic === 'not') {
            $firstRule = $rules[0] ?? [];
            if (is_string($firstRule['logic'] ?? null) && !isset($firstRule['rules'])) {
                throw new \InvalidArgumentException(
                    'Smart playlist not-group requires a rules list.'
                );
            }
            $childLogic = is_string($firstRule['logic'] ?? null) ? $firstRule['logic'] : 'and';
            $childRules = isset($firstRule['rules'])
                ? self::normaliseRuleList($firstRule['rules'])
                : [$firstRule];
            $child = $this->buildNodeFromDsl($childLogic, $childRules, $depth + 1);
            return new RuleNode(
                type: RuleNode::TYPE_NOT,
                children: [$child],
            );
        }

        $children = [];
        foreach ($rules as $rule) {
            if (isset($rule['logic']) && is_string($rule['logic'])) {
                // Nested group
                $children[] = $this->buildNodeFromDsl(
                    $rule['logic'],
                    self::normaliseRuleList($rule['rules'] ?? null),
                    $depth + 1
                );
            } else {
                // Leaf rule
                $children[] = new RuleNode(
                    type: RuleNode::TYPE_RULE,
                    field: is_string($rule['field'] ?? null) ? $rule['field'] : null,
                    operator: is_string($rule['op'] ?? null) ? $rule['op'] : null,
                    value: $rule['value'] ?? null,
                );
            }
        }

        $type = match ($logic) {
            'or' => RuleNode::TYPE_OR,
            default => RuleNode::TYPE_AND,
        };

        return new RuleNode(
            type: $type,
            children: $children,
        );
    }

    /**
     * Evaluates rules against a set of media items.
     *
     * @param array<string, mixed> $rules Decoded JSON DSL (a root group with
     *                                    `logic` and `rules`). Empty array
     *                                    means "match everything".
     * @param array<int, array<string, mixed>> $mediaItems Hydrated media items with metadata_json decoded
     * @param int $limit Maximum items to return (0 = unlimited)
     * @param string $sortBy Sort field ('addedAt', 'random', etc.)
     * @param bool $sortDesc Sort descending
     * @return array<int, array<string, mixed>> Filtered and sorted media items
     *
     * @since 0.14.0
     */
    public function evaluate(
        array $rules,
        array $mediaItems,
        int $limit = 0,
        string $sortBy = 'addedAt',
        bool $sortDesc = true
    ): array {
        if (empty($rules)) {
            $result = $mediaItems;
        } else {
            $root = $this->buildFromDsl($rules);
            $result = array_filter($mediaItems, function (array $item) use ($root): bool {
                return $this->evaluateNode($root, $item);
            });
            $result = array_values($result);
        }

        // Apply sorting
        $result = $this->sortItems($result, $sortBy, $sortDesc);

        // Apply limit
        if ($limit > 0) {
            $result = array_slice($result, 0, $limit);
        }

        return $result;
    }

    /**
     * Recursively evaluates a RuleNode against a media item.
     *
     * @param RuleNode $node The rule node to evaluate
     * @param array<string, mixed> $item The media item to test
     * @return bool True if the item matches the rule
     */
    private function evaluateNode(RuleNode $node, array $item): bool
    {
        return match ($node->type) {
            RuleNode::TYPE_AND => $this->evaluateAnd($node, $item),
            RuleNode::TYPE_OR => $this->evaluateOr($node, $item),
            RuleNode::TYPE_NOT => $this->evaluateNot($node, $item),
            RuleNode::TYPE_RULE => $this->evaluateRule($node, $item),
            default => false,
        };
    }

    /**
     * Evaluates AND node - all children must match.
     *
     * @param array<string, mixed> $item Media item being tested.
     */
    private function evaluateAnd(RuleNode $node, array $item): bool
    {
        foreach ($node->children as $child) {
            if (!$this->evaluateNode($child, $item)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Evaluates OR node - at least one child must match.
     *
     * @param array<string, mixed> $item Media item being tested.
     */
    private function evaluateOr(RuleNode $node, array $item): bool
    {
        foreach ($node->children as $child) {
            if ($this->evaluateNode($child, $item)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Evaluates NOT node - inverts child result.
     *
     * @param array<string, mixed> $item Media item being tested.
     */
    private function evaluateNot(RuleNode $node, array $item): bool
    {
        if (empty($node->children)) {
            return true;
        }
        return !$this->evaluateNode($node->children[0], $item);
    }

    /**
     * Evaluates a leaf rule node against a media item.
     *
     * M2: hydrated metadata stores multi-valued fields as LISTS — the real
     * genre key is the plural `genres` holding `list<string>` (see
     * {@see \Phlix\Media\Metadata\Resolution\FieldMappers}, e.g. its
     * `fromTmdb()`'s `$b->stringList('genres', …)`). The equality/containment
     * operators therefore carry any-of semantics over array item values:
     * `contains` matches when ANY element contains the needle and
     * `notContains`/`notEquals` hold only when NO element matches. Scalar
     * fields keep their original scalar semantics untouched.
     *
     * @param RuleNode $node The rule node with field/operator/value
     * @param array<string, mixed> $item The media item with 'metadata' key
     * @return bool True if the rule matches
     */
    private function evaluateRule(RuleNode $node, array $item): bool
    {
        $metadata = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
        $fieldName = is_string($node->field) ? $node->field : null;
        $itemValue = $fieldName !== null ? ($metadata[$fieldName] ?? null) : null;
        $ruleValue = $node->value;

        // Handle null item values
        if ($itemValue === null) {
            return false;
        }

        return match ($node->operator) {
            'equals' => $this->equalsAnyElement($itemValue, $ruleValue),
            'notEquals' => !$this->equalsAnyElement($itemValue, $ruleValue),
            'contains' => $this->containsAnyElement($itemValue, $ruleValue),
            'notContains' => !$this->containsAnyElement($itemValue, $ruleValue),
            'gt' => RuleOperators::greaterThan($this->toFloat($itemValue), $this->toFloat($ruleValue)),
            // L4: exact boundary comparisons. The old ±0.001 epsilon made
            // gte/lte fire inside a dead zone around the rule value (e.g.
            // year 2010.9995 satisfied `gte 2011`), and the trailing
            // strict-equals arm only rescued same-typed operands anyway.
            'gte' => RuleOperators::greaterThanOrEqual($this->toFloat($itemValue), $this->toFloat($ruleValue)),
            'lt' => RuleOperators::lessThan($this->toFloat($itemValue), $this->toFloat($ruleValue)),
            'lte' => RuleOperators::lessThanOrEqual($this->toFloat($itemValue), $this->toFloat($ruleValue)),
            'between' => is_array($ruleValue) && count($ruleValue) >= 2
                ? RuleOperators::between($this->toFloat($itemValue), $this->toFloat($ruleValue[0] ?? 0),
                    $this->toFloat($ruleValue[1] ?? 0))
                : false,
            'in' => RuleOperators::in($itemValue, is_array($ruleValue) ? $ruleValue : []),
            'notIn' => RuleOperators::notIn($itemValue, is_array($ruleValue) ? $ruleValue : []),
            'startsWith' => RuleOperators::startsWith(
                $this->mixedToString($itemValue),
                $this->mixedToString($ruleValue)
            ),
            'endsWith' => RuleOperators::endsWith($this->mixedToString($itemValue), $this->mixedToString($ruleValue)),
            default => false,
        };
    }

    /**
     * Any-of equality over list-shaped metadata (M2).
     *
     * A scalar item value keeps the historical strict comparison verbatim; an
     * array value (a hydrated `list<string>` like `genres`) matches when ANY
     * of its elements strictly equals the rule value.
     */
    private function equalsAnyElement(mixed $itemValue, mixed $ruleValue): bool
    {
        if (!is_array($itemValue)) {
            return RuleOperators::equals($itemValue, $ruleValue);
        }

        foreach ($itemValue as $element) {
            if (RuleOperators::equals($element, $ruleValue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Any-of substring containment over list-shaped metadata (M2).
     *
     * A scalar item value keeps the historical string-containment comparison;
     * an array value matches when ANY scalar element contains the needle.
     * Non-scalar (nested) elements are skipped rather than stringified to
     * `''`, so an object-list field can never match via an empty cast.
     */
    private function containsAnyElement(mixed $itemValue, mixed $ruleValue): bool
    {
        if (!is_array($itemValue)) {
            return RuleOperators::contains($this->mixedToString($itemValue), $this->mixedToString($ruleValue));
        }

        $needle = $this->mixedToString($ruleValue);
        foreach ($itemValue as $element) {
            if (!is_scalar($element)) {
                continue;
            }
            if (RuleOperators::contains($this->mixedToString($element), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Converts a mixed value to string.
     *
     * @param mixed $value Value to convert
     * @return string String representation
     */
    private function mixedToString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return '';
    }

    /**
     * Sorts media items by the specified field.
     *
     * @param array<int, array<string, mixed>> $items Items to sort
     * @param string $sortBy Sort field
     * @param bool $sortDesc Sort descending
     * @return array<int, array<string, mixed>> Sorted items
     */
    private function sortItems(array $items, string $sortBy, bool $sortDesc): array
    {
        if (empty($items) || $sortBy === 'random') {
            shuffle($items);
            return $items;
        }

        usort(
            $items,
            fn(array $a, array $b): int => $this->compareForSort($a, $b, $sortBy, $sortDesc)
        );

        return $items;
    }

    /**
     * Converts a value to float for numeric comparisons.
     *
     * @param mixed $value Value to convert
     * @return float Converted value
     */
    private function toFloat(mixed $value): float
    {
        if (is_float($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (float)$value;
        }
        if (is_numeric($value)) {
            return (float)$value;
        }
        return 0.0;
    }

    /**
     * Fetches items for a library and evaluates rules against them.
     *
     * Every path is bounded (phlix-server-library-007): a non-positive
     * `$limit` now falls back to {@see self::DEFAULT_SCAN_LIMIT} instead of
     * materialising the whole library. Sorted queries stream through
     * top-K selection, random ones through reservoir sampling, and AND
     * chains of SQL-pushable leaves (`actors`/`directors` contains) ride
     * {@see \Phlix\Media\Library\ItemRepository::queryWithSmartRules()} as a
     * prefilter, paged through to a complete candidate superset within the
     * same hydration budget — the PHP re-filter keeps the exact
     * case-sensitive {@see RuleOperators} semantics. Operators the
     * collections vocabulary cannot express with a provable superset stay on
     * the bounded PHP walk.
     *
     * @param array<string, mixed> $rules Decoded JSON DSL (root group)
     * @param string $libraryId Library to fetch items from
     * @param int $limit Maximum items to return (values <= 0 use {@see self::DEFAULT_SCAN_LIMIT})
     * @param string $sortBy Sort field ('addedAt', 'random', etc.)
     * @param bool $sortDesc Sort descending
     * @return array<int, array<string, mixed>> Filtered media items
     *
     * @since 0.14.0
     */
    public function evaluateOnScan(
        array $rules,
        string $libraryId,
        int $limit = 0,
        string $sortBy = 'addedAt',
        bool $sortDesc = true
    ): array {
        $root = empty($rules) ? null : $this->buildFromDsl($rules);
        $effectiveLimit = $limit > 0 ? $limit : self::DEFAULT_SCAN_LIMIT;

        // SQL pushdown prefilter for pure AND chains of pushable leaves: the
        // collections vocabulary matches a superset of the PHP semantics, so
        // when its total fits one fetched page we hold the COMPLETE superset
        // and PHP narrows it exactly. An incomplete page falls through to
        // the walk rather than trusting a clipped SQL order (ItemRepository
        // sorts by title, not by the playlist comparator).
        if ($root !== null && $sortBy !== 'random') {
            $pushed = $this->pushdownCandidates($root, $libraryId);
            if ($pushed !== null) {
                return $this->boundedResult($root, $pushed, $sortBy, $sortDesc, $effectiveLimit);
            }
        }

        // Fast path: no rules, no sorting needed, just return items up to limit
        if ($root === null && $sortBy === 'random') {
            return $this->collectRandomItemsWithLimit($libraryId, $effectiveLimit);
        }

        // For random sort, use reservoir sampling
        if ($sortBy === 'random') {
            return $this->collectRandomItemsWithLimit(
                $libraryId,
                $effectiveLimit,
                function (array $item) use ($root): bool {
                    return $root === null || $this->evaluateNode($root, $item);
                }
            );
        }

        // Sorted results: bounded top-k selection (M4). With the default cap
        // this is exhaustive — the old unbounded `limit <= 0` fall-through
        // that materialised every row is gone by design.
        return $this->collectTopKSortedItems($libraryId, $effectiveLimit, $sortBy, $sortDesc, $root);
    }

    /**
     * Maps a pure AND-chain of pushdown-safe leaves onto SQL descriptors and
     * pages them out of SQL until the candidate superset is provably COMPLETE
     * (accumulation has reached the reported total) or falls out of budget.
     *
     * The eligible set is deliberately narrow and proven by clause semantics
     * against {@see RuleOperators}: `actors`/`directors` + `contains` build
     * case-insensitive substring (plus legacy-shape) JSON_SEARCH arms that
     * MATCH A SUPERSET of the engine's case-sensitive PHP `contains`. Every
     * other vocabulary type (decade/rating_range/tmdb_score/studio/network)
     * either reads a different data source or can round/exact-match rows the
     * PHP semantics exclude — not a superset, so never pushed down here;
     * OR/NOT groupings cannot be expressed at all (the vocabulary ANDs
     * everything). Widening this is S-server-library-12 vocabulary territory.
     *
     * Paging contract: the vocabulary query defaults to a 50-row page and
     * the repo's clamp admits at most {@see self::PUSHDOWN_PAGE_SIZE} rows
     * per page, so a match set larger than one page is accumulated page by
     * page. The accumulation stops at {@see self::DEFAULT_SCAN_LIMIT} — the
     * same hydration budget as the bounded walk; a superset beyond it is
     * cheaper to walk than to page. Concurrent scans can shift a row across
     * the LIMIT/OFFSET boundary between pages (double-hydrated or skipped
     * exactly once); the walk reads page windows with the same exposure, so
     * this shares the established posture rather than adding a new one.
     *
     * @param RuleNode $root Root of the built rule tree
     * @param string $libraryId Library to query
     * @return list<array<string, mixed>>|null Complete candidate set, or null
     *     when the tree is not pushable / the superset exceeds the budget /
     *     a page ended before the reported total was reached.
     */
    private function pushdownCandidates(RuleNode $root, string $libraryId): ?array
    {
        $descriptors = $this->pushdownDescriptors($root);
        if ($descriptors === null) {
            return null;
        }

        $page = $this->itemRepository->queryWithSmartRules(
            $descriptors,
            ['limit' => self::PUSHDOWN_PAGE_SIZE, 'offset' => 0],
            $libraryId
        );
        if ($page['total'] < 0) {
            return null;
        }
        $candidates = $page['items'];
        if ($page['total'] <= count($candidates)) {
            return $candidates;
        }

        $offset = count($candidates);
        while ($offset < self::DEFAULT_SCAN_LIMIT) {
            $page = $this->itemRepository->queryWithSmartRules(
                $descriptors,
                ['limit' => self::PUSHDOWN_PAGE_SIZE, 'offset' => $offset],
                $libraryId
            );
            if ($page['total'] < 0) {
                return null;
            }
            if ($page['items'] === []) {
                return null;
            }
            $candidates = array_merge($candidates, $page['items']);
            $offset += count($page['items']);
            if ($page['total'] <= count($candidates)) {
                return $candidates;
            }
        }

        return null;
    }

    /**
     * Recursive eligibility walk: only TYPE_AND groups of eligible leaves (or
     * a single eligible leaf chain) map onto SQL descriptors; anything else
     * — OR, NOT, non-pushing fields/operators — returns null.
     *
     * @return list<array{type: string, value: string}>|null
     */
    private function pushdownDescriptors(RuleNode $node): ?array
    {
        if ($node->isAnd()) {
            $descriptors = [];
            foreach ($node->children as $child) {
                if (!$child instanceof RuleNode) {
                    return null;
                }
                $mapped = $this->pushdownDescriptors($child);
                if ($mapped === null) {
                    return null;
                }
                foreach ($mapped as $descriptor) {
                    $descriptors[] = $descriptor;
                }
            }

            return $descriptors === [] ? null : $descriptors;
        }

        if (!$node->isRule() || $node->operator !== 'contains' || !is_string($node->value)) {
            return null;
        }

        return match ($node->field) {
            'actors' => [['type' => 'actor', 'value' => $node->value]],
            'directors' => [['type' => 'director', 'value' => $node->value]],
            default => null,
        };
    }

    /**
     * Narrows a complete SQL-superset candidate page to exact PHP semantics
     * and applies the engine's own sort and bounded limit.
     *
     * @param RuleNode $root Built rule tree (PHP re-filter authority)
     * @param list<array<string, mixed>> $candidates Complete pushdown superset
     * @return array<int, array<string, mixed>>
     */
    private function boundedResult(
        RuleNode $root,
        array $candidates,
        string $sortBy,
        bool $sortDesc,
        int $effectiveLimit
    ): array {
        $matched = array_values(array_filter(
            $candidates,
            function (array $item) use ($root): bool {
                return $this->evaluateNode($root, $item);
            }
        ));

        $matched = $this->sortItems($matched, $sortBy, $sortDesc);

        return array_slice($matched, 0, $effectiveLimit);
    }

    /**
     * Yields all items for a library in batches without accumulating in memory.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function iterateItemsForLibrary(string $libraryId): \Generator
    {
        $offset = 0;
        $batchSize = 500;

        while (true) {
            $batch = $this->itemRepository->getByLibrary($libraryId, $batchSize, $offset);
            if (empty($batch)) {
                break;
            }

            foreach ($batch as $item) {
                yield $item;
            }

            $offset += $batchSize;
            if (count($batch) < $batchSize) {
                break;
            }
        }
    }

    /**
     * Collects items with a random sort using reservoir sampling (memory efficient).
     *
     * @param string $libraryId Library to fetch from
     * @param int $limit Maximum items to return
     * @param callable|null $filter Optional filter function
     * @return array<int, array<string, mixed>>
     */
    private function collectRandomItemsWithLimit(
        string $libraryId,
        int $limit,
        ?callable $filter = null
    ): array {
        $result = [];
        $index = 0;

        foreach ($this->iterateItemsForLibrary($libraryId) as $item) {
            if ($filter !== null && !$filter($item)) {
                continue;
            }

            if ($index < $limit) {
                $result[] = $item;
            } else {
                $replaceIndex = random_int(0, $index);
                if ($replaceIndex < $limit) {
                    $result[$replaceIndex] = $item;
                }
            }
            $index++;
        }

        shuffle($result);
        return $result;
    }

    /**
     * Collects top-K sorted items with a bounded, streaming selection (M4).
     *
     * Holds at most K items: each streamed match is inserted into a
     * descending-sorted buffer of size K (linear from the tail, so equal
     * values keep encounter order exactly like PHP 8's stable usort), and a
     * candidate worse than the current K-th is dropped immediately. The old
     * body materialised EVERY matching item before slicing — the docblock's
     * "heap-bounded" claim was a lie the code never honoured.
     *
     * Why a sorted buffer and not SplPriorityQueue: the estate's sort
     * comparator is a mixed-typed total order (numeric spaceship when both
     * sides are numeric, case-insensitive string compare otherwise, nulls to
     * the end). SplPriorityQueue can only order by a scalar priority, and no
     * scalar priority exists that reproduces that comparator — a heap swap
     * would silently change WHICH K items survive on string sort fields. The
     * "SQL pushdown (ORDER BY/LIMIT for flat rules)" alternative is deferred
     * for the same identity reason: MySQL JSON-collation ordering does not
     * agree with this comparator, and result identity for existing callers is
     * the hard constraint. Bounded MEMORY is achieved either way.
     *
     * @param string $libraryId Library to fetch from
     * @param int $limit Maximum items to return
     * @param string $sortBy Sort field
     * @param bool $sortDesc Sort descending
     * @param RuleNode|null $root Rule node for filtering (null means match all)
     * @return array<int, array<string, mixed>>
     */
    private function collectTopKSortedItems(
        string $libraryId,
        int $limit,
        string $sortBy,
        bool $sortDesc,
        ?RuleNode $root
    ): array {
        /** @var list<array<string, mixed>> $top Best-K seen so far, ordered best → worst. */
        $top = [];

        foreach ($this->iterateItemsForLibrary($libraryId) as $item) {
            if ($root !== null && !$this->evaluateNode($root, $item)) {
                continue;
            }

            if (count($top) < $limit) {
                $this->insertIntoSortedBuffer($top, $item, $sortBy, $sortDesc);
                continue;
            }

            // Buffer full: only a candidate strictly better than the current
            // worst kept item earns a slot; everything else is dropped here,
            // which is the entire point of the bound.
            $worst = $top[$limit - 1] ?? null;
            if ($worst !== null && $this->compareForSort($item, $worst, $sortBy, $sortDesc) < 0) {
                array_pop($top);
                $this->insertIntoSortedBuffer($top, $item, $sortBy, $sortDesc);
            }
        }

        return $top;
    }

    /**
     * Inserts one item into the descending-sorted top-K buffer.
     *
     * Scans from the tail (the worst end) and stops at the first position the
     * item does not outrank, so ties keep first-seen order — the same stable
     * ordering PHP 8's usort produces for the full-sort path.
     *
     * @param array<int, array<string, mixed>> $top
     * @param array<string, mixed> $item
     */
    private function insertIntoSortedBuffer(array &$top, array $item, string $sortBy, bool $sortDesc): void
    {
        $index = count($top);
        while ($index > 0 && $this->compareForSort($item, $top[$index - 1], $sortBy, $sortDesc) < 0) {
            $index--;
        }
        array_splice($top, $index, 0, [$item]);
    }

    /**
     * The single source of truth for sort ordering (M4).
     *
     * Mirrors exactly what {@see sortItems()}/{@see sortAndLimit()} used to
     * inline: metadata-first value lookup, nulls to the end, numeric spaceship
     * when both sides are numeric, case-insensitive string compare otherwise.
     * Negative result = $a sorts BEFORE $b.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function compareForSort(array $a, array $b, string $sortBy, bool $sortDesc): int
    {
        $metadataA = is_array($a['metadata'] ?? null) ? $a['metadata'] : [];
        $metadataB = is_array($b['metadata'] ?? null) ? $b['metadata'] : [];

        $valueA = $metadataA[$sortBy] ?? $a[$sortBy] ?? null;
        $valueB = $metadataB[$sortBy] ?? $b[$sortBy] ?? null;

        // Handle nulls - push to end
        if ($valueA === null && $valueB === null) {
            return 0;
        }
        if ($valueA === null) {
            return $sortDesc ? 1 : -1;
        }
        if ($valueB === null) {
            return $sortDesc ? -1 : 1;
        }

        $cmp = is_numeric($valueA) && is_numeric($valueB)
            ? $valueA <=> $valueB
            : strcasecmp($this->mixedToString($valueA), $this->mixedToString($valueB));

        return $sortDesc ? -$cmp : $cmp;
    }

    /**
     * Serialises a RuleNode tree back to JSON DSL.
     *
     * @param RuleNode $root Root node of the rule tree
     * @return string JSON DSL string
     *
     * @since 0.14.0
     */
    public function toJson(RuleNode $root): string
    {
        $json = json_encode($this->nodeToDsl($root), JSON_PRETTY_PRINT);
        return is_string($json) ? $json : '{}';
    }

    /**
     * Converts a RuleNode back to DSL array format.
     *
     * @param RuleNode $node Node to convert
     * @return array<string, mixed> DSL array
     */
    private function nodeToDsl(RuleNode $node): array
    {
        if ($node->isRule()) {
            return [
                'field' => $node->field,
                'op' => $node->operator,
                'value' => $node->value,
            ];
        }

        $rules = array_map(
            fn(RuleNode $child) => $this->nodeToDsl($child),
            $node->children
        );

        return [
            'logic' => match ($node->type) {
                RuleNode::TYPE_OR => 'or',
                RuleNode::TYPE_NOT => 'not',
                default => 'and',
            },
            'rules' => $rules,
        ];
    }
}
