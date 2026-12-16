<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Metadata\LibraryMetadataMatcher;
use Phlix\Media\Metadata\MovieMetadataResolver;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Stringable;
use Workerman\Events\Select;
use Workerman\Events\Swoole;
use Workerman\Worker;

/**
 * S-server-metadata-08 (finding phlix-server-metadata-004) — the match sweep's
 * fan-out width decision table against the loop shape.
 *
 * `LibraryMetadataMatcher::effectiveFanOutWidth()` asks the very predicate the
 * HTTP client will consult per fetch — {@see \Phlix\Common\Http\EventLoopTls::requiresBlockingCurl()}
 * — against a canonical https provider base. On a loop that routes https
 * through the bounded blocking cURL arm (Swoole-shaped;
 * docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 2) the sweep dispatches
 * serialized: matches do not overlap, and claiming width 8 would hide the
 * exception's full stall cost behind a "concurrent" label. On loop shapes
 * where the async arm is live, the SV-3.5 ceiling of 8 applies unchanged —
 * pinning 1 there would suppress genuine overlap.
 *
 * The behavioral leg proves the serialized fan-out still visits every item
 * with the concurrent arm's log shape: the re-pin changes HOW MANY coroutines
 * run at once, never WHICH items run or what the batch returns.
 */
final class LibraryMetadataMatcherFanOutWidthTest extends TestCase
{
    use RunsInCoroutine;

    /** @var class-string|null */
    private ?string $originalEventLoop = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEventLoop = Worker::$eventLoopClass;
    }

    #[\Override]
    protected function tearDown(): void
    {
        Worker::$eventLoopClass = $this->originalEventLoop;
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: class-string|null, 1: int}>
     */
    public static function loopShapeToWidthTable(): array
    {
        return [
            'swoole loop serializes' => [Swoole::class, 1],
            'select loop keeps the ceiling' => [Select::class, 8],
            'default (unset) loop keeps the ceiling' => [null, 8],
        ];
    }

    #[DataProvider('loopShapeToWidthTable')]
    public function test_effective_fan_out_width_follows_the_loop_shape(?string $loopClass, int $expectedWidth): void
    {
        Worker::$eventLoopClass = $loopClass;

        $width = new ReflectionMethod(LibraryMetadataMatcher::class, 'effectiveFanOutWidth');

        $this->assertSame($expectedWidth, $width->invoke(null));
    }

    public function test_the_ceiling_constant_stays_the_documented_ceiling(): void
    {
        // The re-pin happened on the EFFECTIVE value (8 -> 1) for the blocking
        // loop shape; MAX_CONCURRENT_MATCHES itself remains the 8-wide ceiling
        // for async-live shapes, per its docblock.
        $constant = new \ReflectionClassConstant(LibraryMetadataMatcher::class, 'MAX_CONCURRENT_MATCHES');

        $this->assertSame(8, $constant->getValue());
    }

    /**
     * Recording bucket handed to closures (an object, so closures share it
     * unambiguously — same idiom as LibraryMetadataMatcherCoroutineForkTest).
     *
     * @return array{
     *     0: LibraryMetadataMatcher,
     *     1: object{calls: list<array{message: string, context: array<string, mixed>}>}
     * }
     */
    private function buildMatcher(): array
    {
        $record = new class {
            /** @var list<array{message: string, context: array<string, mixed>}> */
            public array $calls = [];
        };

        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('debug')->willReturnCallback(
            static function (string|Stringable $message, array $context = []) use ($record): void {
                $record->calls[] = ['message' => (string) $message, 'context' => $context];
            }
        );
        $logger->method('info')->willReturnCallback(
            static function (string|Stringable $message, array $context = []) use ($record): void {
                $record->calls[] = ['message' => (string) $message, 'context' => $context];
            }
        );
        $logger->method('warning')->willReturnCallback(
            static function (string|Stringable $message, array $context = []) use ($record): void {
                $record->calls[] = ['message' => (string) $message, 'context' => $context];
            }
        );

        $resolver = $this->createMock(MovieMetadataResolver::class);
        $resolver->method('resolve')->willReturn(null);

        $items = $this->createMock(ItemRepository::class);

        $matcher = new LibraryMetadataMatcher(
            items: $items,
            resolver: $resolver,
            logger: $logger,
            forceRefresh: true,
        );

        return [$matcher, $record];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function batchOf(int $count): array
    {
        $batch = [];
        for ($i = 0; $i < $count; $i++) {
            $batch[] = [
                'id' => '00000000-0000-4000-8000-00000000000' . $i,
                'name' => 'Matrix ' . $i,
                'type' => 'movie',
            ];
        }

        return $batch;
    }

    public function test_serialized_fan_out_still_visits_every_item(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        // Production loop shape: https provider fetches take the blocking arm,
        // so the sweep must dispatch serialized (width 1) — while still
        // processing every item through the concurrent arm.
        Worker::$eventLoopClass = Swoole::class;

        [$matcher, $record] = $this->buildMatcher();

        $matchBatch = new ReflectionMethod(LibraryMetadataMatcher::class, 'matchBatchConcurrently');

        $result = $this->runInCoroutine(
            fn () => $matchBatch->invoke($matcher, $this->batchOf(4), null, 'library-1')
        );

        $this->assertSame(['matched' => 0, 'processed' => 4], $result);

        $notMatched = array_values(array_filter(
            $record->calls,
            static fn (array $call): bool => $call['message'] === 'LibraryMetadataMatcher: item not matched'
        ));
        $this->assertCount(4, $notMatched, 'a serialized fan-out still visits every item');
        $this->assertArrayNotHasKey(
            'processed',
            $notMatched[0]['context'],
            'the dispatch still takes the concurrent arm shape (per-item log, no batch counters)'
        );
    }
}
