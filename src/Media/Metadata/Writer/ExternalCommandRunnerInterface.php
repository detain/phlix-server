<?php

/**
 * Phlix media server component: Metadata.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata\Writer;

/**
 * Minimal seam for running an external binary (ffmpeg) from
 * {@see EmbeddedMetadataWriter} (S89).
 *
 * Why a seam at all: the writer's load-bearing promise is atomic-rename
 * discipline — a remux interrupted at ANY point (power loss, OOM kill, codec
 * refusal mid-write) must leave the ORIGINAL media file byte-identical. That
 * property lives in this class's caller, not in ffmpeg, and the only honest way
 * to test every interruption exit path (including the SIGKILL-shaped one the
 * real binary cannot be reliably timed to produce) is to inject the process
 * runner and drive it through each outcome. The production implementation is a
 * blocking `exec()` wrapper — legitimate here because {@see MetadataWriteWorker}
 * documents that writers run blocking filesystem I/O of unknown cost in their
 * own managed fork (S87 AC 2), never on the scan path or an HTTP worker.
 *
 * Command-line assembly (binary path, input, output, every metadata value) is
 * the CALLER's job — it must escape everything with escapeshellarg() before
 * handing a line over. This interface never takes structured arguments and
 * rebuilds a shell line: what the caller quotes is exactly what runs.
 *
 * @since S89
 */
interface ExternalCommandRunnerInterface
{
    /**
     * Run one fully built, shell-escaped command line to completion.
     *
     * @param string      $commandLine    Complete command line (already escaped by the caller).
     * @param float|null  $timeoutSeconds Per-command wall deadline. Null (or <= 0)
     *      means NO deadline — the run blocks until the child exits on its own,
     *      the pre-metadata-012 behavior and the interface default, so every
     *      existing caller is unaffected. A positive value is enforced at whole-
     *      second granularity (rounded up): at the deadline the production runner
     *      SIGTERMs the child's process group, waits a grace window, then
     *      SIGKILLs the survivors, so a hung binary — and anything it backgrounded
     *      — cannot wedge the caller.
     *
     * @return array{exitCode: int, stdout: string, stderr: string, exitClass?: string}
     *         `exitCode` is the process exit status. Two kill shapes exist and
     *         the caller must treat BOTH as failure: real shells report
     *         signal-death as `128 + signum` (what {@see ExecExternalCommandRunner}
     *         surfaces — measured), while an injected runner may report the
     *         negative `-signum` shape directly; {@see EmbeddedMetadataWriter}
     *         fails on any non-zero value, whichever shape carries it.
     *         `stdout`/`stderr` are whatever the process emitted.
     *         `exitClass` is an optional, additive label — `ok`, `failed`,
     *         `signaled` or `timedout` — for callers that want to distinguish a
     *         deadline kill from an ordinary refusal; consumers must treat its
     *         absence as unknown (injected doubles need not emit it).
     */
    public function run(string $commandLine, ?float $timeoutSeconds = null): array;
}
