<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Admin;

use FilesystemIterator;
use InvalidArgumentException;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

/**
 * Admin JSON API for browsing the filesystem when picking a library path
 * (Step 0.6).
 *
 *   - `GET /api/v1/admin/fs/browse?path=…` → the immediate SUBDIRECTORIES of
 *     `path`, restricted to the configured allowed roots. With no/empty `path`
 *     it returns the configured roots themselves as the top-level entry list,
 *     giving the picker a starting point.
 *
 * This is intentionally NOT a general file manager: it lists directories only
 * (never files), and supports no read/write/delete. Files within a directory
 * are excluded from the result.
 *
 * Path-traversal safety: every candidate path is canonicalised with
 * {@see realpath()} (which collapses `..` segments AND resolves symlinks) and
 * then checked against each allowed root with a trailing-slash prefix test —
 * `$real === $root || str_starts_with($real . '/', $root . '/')` — NEVER
 * `str_contains()`. Because realpath() canonicalises both `..` and symlinks,
 * this single check rejects `../` escapes and symlinks that point outside the
 * jail alike (both yield 403). This mirrors the canonical jail pattern in
 * {@see \Phlix\Server\Http\Controllers\AudiobookController::validateMediaPath()}.
 *
 * Route group is gated by {@see \Phlix\Server\Http\Middleware\AdminMiddleware}
 * (registered in {@see \Phlix\Server\Http\Routes\AdminRoutes}); non-admin
 * callers receive a JSON 401/403 from the middleware, so this controller
 * assumes it only runs for authenticated admins.
 *
 * Resident-memory rules: no `exit`/`die`, no blocking `sleep()`, no request
 * data parked in `static`/`global`. The allowed-roots list is shared/immutable
 * config data captured at construction, not request state, so it is safe. The
 * `realpath`/`is_dir` and directory-iteration calls are synchronous filesystem
 * syscalls, consistent with the existing
 * {@see \Phlix\Server\Http\Controllers\AudiobookController} precedent; there
 * is no async filesystem API in this stack.
 *
 * S-http-26 (phlix-server-http-030): the synchronous scan is now BOUNDED —
 * {@see listSubdirectories()} stops at {@see self::MAX_LIST_ENTRIES} directory
 * entries and flags the listing `truncated` instead of stat/path-building and
 * serialising a directory of unbounded size onto a shared HTTP worker.
 *
 * @package Phlix\Server\Http\Controllers\Admin
 * @since   0.6 (Filesystem-browse endpoint)
 */
final class FsBrowseController
{
    /**
     * SH-003 (M-SERVER-05 idiom): the operator-facing `message` carried by the
     * 500 envelope {@see browse()} emits on an unexpected failure. Filesystem
     * errors carry absolute paths; the class, message and origin are logged
     * server-side ({@see logFailure()}) and the wire carries this constant.
     * Envelope SHAPE unchanged, no wire error codes added — contract law.
     */
    // Concatenated to keep the PSR-12 warning-strict src gate happy; the
    // runtime value is one flat string (pinned verbatim by the law test).
    private const GENERIC_FAILURE_MESSAGE = 'An internal error occurred while browsing the '
        . 'filesystem. The details were logged server-side.';

    /**
     * S-http-26 (phlix-server-http-030): maximum number of subdirectory entries
     * a single browse listing returns. The browse roots are operator-configured
     * and by contract not small (a TV root can hold tens of thousands of show
     * directories), while the scan runs synchronously on a shared HTTP worker:
     * an unbounded listing blocks the worker for the whole stat/sort/serialise
     * pass. Past the cap the scan STOPS (no further entry is stat'd, path-built
     * or array-appended) and the response carries `truncated: true` so the
     * picker can disclose that the listing is partial. Matches the
     * LogController::MAX_LINES house precedent for "bounded synchronous read".
     */
    private const MAX_LIST_ENTRIES = 2000;

