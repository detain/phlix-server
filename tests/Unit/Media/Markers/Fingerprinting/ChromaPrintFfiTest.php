<?php

namespace Phlix\Tests\Unit\Media\Markers\Fingerprinting;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Markers\Fingerprinting\ChromaPrintFfi;
use Phlix\Media\Markers\Fingerprinting\ChromaPrintNotAvailableException;

class ChromaPrintFfiTest extends TestCase
{
    public function testIsAvailableFalseWhenFfiUnavailable(): void
    {
        $chromaprint = new ChromaPrintFfi();
        $result = $chromaprint->isAvailable();

        // The path contract cannot be served through the context-based
        // libchromaprint C ABI, so availability is false on every host
        // (phlix-server-library-003): the fpcalc path is the shipped one.
        $this->assertFalse($result);
    }

    public function testFingerprintAlwaysThrowsNotAvailable(): void
    {
        $chromaprint = new ChromaPrintFfi();

        $this->expectException(ChromaPrintNotAvailableException::class);
        $chromaprint->fingerprint('/any/path.mkv');
    }

    public function testIsAvailableReturnsConsistentResult(): void
    {
        $chromaprint = new ChromaPrintFfi();
        $first = $chromaprint->isAvailable();
        $second = $chromaprint->isAvailable();

        $this->assertEquals($first, $second);
    }

    /**
     * The cdef must name only the REAL libchromaprint exports (the
     * raw-fingerprint reader and the context releaser) and none of the
     * fictional path-based symbols this class once carried
     * (phlix-server-library-003). The fictional names are assembled from
     * fragments so this test file itself carries no literal reference.
     */
    public function testCdefPinsTheTwoRealExports(): void
    {
        $method = new \ReflectionMethod(ChromaPrintFfi::class, 'getFFIDecls');
        $method->setAccessible(true);
        $decls = $method->invoke(new ChromaPrintFfi());

        $this->assertStringContainsString('chromaprint_get_raw_fingerprint', $decls);
        $this->assertStringContainsString('chromaprint_free', $decls);

        $fictionPathBased = 'chromaprint_generate_' . 'fingerprint';
        $fictionFree = 'chromaprint_free_' . 'fingerprint';
        $this->assertStringNotContainsString($fictionPathBased, $decls);
        $this->assertStringNotContainsString($fictionFree, $decls);
    }

    /**
     * The FFI handle is a memoized lazy property (phlix-server-library-041):
     * one cdef per instance instead of one per call, starting null until
     * the probe actually loads the library.
     */
    public function testFfiHandleIsAMemoizedLazyProperty(): void
    {
        $property = new \ReflectionProperty(ChromaPrintFfi::class, 'ffiHandle');
        $property->setAccessible(true);

        $type = (string) $property->getType();
        $this->assertStringContainsString('FFI', $type);
        $this->assertTrue($property->getType()->allowsNull());

        $chromaprint = new ChromaPrintFfi();
        $this->assertNull($property->getValue($chromaprint));
    }
}
