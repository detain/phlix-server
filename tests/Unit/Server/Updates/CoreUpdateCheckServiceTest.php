<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Updates;

use Phlix\Admin\SettingsRepository;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Version;
use Phlix\Server\Updates\CoreUpdateCheckService;
use Phlix\Server\Updates\CoreUpdateStatus;
use Phlix\Server\Updates\VersionMarkerFetcherInterface;
use Phlix\Tests\Support\Database\InMemoryServerSettingsConnection;
use Phlix\Tests\Support\Updates\RecordingVersionMarkerFetcher;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * {@see CoreUpdateCheckService} — S74 / updates.md #48.
 *
 * Every test here runs a REAL {@see SettingsRepository} over an in-memory
 * `server_settings` table ({@see InMemoryServerSettingsConnection}), so the
 * write→read round-trip the status endpoint depends on is actually exercised
 * rather than stubbed. A `createMock(SettingsRepository::class)` would answer
 * `getOverride()` with a canned value no matter what `set()` did, and the whole
 * "a fetched marker reaches the status payload" claim would go unproven.
 *
 * Concurrency pins run against one of TWO fetch doubles: the synchronous
 * {@see RecordingVersionMarkerFetcher} for single-dispatch behavior, and the
 * file-local {@see DeferredVersionMarkerFetcher} which lets a test hold two
 * dispatches in flight and answer them in any order — the shape the real
 * AsyncVersionMarkerFetcher has on the event loop.
 *
 * @package Phlix\Tests\Unit\Server\Updates
 */
final class CoreUpdateCheckServiceTest extends TestCase
{
    private const MARKER_URL = 'https://example.invalid/VERSION';
    private const UPDATE_COMMAND = 'curl -fsSL https://example.invalid/install.sh | sudo bash -s -- --update -y';