    /**
     * Canonicalised allowed roots (no trailing slash). Each entry is the
     * {@see realpath()} of a configured `browse_roots` path; roots that do not
     * resolve are dropped at construction.
     *
     * @var list<string>
     */
    private array $allowedRoots;

    /**
     * S-http-26: effective listing cap for {@see listSubdirectories()}.
     */
    private readonly int $maxListEntries;

    /**
     * @param list<string> $allowedRoots   Configured browse roots; each is
     *        canonicalised via {@see realpath()} and non-resolving entries are
     *        dropped. Survivors are stored without a trailing slash.
     * @param int          $maxListEntries S-http-26: listing cap; defaults to
     *        {@see self::MAX_LIST_ENTRIES}. A test seam for the truncation
     *        arms — the production wiring passes only the roots.
     *
     * @throws InvalidArgumentException If the cap is < 1 (fail fast at the
     *         seam rather than silently answering with empty listings).
     *
     * @since 0.6
     */
    public function __construct(array $allowedRoots, int $maxListEntries = self::MAX_LIST_ENTRIES)
    {
        if ($maxListEntries < 1) {
            throw new InvalidArgumentException(
                'FsBrowseController listing cap must be >= 1, got ' . $maxListEntries . '.'
            );
        }

        $resolved = [];
        foreach ($allowedRoots as $root) {
            $real = realpath($root);
            if ($real === false) {
                continue;
            }
            $resolved[] = rtrim($real, '/');
        }

        $this->allowedRoots   = $resolved;
        $this->maxListEntries = $maxListEntries;
    }

    /**
     * List the immediate subdirectories of `?path=`, jailed to the allowed
     * roots.
     *
     * GET /api/v1/admin/fs/browse?path=…
     *
     * Behaviour:
     *   - empty/absent `path` → 200 with the configured roots as the entry list
     *     (`data.path` and `data.parent` are `null`);
     *   - `realpath()` fails (non-existent / unresolvable) → 404;
     *   - resolves but is not a directory → 400;
     *   - resolves to a directory NOT under any allowed root (covers `../` and
     *     symlink escapes) → 403;
     *   - valid directory under a root → 200 with its immediate subdirectories,
     *     capped at {@see self::MAX_LIST_ENTRIES} entries with `truncated: true`
     *     when more entries existed past the cap (S-http-26);
     *
     * @param Request               $request The HTTP request.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON `{ success, data: { path, parent, entries,
     *         truncated } }` on success, or `{ success:false, error }` with the
     *         mapped status.
     *
     * @since 0.6
     */
    public function browse(Request $request, array $params): Response
    {
        try {
            $path = $request->queryString('path', '');

            if ($path === '' || $path === null) {
                return (new Response())->json([
                    'success'   => true,
                    'data'      => [
                        'path'      => null,
                        'parent'    => null,
                        'entries'   => $this->rootsAsEntries(),
                        // S-http-26: the roots list is construction-bounded,
                        // never truncated.
                        'truncated' => false,
                    ],
                ]);
            }

            $real = realpath($path);
            if ($real === false) {
                return (new Response())->status(404)->json([
                    'success' => false,
                    'error'   => 'Path not found',
                ]);
            }

            if (!is_dir($real)) {
                return (new Response())->status(400)->json([
                    'success' => false,
                    'error'   => 'Not a directory',
                ]);
            }

            if (!$this->isAllowed($real)) {
                return (new Response())->status(403)->json([
                    'success' => false,
                    'error'   => 'Path is outside the allowed roots',
                ]);
            }

            $listing = $this->listSubdirectories($real);

            $parentPath = dirname($real);
            $parent     = ($parentPath !== $real && $this->isAllowed($parentPath))
                ? $parentPath
                : null;

            return (new Response())->json([
                'success'   => true,
                'data'      => [
                    'path'      => $real,
                    'parent'    => $parent,
                    'entries'   => $listing['entries'],
                    // S-http-26 (phlix-server-http-030): additive flag — the
                    // listing stopped at the cap and more entries existed.
                    'truncated' => $listing['truncated'],
                ],
            ]);
        } catch (Throwable $e) {
            self::logFailure('Failed to browse filesystem', $e);
            return (new Response())->status(500)->json([
                'success' => false,
                'error'   => 'Failed to browse filesystem',
                'message' => self::GENERIC_FAILURE_MESSAGE,
            ]);
        }
    }

