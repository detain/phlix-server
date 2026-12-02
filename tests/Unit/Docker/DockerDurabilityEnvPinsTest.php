<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Docker;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SH-024 enforcement pins — the durability posture must be asserted IN THE
 * SHIPPED DEPLOYMENT ARTIFACTS, not only in the config-level readers.
 *
 * Provenance (w17L3 DD adversarial review 2026-11-09, PATCH-FIRST Major):
 * the cure itself (docker ENV `PHLIX_LOG_STDOUT=1` + `PHLIX_ENV=production`
 * in all three runtime Dockerfiles, the durable `PHLIX_JOB_QUEUE_ROOT=`
 * `/var/phlix/data/jobs` in all three compose examples, the helm ConfigMap
 * `PHLIX_LOG_STDOUT: "1"` default, and the server-only compose healthcheck
 * re-stating `start_period: 90s`) shipped with ZERO enforcement: a revert-all
 * of every leg in a clean clone measured exactly ONE red, and that red was a
 * venue artifact of the clone living under /tmp (JobQueuePathsTest's
 * never-/tmp premise). The config-level tests (LogEnvironmentKnobsTest,
 * JobQueuePathsTest, DatabaseConfigCredentialGuardTest) all assert behavior
 * WHEN the var is set — none asserts that the artifacts SET it — and
 * scripts/docker-boot-smoke.sh's EXPECTED_CHECKS never greps any of these
 * names. A future commit deleting every SH-024 line therefore passed all
 * unit tests and all CI boot gates with zero signal: the estate's named
 * vacuous-leg class, enforcement-less fix on a MAJOR card.
 *
 * These pins close that hole in the repo's established file-content idiom
 * (sibling: PublicFrontControllerRemovalGuardTest). Each leg is scanned on
 * DIRECTIVE lines only — comment prose quoting the same literal must never
 * satisfy a pin, so every read carries the positive-control non-empty check
 * and the whole suite carries the synthetic comment-only control below.
 *
 * Pure unit test: reads repository files, touches no DB, no network, no
 * process. Deleting (or commenting out) any pinned leg reddens exactly its
 * own test method; the 14 legs were each reverted individually in a /tmp
 * clone and convicted exactly one failure apiece (register
 * FIX-server-w17L3-round2.md pin matrix). S-server-once-28 extended the set
 * with the durable segment-cache and root-queue legs (compose x4, root
 * queue-root, chart env x2) — each likewise revert-proven to convict exactly
 * its own case.
 *
 * @since 1.4.0
 */
final class DockerDurabilityEnvPinsTest extends TestCase
{
    /** Merge-ritual survival token for SH-024 enforcement; a structural pin that this guard exists. */
    public const string SURVIVAL_TOKEN = 'SH024DURENVPIPINSQ8V4';

    /** @return array<string, array{0: string}> */
    public static function runtimeDockerfiles(): array
    {
        return [
            'Dockerfile' => ['docker/Dockerfile'],
            'Dockerfile.intel' => ['docker/Dockerfile.intel'],
            'Dockerfile.nvidia' => ['docker/Dockerfile.nvidia'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function composeExamples(): array
    {
        return [
            'server-only' => ['docker/examples/server-only/docker-compose.yml'],
            'server-hub' => ['docker/examples/server-hub/docker-compose.yml'],
            'full-stack' => ['docker/examples/full-stack/docker-compose.yml'],
        ];
    }

    public function testTheSurvivalTokenIsCarriedByTheSuite(): void
    {
        self::assertStringContainsString(
            self::SURVIVAL_TOKEN,
            (string) file_get_contents(__FILE__),
            'the SH-024 enforcement guard must survive merges with its token intact'
        );
    }

    /**
     * @param string $file repo-relative artifact path
     */
    #[DataProvider('runtimeDockerfiles')]
    public function testEveryRuntimeDockerfileArmsTheStdoutLogSink(string $file): void
    {
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^ENV\s+PHLIX_LOG_STDOUT=1(\s|$)/'),
            "$file must set ENV PHLIX_LOG_STDOUT=1 on an active ENV line: without it the "
            . "container's Monolog stdout sink (config/logger.php, LogChannels::LOG_STDOUT_ENV) "
            . "stays off and application records never reach `docker logs` — the exact SH-024 "
            . "defect (supervisord-captured stdout only; .logs/ file handlers die with the image layer). "
            . 'Comments quoting the literal do not count; revert-proof in the w17L3-round2 register.'
        );
    }

    /**
     * @param string $file repo-relative artifact path
     */
    #[DataProvider('runtimeDockerfiles')]
    public function testEveryRuntimeDockerfileArmsTheProductionCredentialGuard(string $file): void
    {
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^ENV\s+PHLIX_ENV=production(\s|$)/'),
            "$file must set ENV PHLIX_ENV=production on an active ENV line: without it the "
            . 'config/database.php DB-credential guard is inert in every container while the '
            . 'shipped systemd unit arms it — the warn-only suppression posture this lane '
            . 'disclosed, closed deliberately, and now pinned.'
        );
    }

    public function testTheHelmConfigMapCarriesTheStdoutSinkDefault(): void
    {
        $file = 'k8s/helm/phlix/templates/configmap.yaml';
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^PHLIX_LOG_STDOUT:\s*"1"(\s|$)/'),
            "$file must carry the PHLIX_LOG_STDOUT: \"1\" key: pod logs are equally ephemeral, "
            . 'and the chart mirrors the runtime Dockerfiles\' default since SH-024. A dropped key '
            . 'silently returns kubectl logs to supervisord-only.'
        );
    }