    private InMemoryServerSettingsConnection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new InMemoryServerSettingsConnection();
    }

    private function configDir(): string
    {
        return dirname(__DIR__, 4) . '/config';
    }

    private function settings(): SettingsRepository
    {
        return new SettingsRepository($this->db, $this->configDir());
    }

    /**
     * A fetcher that calls back synchronously with a fixed outcome.
     */
    private function fetcher(?string $body, ?string $error = null): RecordingVersionMarkerFetcher
    {
        return new RecordingVersionMarkerFetcher($body, $error);
    }

    private function service(
        VersionMarkerFetcherInterface $fetcher,
        string $currentVersion = '1.2.2',
    ): CoreUpdateCheckService {
        return new CoreUpdateCheckService(
            $this->settings(),
            $fetcher,
            $this->createMock(StructuredLogger::class),
            self::MARKER_URL,
            self::UPDATE_COMMAND,
            $currentVersion,
        );
    }

    // ------------------------------------------------------------------
    // The comparison itself
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function comparisonProvider(): array
    {
        return [
            'patch bump is newer'          => ['1.2.3', '1.2.2', true],
            'minor bump is newer'          => ['1.3.0', '1.2.2', true],
            'major bump is newer'          => ['2.0.0', '1.2.2', true],
            'leading v is tolerated'       => ['v1.3.0', '1.2.2', true],
            'trailing newline tolerated'   => ["1.3.0\n", '1.2.2', true],
            'identical is NOT newer'       => ['1.2.2', '1.2.2', false],
            'older is NOT newer'           => ['1.2.1', '1.2.2', false],
            'pre-release below release'    => ['1.2.2-rc1', '1.2.2', false],
            'release above pre-release'    => ['1.2.2', '1.2.2-rc1', true],
            'html page is NOT newer'       => ['<!DOCTYPE html>', '1.2.2', false],
            'empty marker is NOT newer'    => ['', '1.2.2', false],
            'two-part version rejected'    => ['1.3', '1.2.2', false],
            'garbage current is NOT newer' => ['9.9.9', 'not-a-version', false],
        ];
    }

    #[DataProvider('comparisonProvider')]
    public function testIsNewerComparesStrictly(string $candidate, string $current, bool $expected): void
    {
        self::assertSame($expected, CoreUpdateCheckService::isNewer($candidate, $current));
    }

    public function testNormaliseStripsDecorationAndRejectsNonVersions(): void
    {
        self::assertSame('1.2.2', CoreUpdateCheckService::normalise("  v1.2.2\n"));
        self::assertSame('1.2.2-rc1', CoreUpdateCheckService::normalise('1.2.2-rc1'));
        self::assertNull(CoreUpdateCheckService::normalise(''));
        self::assertNull(CoreUpdateCheckService::normalise('   '));
        self::assertNull(CoreUpdateCheckService::normalise('404: Not Found'));
        self::assertNull(CoreUpdateCheckService::normalise('1.2.2 extra'));
    }

    // ------------------------------------------------------------------
    // check() → persistence → status()
    // ------------------------------------------------------------------

    /**
     * AC1, at the service layer: a SEEDED NEWER marker must make the status
     * report an available update.
     */
    public function testASeededNewerMarkerMakesTheStatusReportAnUpdate(): void
    {
        $service = $this->service($this->fetcher("9.9.9\n"));

        $seen = null;
        $service->check(static function (CoreUpdateStatus $status) use (&$seen): void {
            $seen = $status;
        });

        self::assertInstanceOf(CoreUpdateStatus::class, $seen);
        self::assertTrue($seen->updateAvailable);
        self::assertSame('9.9.9', $seen->latestVersion);
        self::assertSame('1.2.2', $seen->currentVersion);
        self::assertNull($seen->lastError);
        self::assertIsInt($seen->lastCheckedAt);
        self::assertSame(self::UPDATE_COMMAND, $seen->updateCommand);

        // And it survives into a FRESH service instance reading the same rows —
        // i.e. it was persisted, not merely returned.
        self::assertTrue($this->service($this->fetcher(null, 'unused'))->status()->updateAvailable);
    }

    /**
     * CONTROL for the test above: an identical marker must NOT report an update.
     * Without this, "updateAvailable is true" could be a constant.
     */
    public function testAnIdenticalMarkerReportsNoUpdate(): void
    {
        $service = $this->service($this->fetcher('1.2.2'));
        $service->check();

        $status = $service->status();
        self::assertFalse($status->updateAvailable);
        self::assertSame('1.2.2', $status->latestVersion);
    }

    public function testAnOlderMarkerReportsNoUpdate(): void
    {
        $service = $this->service($this->fetcher('1.0.0'));
        $service->check();

        self::assertFalse($service->status()->updateAvailable);
    }

    public function testTheMarkerUrlHandedToTheFetcherIsTheConfiguredOne(): void
    {
        $fetcher = $this->fetcher('1.2.2');
        $this->service($fetcher)->check();

        self::assertSame([self::MARKER_URL], $fetcher->urls);
    }

    public function testAFetchErrorIsRecordedAndLeavesTheLastKnownVersionIntact(): void
    {
        $this->service($this->fetcher('9.9.9'))->check();

        $service = $this->service($this->fetcher(null, 'connection refused'));
        $service->check();

        $status = $service->status();
        self::assertSame('connection refused', $status->lastError);
        self::assertSame('9.9.9', $status->latestVersion, 'A failed poll must not erase the last good marker.');
        self::assertTrue($status->updateAvailable);
    }

    public function testAnUnparseableMarkerIsRecordedAsAnErrorRatherThanStored(): void
    {
        $service = $this->service($this->fetcher('<!DOCTYPE html><html>404</html>'));
        $service->check();

        $status = $service->status();
        self::assertNull($status->latestVersion);
        self::assertFalse($status->updateAvailable);
        self::assertSame('update check: version marker is not a semver string', $status->lastError);
    }

    public function testASuccessfulCheckClearsAPreviousError(): void
    {
        $this->service($this->fetcher(null, 'dns failure'))->check();
        self::assertSame('dns failure', $this->service($this->fetcher('1.2.2'))->status()->lastError);

        $service = $this->service($this->fetcher('1.2.3'));
        $service->check();

        self::assertNull($service->status()->lastError);
    }

    public function testStatusPerformsNoFetchAtAll(): void
    {
        $fetcher = $this->fetcher('9.9.9');
        $service = $this->service($fetcher);

        $service->status();

        self::assertSame([], $fetcher->urls, 'status() must never reach the network — it answers an HTTP request.');
    }

    // ------------------------------------------------------------------
    // The check_enabled gate
    // ------------------------------------------------------------------

    public function testTheCheckDefaultsToEnabledFromConfig(): void
    {
        self::assertTrue($this->service($this->fetcher('1.2.2'))->isCheckEnabled());
    }

    public function testADisabledCheckFetchesNothing(): void
    {
        $service = $this->service($this->fetcher('9.9.9'));
        $service->setCheckEnabled(false);

        $fetcher = $this->fetcher('9.9.9');
        $disabled = $this->service($fetcher);

        $reported = null;
        $disabled->check(static function (CoreUpdateStatus $status) use (&$reported): void {
            $reported = $status;
        });

        self::assertSame([], $fetcher->urls, 'A disabled check must not issue an outbound request.');
        self::assertInstanceOf(CoreUpdateStatus::class, $reported);
        self::assertFalse($reported->checkEnabled);
        self::assertNull($reported->latestVersion);
    }

    /**
     * S273: `updates.check_enabled` governs the PERIODIC poll
     * ({@see testADisabledCheckFetchesNothing}). An operator explicitly asking
     * for a check goes through `checkNow()` and MUST fetch despite the toggle —
     * otherwise the admin button would be exactly the dishonest trigger S273
     * exists to remove. The response still tells the truth about the toggle
     * (`checkEnabled` false) while the check refreshes the version.
     */
    public function testCheckNowFetchesEvenWhenThePeriodicCheckIsDisabled(): void
    {
        $service = $this->service($this->fetcher('1.2.2'));
        $service->setCheckEnabled(false);

        $fetcher = $this->fetcher('9.9.9');
        $disabled = $this->service($fetcher);

        $reported = null;
        $disabled->checkNow(static function (CoreUpdateStatus $status) use (&$reported): void {
            $reported = $status;
        });

        self::assertSame(
            [self::MARKER_URL],
            $fetcher->urls,
            'An explicit check must be dispatched even while the periodic poll is disabled.',
        );
        self::assertInstanceOf(CoreUpdateStatus::class, $reported);
        self::assertFalse($reported->checkEnabled, 'The toggle state must still be reported truthfully.');
        self::assertSame('9.9.9', $reported->latestVersion);
    }

    public function testTheToggleRoundTripsThroughPersistedSettings(): void
    {
        $service = $this->service($this->fetcher('1.2.2'));

        $service->setCheckEnabled(false);
        self::assertFalse($this->service($this->fetcher('1.2.2'))->isCheckEnabled());

        $service->setCheckEnabled(true);
        self::assertTrue($this->service($this->fetcher('1.2.2'))->isCheckEnabled());
    }

    /**
     * A fetcher that records each dispatch's completion and defers it, so a
     * test can hold two checks in flight at once — the exact shape an
     * AsyncVersionMarkerFetcher has in production and RecordingVersionMarkerFetcher
     * cannot express (it calls back synchronously).
     */
    private function deferredFetcher(): DeferredVersionMarkerFetcher
    {
        return new DeferredVersionMarkerFetcher();
    }

    /**
     * phlix-server-platform-047: two checkNow() callers sharing one service
     * instance (the DI-wired controller on a resident worker) must BOTH be
     * answered. With the old single slot the second dispatch overwrote the
     * first caller's callback and neither caller could tell.
     */
    public function testTwoConcurrentDispatchesBothCallbacksFireExactlyOnce(): void
    {
        $fetcher = $this->deferredFetcher();
        $service = $this->service($fetcher);

        $first = null;
        $second = null;
        $firstCount = 0;
        $secondCount = 0;
        $service->checkNow(static function (CoreUpdateStatus $status) use (&$first, &$firstCount): void {
            $first = $status;
            $firstCount++;
        });
        $service->checkNow(static function (CoreUpdateStatus $status) use (&$second, &$secondCount): void {
            $second = $status;
            $secondCount++;
        });

        // Neither has answered yet — both are genuinely in flight.
        self::assertSame([self::MARKER_URL, self::MARKER_URL], $fetcher->urls);
        self::assertNull($first);
        self::assertNull($second);

        // Completions arrive in dispatch order; each fires ONLY its own caller.
        self::assertTrue($fetcher->completeNext('9.9.9'));
        self::assertInstanceOf(CoreUpdateStatus::class, $first);
        self::assertSame('9.9.9', $first->latestVersion);
        self::assertSame(1, $firstCount);
        // The zero count IS the isolation law: had the completion answered the
        // second dispatch too, its callback would have fired and incremented.
        self::assertSame(0, $secondCount, 'A completion must not answer a different dispatch.');

        self::assertTrue($fetcher->completeNext('9.9.9'));
        self::assertInstanceOf(CoreUpdateStatus::class, $second);
        self::assertSame(1, $firstCount, 'The first callback must not re-fire.');
        self::assertSame(1, $secondCount);
    }

    /**
     * The same law on the ERROR arm: the first transport to fail answers ONLY
     * its own caller (completions arrive per dispatch — the transport has no
     * notion of "the other request"), and the still-in-flight caller's slot
     * survives the other's completion untouched.
     */
    public function testAConcurrentDispatchFailureAnswersOnlyItsOwnCaller(): void
    {
        $fetcher = $this->deferredFetcher();
        $service = $this->service($fetcher);

        $failed = null;
        $kept = null;
        $service->checkNow(static function (CoreUpdateStatus $status) use (&$failed): void {
            $failed = $status;
        });
        $service->checkNow(static function (CoreUpdateStatus $status) use (&$kept): void {
            $kept = $status;
        });

        self::assertTrue($fetcher->completeNext(null, 'tls handshake failed'));

        self::assertInstanceOf(CoreUpdateStatus::class, $failed);
        self::assertSame('tls handshake failed', $failed->lastError);
        self::assertNull($kept, 'The still-in-flight dispatch must not be answered by another completion.');

        self::assertTrue($fetcher->completeNext('9.9.9'));
        self::assertInstanceOf(CoreUpdateStatus::class, $kept);
        self::assertSame('9.9.9', $kept->latestVersion);
        self::assertNull($kept->lastError, 'The later success clears the persisted error, as any check does.');
    }

    /**
     * Resident-memory bound on the queue: a fetcher that breaks its
     * 'dispatches and calls back exactly once' contract by throwing
     * synchronously must leave its slot disarmed (so a later, completed
     * dispatch cannot inherit the abandoned callback) AND must still let the
     * throw reach the caller — AdminUpdatesController's 503 path unchanged.
     */
    public function testASynchronousFetcherThrowDisarmsItsSlotAndPropagates(): void
    {
        $fetcher = $this->deferredFetcher();
        $fetcher->throwNext = true;
        $service = $this->service($fetcher);

        $abandoned = 0;
        $later = 0;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('transport exploded');
        try {
            $service->checkNow(static function () use (&$abandoned): void {
                $abandoned++;
            });
        } finally {
            // Run the completed dispatch here, not after the expectation:
            // expectException makes everything below its propagate unreachable,
            // and a skipped re-fire assertion asserts nothing.
            $service->checkNow(static function () use (&$later): void {
                $later++;
            });
            self::assertTrue($fetcher->completeNext('9.9.9'));
            self::assertSame(0, $abandoned, 'The abandoned callback must never fire.');
            self::assertSame(1, $later);
            // Drainage pin: reflection on the real queue, so a missing disarm
            // on the throw path cannot hide behind callback semantics.
            $slots = new \ReflectionProperty(CoreUpdateCheckService::class, 'pendingCompletions');
            self::assertSame([], $slots->getValue($service), 'Every armed slot must be cleared by its own dispatch.');
        }
    }

    // ------------------------------------------------------------------
    // Resident-memory / robustness
    // ------------------------------------------------------------------

    public function testTheCompletionCallbackFiresExactlyOncePerCheck(): void
    {
        $calls = 0;
        $service = $this->service($this->fetcher('1.2.3'));
        $service->check(static function () use (&$calls): void {
            $calls++;
        });

        self::assertSame(1, $calls);

        // A second check with no callback must not re-fire the first one. This
        // pins the per-dispatch slot semantics: with the old single slot it
        // passed for the wrong reason (the NULL arm OVERWROTE the stored
        // callback), and with an un-cleared slot it would fail loudly.
        $service->check();
        // The assert AFTER the second check() is the toothed part: still 1 is
        // the contract, invisible under the constant fold.
        self::assertSame(1, $calls); // @phpstan-ignore staticMethod.alreadyNarrowedType
    }

    public function testAThrowingCompletionCallbackDoesNotEscape(): void
    {
        $service = $this->service($this->fetcher('1.2.3'));

        $service->check(static function (): void {
            throw new \RuntimeException('subscriber blew up');
        });

        // Reaching here at all is the assertion: a throw escaping check() would
        // land in a Workerman timer callback and take the worker's tick.
        self::assertSame('1.2.3', $service->status()->latestVersion);
    }

    public function testTheDefaultCurrentVersionIsTheCompiledConstant(): void
    {
        $service = new CoreUpdateCheckService(
            $this->settings(),
            $this->fetcher('1.2.2'),
            $this->createMock(StructuredLogger::class),
            self::MARKER_URL,
            self::UPDATE_COMMAND,
        );

        self::assertSame(Version::STRING, $service->status()->currentVersion);
    }

    public function testTheStatusArrayIsTheCamelCaseWireShape(): void
    {
        $service = $this->service($this->fetcher('9.9.9'));
        $service->check();

        self::assertSame(
            [
                'currentVersion',
                'latestVersion',
                'updateAvailable',
                'checkEnabled',
                'lastCheckedAt',
                'lastError',
                'updateCommand',
            ],
            array_keys($service->status()->toArray()),
        );
    }
}