    /**
     * Build the entry list for the configured roots (the empty-path response).
     *
     * @return list<array{name: string, path: string}>
     */
    private function rootsAsEntries(): array
    {
        $entries = [];
        foreach ($this->allowedRoots as $root) {
            $entries[] = [
                'name' => basename($root),
                'path' => $root,
            ];
        }

        return $entries;
    }

    /**
     * List the immediate subdirectories of a (already validated) directory,
     * sorted by name. Files and the `.`/`..` entries are excluded; a symlinked
     * directory counts as a directory (`isDir()` follows links, matching the
     * `is_dir()` posture of the pre-S-http-26 scandir loop this replaces).
     *
     * S-http-26 (phlix-server-http-030): the scan is BOUNDED. Once the cap is
     * reached the iterator stops — no further entry is stat'd, path-built or
     * array-appended — so a directory of unbounded size costs O(cap) syscalls
     * instead of O(entries) on the shared HTTP worker. `truncated` is then
     * true exactly when more raw entries existed beyond the stopping point
     * (whether more DIRECTORIES existed is not asserted: deciding that would
     * cost the unbounded second pass the cap exists to prevent). The returned
     * subset is the first entries found in directory order, name-sorted.
     *
     * @param string $dir Canonical directory path.
     *
     * @return array{entries: list<array{name: string, path: string}>, truncated: bool}
     */
    private function listSubdirectories(string $dir): array
    {
        try {
            $iterator = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException) {
            // Unreadable or vanished between the realpath/is_dir validation
            // above and the open: same empty-listing posture as the old
            // `scandir() === false` arm (no 500 — browse degrades empty).
            return ['entries' => [], 'truncated' => false];
        }

        $entries   = [];
        $truncated = false;

        foreach ($iterator as $child) {
            // Narrowing idiom from MediaScanner's scan loops: FilesystemIterator
            // can yield pathname strings when constructed with CURRENT_AS_
            // PATHNAME, which the type system cannot rule out for this ctor.
            if (!$child instanceof SplFileInfo) {
                continue;
            }

            if (!$child->isDir()) {
                continue;
            }

            $name      = $child->getFilename();
            $entries[] = [
                'name' => $name,
                'path' => $dir . '/' . $name,
            ];

            if (count($entries) >= $this->maxListEntries) {
                // Advance one entry to learn whether the listing is partial,
                // then stop: everything past the cap stays unstat'd.
                $iterator->next();
                $truncated = $iterator->valid();
                break;
            }
        }

        usort($entries, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return ['entries' => $entries, 'truncated' => $truncated];
    }

    /**
     * SH-003: full exception detail goes to the HTTP log channel, never to the
     * wire. Mirrors AdminSettingsController::logFailure() (M-SERVER-05).
     *
     * @param string    $event Log event label (the per-arm copy).
     * @param Throwable $e     The caught failure.
     */
    private static function logFailure(string $event, Throwable $e): void
    {
        LoggerFactory::get(LogChannels::HTTP)->error($event, [
            'exception' => $e::class,
            'message'   => $e->getMessage(),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);
    }

    /**
     * Whether a canonical path is equal to or nested under an allowed root.
     *
     * Uses the trailing-slash prefix form so that a sibling such as
     * `/home-backup` cannot match the `/home` root.
     *
     * @param string $real A canonical (realpath'd) absolute path.
     *
     * @return bool True when the path is within the jail.
     */
    private function isAllowed(string $real): bool
    {
        foreach ($this->allowedRoots as $root) {
            if ($real === $root || str_starts_with($real . '/', $root . '/')) {
                return true;
            }
        }

        return false;
    }
}