    /**
     * @param string $file repo-relative artifact path
     */
    #[DataProvider('composeExamples')]
    public function testEveryComposeExampleCarriesTheStdoutSinkEntry(string $file): void
    {
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^- PHLIX_LOG_STDOUT=1(\s|$)/'),
            "$file must set PHLIX_LOG_STDOUT=1 explicitly in the server service's env list: the "
            . 'image default alone is not enough for an example that documents operator posture, '
            . 'and an operator -e PHLIX_LOG_STDOUT=0 escape hatch stays possible either way. '
            . 'SH-024 leg pinned per DD review.'
        );
    }

    /**
     * @param string $file repo-relative artifact path
     */
    #[DataProvider('composeExamples')]
    public function testEveryComposeExampleCarriesTheDurableJobQueueRoot(string $file): void
    {
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^- PHLIX_JOB_QUEUE_ROOT=\/var\/phlix\/data\/jobs(\s|$)/'),
            "$file must set PHLIX_JOB_QUEUE_ROOT=/var/phlix/data/jobs on the server service: "
            . 'unresolved, JobQueuePaths lands the five file-backed queues under the repo tree '
            . '(var/jobs), which the bind mounts do NOT carry — queues would then die with the '
            . 'container on the very examples that advertise durability.'
        );
    }

    /**
     * S-server-once-28 legs — the chart/compose half of the segment-cache story.
     * The SH-024 batch armed job queues on the examples but never PHLIX_SEGMENT_DIR
     * anywhere, and the chart carried neither: the cache landed in the container's
     * temp dir (the docker/k8s analogue of the systemd PrivateTmp wipe the unit
     * documents — cold first-plays re-pay 3–6.6 s of inline transcoding, and in k8s
     * an uncapped cache additionally pressures ephemeral storage toward eviction).
     * These legs pin the posture in ALL FOUR shipped compose artifacts and in the
     * chart deployment env, closing the enforcement-less-leg class this file exists
     * to kill.
     *
     * @return array<string, array{0: string}>
     */
    public static function serverComposeArtifacts(): array
    {
        return [
            'root-compose' => ['docker-compose.yml'],
            'server-only' => ['docker/examples/server-only/docker-compose.yml'],
            'server-hub' => ['docker/examples/server-hub/docker-compose.yml'],
            'full-stack' => ['docker/examples/full-stack/docker-compose.yml'],
        ];
    }

    /**
     * @param string $file repo-relative artifact path
     */
    #[DataProvider('serverComposeArtifacts')]
    public function testEveryServerComposeCarriesTheDurableSegmentCacheDir(string $file): void
    {
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^- PHLIX_SEGMENT_DIR=\/var\/phlix\/data\/hls(\s|$)/'),
            "$file must set PHLIX_SEGMENT_DIR=/var/phlix/data/hls on the server service: the "
            . 'unset default is sys_get_temp_dir()/phlix_hls — inside the container layer, which '
            . 'dies at recreate — while phlix_data:/var/phlix/data is the explicit volume that '
            . 'makes the cache durable. The systemd unit documents the PrivateTmp variant of '
            . 'this exact lesson; a container without this line re-pays it on every deploy.'
        );
    }

    public function testRootComposeCarriesTheDurableJobQueueRoot(): void
    {
        $file = 'docker-compose.yml';
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^- PHLIX_JOB_QUEUE_ROOT=\/var\/phlix\/data\/jobs(\s|$)/'),
            "$file must set PHLIX_JOB_QUEUE_ROOT=/var/phlix/data/jobs: the root compose mounts "
            . 'phlix_data:/var/phlix/data but shipped without the queue root, so its five '
            . 'file-backed queues died with the container — the SH-024 defect on the entrypoint '
            . 'most users copy first (S-server-once-28).'
        );
    }

    public function testTheHelmDeploymentCarriesTheDurableSegmentCacheDir(): void
    {
        $file = 'k8s/helm/phlix/templates/deployment.yaml';
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^- name: PHLIX_SEGMENT_DIR(\s|$)/'),
            "$file must name PHLIX_SEGMENT_DIR in the server container env: pods mount the data "
            . 'PVC at /var/phlix/data unconditionally, so omitting the env line parks the HLS '
            . 'segment cache in the ephemeral container layer (wiped at every recreate; k8s also '
            . 'counts it against ephemeral-storage pressure toward eviction).'
        );
    }

    public function testTheHelmDeploymentCarriesTheDurableJobQueueRoot(): void
    {
        $file = 'k8s/helm/phlix/templates/deployment.yaml';
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^- name: PHLIX_JOB_QUEUE_ROOT(\s|$)/'),
            "$file must name PHLIX_JOB_QUEUE_ROOT in the server container env: without it the "
            . 'five file-backed job queues land in the image var/jobs — deleted on pod recreate, '
            . 'losing in-flight marker/media-asset/collection/metadata-write/similarity jobs.'
        );
    }

    public function testTheServerOnlyComposeRestatesTheHealthStartPeriod(): void
    {
        $file = 'docker/examples/server-only/docker-compose.yml';
        $lines = self::directiveLines($file);

        self::assertTrue(
            self::anyMatches($lines, '/^start_period:\s*90s(\s|$)/'),
            "$file's server healthcheck block must restate start_period: 90s: a compose "
            . '`healthcheck:` block REPLACES the image HEALTHCHECK wholesale, so without this '
            . 'line a first boot that migrates past the interval would be flapped to unhealthy '
            . '(the Dockerfile pins --start-period=90s; compose silently dropped it before SH-024).'
        );
    }

    /**
     * Positive control against the vacuity this whole file exists to kill:
     * comment prose quoting the literals must NOT satisfy the scanner.
     *
     * The shipped Dockerfile comments genuinely contain `PHLIX_LOG_STDOUT=1`
     * in rationale prose — a naive assertStringContainsString over raw bytes
     * would stay green with every ENV line deleted. This test drives the same
     * scan over a comment-only fixture and requires zero directive hits.
     */
    public function testTheDirectiveScanIgnoresCommentProse(): void
    {
        $content = implode("\n", [
            '# rationale prose quoting ENV PHLIX_LOG_STDOUT=1 and PHLIX_ENV=production',
            '  # - PHLIX_LOG_STDOUT=1 and - PHLIX_JOB_QUEUE_ROOT=/var/phlix/data/jobs',
            '# PHLIX_LOG_STDOUT: "1"',
            '# start_period: 90s',
            '  # - PHLIX_SEGMENT_DIR=/var/phlix/data/hls quoting the compose leg',
            '  # - name: PHLIX_SEGMENT_DIR and - name: PHLIX_JOB_QUEUE_ROOT quoting the chart legs',
        ]);

        foreach (self::allPinPatterns() as $name => $pattern) {
            self::assertFalse(
                self::anyMatches(self::scan($content), $pattern),
                "the '$name' pattern must not be satisfied by comment prose — that is the "
                . 'exact false-green the raw-bytes grep class shipped with; if this reddens, '
                . 'the scan no longer strips comments and every pin in this file is theater.'
            );
        }
    }

    /**
     * Every pattern this file enforces, keyed for the comment-prose control.
     *
     * @return array<string, string>
     */
    private static function allPinPatterns(): array
    {
        return [
            'dockerfile-stdout' => '/^ENV\s+PHLIX_LOG_STDOUT=1(\s|$)/',
            'dockerfile-prod-env' => '/^ENV\s+PHLIX_ENV=production(\s|$)/',
            'helm-stdout' => '/^PHLIX_LOG_STDOUT:\s*"1"(\s|$)/',
            'compose-stdout' => '/^- PHLIX_LOG_STDOUT=1(\s|$)/',
            'compose-queue-root' => '/^- PHLIX_JOB_QUEUE_ROOT=\/var\/phlix\/data\/jobs(\s|$)/',
            'compose-start-period' => '/^start_period:\s*90s(\s|$)/',
            'compose-segment-dir' => '/^- PHLIX_SEGMENT_DIR=\/var\/phlix\/data\/hls(\s|$)/',
            'helm-segment-dir' => '/^- name: PHLIX_SEGMENT_DIR(\s|$)/',
            'helm-queue-root' => '/^- name: PHLIX_JOB_QUEUE_ROOT(\s|$)/',
        ];
    }

    /**
     * Active (non-comment) lines of a repo artifact, with a fail-loud read
     * guard and the S171 positive control: a wholly-commented or empty file
     * must never pass a pin vacuously.
     *
     * @return list<string>
     */
    private static function directiveLines(string $relative): array
    {
        $raw = @file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertNotFalse(
            $raw,
            "cannot read $relative — the SH-024 pins must not pass vacuously"
        );

        $lines = self::scan((string) $raw);
        self::assertNotSame([], $lines, "$relative holds no active lines at all");

        return $lines;
    }

    /**
     * @return list<string>
     */
    private static function scan(string $contents): array
    {
        $kept = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (!str_starts_with(ltrim($line), '#')) {
                $kept[] = rtrim(ltrim($line));
            }
        }

        return $kept;
    }

    /**
     * @param list<string> $lines
     */
    private static function anyMatches(array $lines, string $pattern): bool
    {
        foreach ($lines as $line) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
    }
}
