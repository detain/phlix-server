<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use Phlix\Media\Metadata\MetadataHttpClient;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Finding phlix-server-metadata-033 (seat phlix-server__metadata::S-metadata-030).
 *
 * The cURL fallback arm of MetadataHttpClient set CURLOPT_TIMEOUT but never a
 * connect bound, so the connect phase could consume the entire transfer budget
 * and one black-holed provider IP stretched worst-case latency past the cost
 * registered in docs/dev/BLOCKING_IO_EXCEPTIONS.md (Exception 2).
 *
 * This is an option-SHAPE guard, not a string census: a bare
 * "does CURLOPT_CONNECTTIMEOUT appear in the file" grep stays green even when
 * the option is set BEFORE the transfer timeout is read, or set to a value
 * that silently masks it — the register's own analysis ("Which cURL option is
 * the bound") proves the two options interact, so the pin asserts the ORDERED
 * setopt list of the real requestCurl() source: CURLOPT_CONNECTTIMEOUT must
 * sit immediately beside CURLOPT_TIMEOUT, the connect arm must reference the
 * named constant (not a drifting literal), and the constant must equal the
 * documented 10 s connect budget the family pins (ImdbDatasetImporter::
 * CONNECT_TIMEOUT_SECONDS, ArtworkStorage::CONNECT_TIMEOUT, S3Client).
 */
final class MetadataHttpClientConnectTimeoutTest extends TestCase
{
    private const METADATA_SRC = __DIR__ . '/../../../../src/Media/Metadata/MetadataHttpClient.php';

    /**
     * Ordered list of curl option constants set in requestCurl()'s body,
     * extracted from the REAL method source (slice between its signature and
     * the next top-level method), so a shuffle inside the arm reddens this.
     *
     * @return list<string>
     */
    private static function curlArmOptionOrder(): array
    {
        $source = file_get_contents(self::METADATA_SRC);
        self::assertIsString($source, 'readable census target expected at ' . self::METADATA_SRC);

        $start = strpos($source, 'protected function requestCurl(');
        self::assertIsInt($start, 'requestCurl() seam moved — the option-shape guard must not go silently blind');

        // Next protected/public method declaration after the signature is the
        // arm's end; the file's remaining methods all open with a visibility
        // keyword at column 4.
        $tail = substr($source, $start + strlen('protected function requestCurl('));
        $hits = [];
        $matched = preg_match(
            '/\n    (?:protected|public|private) (?:static )?function /',
            $tail,
            $hits,
            PREG_OFFSET_CAPTURE
        );
        self::assertSame(1, $matched, 'requestCurl() method-body terminator not found');
        $body = substr($tail, 0, $hits[0][1]);

        $matches = [];
        $found = preg_match_all(
            '/curl_setopt\s*\(\s*\$ch\s*,\s*(CURLOPT_[A-Z_]+)/',
            $body,
            $matches
        );
        self::assertIsInt($found);
        self::assertGreaterThan(0, $found, 'no curl_setopt arms parsed from requestCurl() — the scanner broke');

        return $matches[1];
    }

    public function test_curl_arm_sets_connect_timeout_beside_transfer_timeout(): void
    {
        $order = self::curlArmOptionOrder();

        $timeoutAt = array_search('CURLOPT_TIMEOUT', $order, true);
        self::assertIsInt($timeoutAt, 'CURLOPT_TIMEOUT must stay set in the curl arm (Exception 2 bound)');

        $connectAt = array_search('CURLOPT_CONNECTTIMEOUT', $order, true);
        self::assertIsInt(
            $connectAt,
            'finding metadata-033: the curl arm must set CURLOPT_CONNECTTIMEOUT; without it the connect '
            . 'phase can consume the entire transfer budget on one black-holed provider IP'
        );

        self::assertSame(
            $timeoutAt + 1,
            $connectAt,
            'CURLOPT_CONNECTTIMEOUT must sit immediately beside CURLOPT_TIMEOUT — the adjacency is the '
            . 'documented pairing (register: "a narrower duplicate"); separating them invites a future '
            . 'shuffle that re-widens the connect hole'
        );
    }

    public function test_connect_timeout_reads_the_named_constant_not_a_literal(): void
    {
        $source = file_get_contents(self::METADATA_SRC);
        self::assertIsString($source);

        self::assertMatchesRegularExpression(
            '/curl_setopt\(\$ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS\)/',
            $source,
            'the connect arm must consume the named constant so the value has one home; a second bare '
            . 'literal would let the pin and the register drift apart'
        );
    }

    public function test_connect_timeout_constant_equals_the_documented_connect_budget(): void
    {
        $value = (new ReflectionClass(MetadataHttpClient::class))->getConstant('CONNECT_TIMEOUT_SECONDS');

        self::assertSame(
            10,
            $value,
            'docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 2 registers the metadata curl fallback among the '
            . '<=10 s per-fetch bound holders and the sibling clients (ImdbDatasetImporter, ArtworkStorage, '
            . 'S3Client) all pin 10 s; changing this value requires re-registering the cost'
        );
    }

    public function test_connect_budget_never_exceeds_the_default_transfer_timeout(): void
    {
        $defaultTimeout = (new ReflectionMethod(MetadataHttpClient::class, '__construct'))
            ->getParameters()[2]
            ->getDefaultValue();

        self::assertSame(10, $defaultTimeout, 'constructor default transfer timeout moved — re-check this pin');

        $connect = (new ReflectionClass(MetadataHttpClient::class))->getConstant('CONNECT_TIMEOUT_SECONDS');

        // $defaultTimeout is already narrowed to int by the assertSame above.
        self::assertIsInt($connect);
        self::assertLessThanOrEqual(
            $defaultTimeout,
            $connect,
            'a connect budget above the shipped default transfer timeout would let the narrower bound '
            . 'never fire at defaults, silently restoring the metadata-033 hole for default callers'
        );
    }
}
