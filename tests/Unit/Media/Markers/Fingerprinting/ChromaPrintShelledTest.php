<?php

namespace Phlix\Tests\Unit\Media\Markers\Fingerprinting;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Markers\Fingerprinting\ChromaPrintFingerprintFailedException;
use Phlix\Media\Markers\Fingerprinting\ChromaPrintShelled;

class ChromaPrintShelledTest extends TestCase
{
    private string $tempFpcalc;
    private string $tempDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/chromaprint_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        $this->tempFpcalc = $this->tempDir . '/fpcalc';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (file_exists($this->tempFpcalc)) {
            unlink($this->tempFpcalc);
        }
        // Remove any test files in tempDir
        $files = glob($this->tempDir . "/*") ?: [];
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    public function testFingerprintParsesFpcalcOutput(): void
    {
        $script = <<<'BASH'
#!/bin/bash
echo "FINGERPRINT=ABC123DEF456"
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0755);

        $tempFile = $this->tempDir . '/test.mkv';
        touch($tempFile);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc);
        $result = $chromaprint->fingerprint($tempFile);

        $this->assertEquals('ABC123DEF456', $result);
    }

    public function testIsAvailableChecksBinaryExists(): void
    {
        $chromaprint = new ChromaPrintShelled('/nonexistent/fpcalc');
        $result = $chromaprint->isAvailable();

        $this->assertFalse($result);
    }

    public function testIsAvailableReturnsTrueForExecutableBinary(): void
    {
        $script = <<<'BASH'
#!/bin/bash
echo "Usage: fpcalc [options] file"
exit 0
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0755);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc);
        $result = $chromaprint->isAvailable();

        $this->assertTrue($result);
    }

    public function testFingerprintThrowsWhenFileNotFound(): void
    {
        $script = <<<'BASH'
#!/bin/bash
echo "FINGERPRINT=ABC123"
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0755);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc);

        $this->expectException(ChromaPrintFingerprintFailedException::class);
        $chromaprint->fingerprint('/nonexistent/file.mkv');
    }

    public function testFingerprintThrowsOnNonZeroExitCode(): void
    {
        $script = <<<'BASH'
#!/bin/bash
echo "ERROR: Invalid file" >&2
exit 1
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0755);

        $tempFile = $this->tempDir . '/test.mkv';
        touch($tempFile);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc);

        $this->expectException(ChromaPrintFingerprintFailedException::class);
        $chromaprint->fingerprint($tempFile);
    }

    public function testFingerprintThrowsWhenNoFingerprintLine(): void
    {
        $script = <<<'BASH'
#!/bin/bash
echo "DURATION=120"
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0755);

        $tempFile = $this->tempDir . '/test.mkv';
        touch($tempFile);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc);

        $this->expectException(ChromaPrintFingerprintFailedException::class);
        $chromaprint->fingerprint($tempFile);
    }

    public function testIsAvailableReturnsFalseForNonExecutable(): void
    {
        $script = <<<'BASH'
#!/bin/bash
echo "Usage"
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0644);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc);
        $result = $chromaprint->isAvailable();

        $this->assertFalse($result);
    }

    /**
     * S-server-library-10 (-031): a wedged fpcalc (sleep-forever binary) must
     * throw via the Bounded::run() deadline — the legacy capture() mode's
     * timeout parameter was vacuous and the call hung until the child
     * finished. The `exec` form in the script makes the wedged sleep the
     * DIRECT child, so the kill ladder reaps it (no orphan).
     */
    public function testFingerprintWedgedBinaryThrowsViaDeadline(): void
    {
        $script = <<<'BASH'
#!/bin/bash
exec sleep 60
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0755);

        $tempFile = $this->tempDir . '/test.mkv';
        touch($tempFile);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc, null, 1);

        $start = hrtime(true);
        try {
            $chromaprint->fingerprint($tempFile);
            $this->fail('a wedged fpcalc binary must throw via the Bounded deadline');
        } catch (ChromaPrintFingerprintFailedException $e) {
            $elapsedSeconds = (hrtime(true) - $start) / 1e9;

            $this->assertStringContainsString('timed out', $e->getMessage());
            $this->assertLessThan(
                10,
                $elapsedSeconds,
                'the 1 s deadline + kill ladder must end the wedged spawn promptly'
            );
        }
    }

    /**
     * S-server-library-10 (-031): the availability probe runs inside the
     * factory build path, so it must fail FAST on a wedged binary — a bounded
     * false, never an unbounded spawn.
     */
    public function testIsAvailableWedgedBinaryFailsFast(): void
    {
        $script = <<<'BASH'
#!/bin/bash
exec sleep 60
BASH;
        file_put_contents($this->tempFpcalc, $script);
        chmod($this->tempFpcalc, 0755);

        $chromaprint = new ChromaPrintShelled($this->tempFpcalc);

        $start = hrtime(true);
        $result = $chromaprint->isAvailable();
        $elapsedSeconds = (hrtime(true) - $start) / 1e9;

        $this->assertFalse($result, 'a wedged availability probe must report false, never hang the build');
        $this->assertLessThan(
            15,
            $elapsedSeconds,
            'the availability probe deadline must cap the wedged spawn'
        );
    }

    /**
     * S-server-library-10 (-031) acceptance: the implementation carries no
     * bare CLI-exec fallback — every spawn rides the Bounded SSOT.
     */
    public function testTheImplementationCarriesNoShellExec(): void
    {
        $src = file_get_contents((new \ReflectionClass(ChromaPrintShelled::class))->getFileName());

        $this->assertIsString($src);
        $this->assertStringNotContainsString('shell_exec', $src);
    }
}