/**
 * Fetch double that defers every completion until the test answers it, in
 * dispatch order — the manual pump the concurrency pins in
 * {@see CoreUpdateCheckServiceTest} need to hold two checks in flight on one
 * service instance ({@see AsyncVersionMarkerFetcher} is the production shape
 * this mirrors; {@see RecordingVersionMarkerFetcher} calls back synchronously
 * and cannot express overlap).
 */
final class DeferredVersionMarkerFetcher implements VersionMarkerFetcherInterface
{
    /** @var list<string> Every URL handed to fetch(), in dispatch order. */
    public array $urls = [];

    /** @var list<callable(?string,?string):void> Unanswered completions. */
    private array $queued = [];

    /**
     * When true, the NEXT fetch() throws synchronously instead of queueing —
     * the contract-breaking transport the disarm pin needs (same message as
     * {@see RecordingVersionMarkerFetcher}'s throw arm).
     */
    public bool $throwNext = false;

    public function fetch(string $url, callable $onDone): void
    {
        $this->urls[] = $url;

        if ($this->throwNext) {
            $this->throwNext = false;
            throw new \RuntimeException('transport exploded');
        }

        $this->queued[] = $onDone;
    }

    /**
     * Answer the oldest in-flight dispatch.
     *
     * @return bool False when nothing is in flight (a test bug, never silent).
     */
    public function completeNext(?string $body, ?string $error = null): bool
    {
        $onDone = array_shift($this->queued);
        if ($onDone === null) {
            return false;
        }

        $onDone($body, $error);
        return true;
    }

    /**
     * @return int Number of dispatches still unanswered.
     */
    public function inFlight(): int
    {
        return count($this->queued);
    }
}
