<?php

/**
 * Phlix media server component: SyncPlay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Session\SyncPlay;

/**
 * TimeSync - Network time synchronization for synchronized playback
 *
 * Implements NTP-style time synchronization with latency compensation
 * and drift correction for SyncPlay group watching functionality.
 *
 * ## Time Synchronization Protocol
 *
 * The protocol works as follows:
 * 1. Client sends ping with its local timestamp (client_time, t1)
 * 2. Server responds with pong; its server_time is t2, the server RECEIVE
 *    instant in epoch MILLISECONDS on both carriers (SPEC §4.5 — the §4
 *    seconds exception does NOT cover time_pong)
 * 3. Client calculates round-trip time (RTT) from t1 and its own pong
 *    receive instant (t4): the wire carries NO t3/server_receive_time
 *    field, and SPEC instructs the client to pass t3 = t2 to the sampler
 * 4. Client calculates clock offset: offset = server_time - client_time + latency
 *    NOTE (S-server-auth-26 / finding auth-057): with t3 = t2 this shape
 *    overcounts the true NTP offset by one half-RTT. The standard form
 *    θ = ((t2 − t1) + (t3 − t4)) / 2 requires the pong to stamp BOTH t2
 *    (receive) and t3 (send) — a wire-shape amendment of SPEC §4.5,
 *    which names THIS file as the mirror authority. The math below is
 *    deliberately byte-kept until that amendment ships, because the
 *    out-of-repo `@phlix/syncplay` client port mirrors it. The client
 *    estimation path (processPong() onward) is @internal port reference;
 *    estimation authority for live clients is that tested library
 * 5. Multiple samples are averaged to reduce noise
 *
 * ## Drift Correction
 *
 * Over time, the client's local clock may drift relative to the server.
 * The TimeSync component tracks this drift rate and can apply corrections
 * to predicted playback positions to maintain sync accuracy.
 *
 * ## Stability Detection
 *
 * Time sync is considered "stable" when:
 * - At least OFFSET_SAMPLE_COUNT samples have been collected
 * - The variance of recent offset samples is less than 50 — in SQUARE
 *   milliseconds (a σ of ≈ 7.07 ms), not "50 ms"; the comparison is
 *   honestly documented at isSyncStable() (auth-057 doc currency)
 *
 * @author Phlix Development Team
 *
 * @see SyncPlayManager For how TimeSync is used in group sync
 * @see https://en.wikipedia.org/wiki/Network_Time_Protocol For NTP protocol details
 */
class TimeSync
{
    /** Protocol version for time sync messages */
    private const PROTOCOL_VERSION = 1;

    /** Maximum acceptable round-trip time in milliseconds */
    private const MAX_ACCEPTABLE_RTT = 1000;

    /** Number of samples to average for time offset calculation */
    private const OFFSET_SAMPLE_COUNT = 5;

    /** Drift correction factor (lower = smoother but slower to adapt) */
    private const DRIFT_CORRECTION_FACTOR = 0.1;

    /**
     * Recent offset samples. `timestamp` is a WALL display stamp only;
     * interval arithmetic reads `hrtime_ns` (auth-037 — repo monotonic
     * law: never microtime/time() for intervals).
     *
     * @var array<int, array{offset: int, rtt: int, timestamp: float, hrtime_ns: int}>
     */
    private array $offsetSamples = [];

    /** @var float Unix timestamp of last sync operation */
    private float $lastSyncTimestamp = 0;

    /** @var float Local clock drift rate (1.0 = no drift, >1 = gaining, <1 = losing) */
    private float $localDriftRate = 1.0;

    /** @var \Closure():(int) Epoch-millisecond wall clock (default microtime) */
    private \Closure $wallClockMs;

    /** @var \Closure():(int) Nanosecond monotonic clock (default hrtime) */
    private \Closure $monotonicNs;

    /**
     * Create a new TimeSync instance.
     *
     * Time sync travels the existing SyncPlay WebSocket (:8097) as
     * ping/pong messages — there is no dedicated time-sync socket. The
     * former $host/$port ctor params and getHost()/getPort() accessors
     * were vestigial of the deleted standalone :8098 time-sync worker
     * (removed in 22ce232c) and carried zero production readers; they
     * were retired with this note as the tombstone.
     *
     * S-server-auth-26 adds two clock seams. Wall-clock readings (t2/t4
     * wire stamps, sample display timestamps, synchronized-time
     * prediction) go through $wallClockMs; INTERVAL arithmetic goes
     * through $monotonicNs — nanoseconds since an arbitrary boot origin,
     * whose absolute value is meaningless and only differences are —
     * per the repo-wide monotonic law (finding auth-037). Defaults are
     * the production clocks; tests inject steppable ones.
     *
     * @param (callable(): int)|null $wallClockMs Epoch-millisecond wall clock seam
     * @param (callable(): int)|null $monotonicNs Nanosecond monotonic clock seam
     */
    public function __construct(?callable $wallClockMs = null, ?callable $monotonicNs = null)
    {
        $this->wallClockMs = $wallClockMs !== null
            ? \Closure::fromCallable($wallClockMs)
            : static fn (): int => (int) (microtime(true) * 1000);
        $this->monotonicNs = $monotonicNs !== null
            ? \Closure::fromCallable($monotonicNs)
            : static fn (): int => hrtime(true);
    }

    /**
     * Get the protocol version for time sync messages.
     *
     * @return int Protocol version (currently 1)
     */
    public function getProtocolVersion(): int
    {
        return self::PROTOCOL_VERSION;
    }

    /**
     * Process an incoming ping message and return pong response data.
     *
     * Called by the server when receiving a time sync ping from a client.
     * Records the server receive time to calculate round-trip time later.
     *
     * The returned server_time (t2) doubles as the reference instant for
     * the manager's per-connection clock-offset observation
     * (S-server-auth-26 honest advisory feed, see
     * {@see SyncPlayManager::handleTimePing()}).
     *
     * @param array<string, mixed> $payload The ping payload containing client_time
     * @return array{type: string, client_time: int, server_time: int, protocol_version: int} Pong response
     *
     * @example
     * ```php
     * $pong = $timeSync->processPing(['client_time' => 1700000000000]);
     * // ['type' => 'pong', 'client_time' => 1700000000000, 'server_time' => 1700000000015, 'protocol_version' => 1]
     * ```
     */
    public function processPing(array $payload): array
    {
        $clientTimestamp = self::intFromMixed($payload['client_time'] ?? 0);
        $serverReceiveTime = ($this->wallClockMs)();

        return [
            'type' => 'pong',
            'client_time' => $clientTimestamp,
            'server_time' => $serverReceiveTime,
            'protocol_version' => self::PROTOCOL_VERSION,
        ];
    }

    /**
     * Process a pong response from server and calculate time offset.
     *
     * Called by the client after receiving a pong from the server.
     * Calculates the round-trip time, one-way latency, and clock offset.
     * Results are stored internally and returned for immediate use.
     *
     * @internal Reference port material for the `@phlix/syncplay` client
     *           library — the SERVER never calls this method (its advisory
     *           estimator is fed via {@see recordClockObservation()}).
     *           Disclosure (finding auth-057): the live wire pong carries
     *           NO server_receive_time/t3 field (SPEC §4.5 names t2 as the
     *           only stamp and instructs the client to pass t3 = t2), so a
     *           caller that feeds raw pong payloads with the ??0 fallback
     *           derives an epoch-span rtt and the MAX_ACCEPTABLE_RTT guard
     *           rejects every sample. The math below is the documented
     *           reference kept byte-identical for the port; the standard
     *           NTP θ = ((t2 − t1) + (t3 − t4)) / 2 form (and the pong
     *           t2/t3 stamping pair it needs) is gated on a SPEC §4.5
     *           amendment — see the class header.
     *
     * @param array<string, mixed> $payload The pong payload as the CLIENT assembles it:
     *                                      client_time (t1), server_time (t2), and
     *                                      server_receive_time — absent on the wire;
     *                                      SPEC tells clients to pass t3 = t2
     * @return array{offset: int, latency: int, rtt: int, is_stable: bool} Time sync result
     *
     * @example
     * ```php
     * $result = $timeSync->processPong([
     *     'client_time' => 1700000000000,
     *     'server_time' => 1700000000015,
     *     'server_receive_time' => 1700000000010,
     * ]);
     * ```
     */
    public function processPong(array $payload): array
    {
        $clientSendTime = self::intFromMixed($payload['client_time'] ?? 0);
        $serverTime = self::intFromMixed($payload['server_time'] ?? 0);
        $serverReceiveTime = self::intFromMixed($payload['server_receive_time'] ?? 0);
        $clientReceiveTime = ($this->wallClockMs)();

        // Calculate round-trip time
        $rtt = $clientReceiveTime - $clientSendTime - ($serverReceiveTime - $serverTime);
        $oneWayLatency = $rtt / 2;

        // Calculate time offset (how far client clock is from server clock)
        // offset = server_time - client_time + estimated_latency
        $offset = $serverTime - $clientSendTime + (int)$oneWayLatency;

        // Add sample to collection
        $this->addOffsetSample($offset, $rtt);

        // Update drift rate based on recent samples
        $this->updateDriftRate();

        return [
            'offset' => $this->getTimeOffset(),
            'latency' => $this->getEstimatedLatency(),
            'rtt' => $rtt,
            'is_stable' => $this->isSyncStable(),
        ];
    }

    /**
     * Add an offset sample to the collection.
     *
     * Samples with RTT above MAX_ACCEPTABLE_RTT are discarded as unreliable.
     * The collection is maintained as a rolling buffer of up to 2x sample count.
     *
     * S-server-auth-26 (finding auth-037): every sample additionally carries
     * `hrtime_ns`, the monotonic instant of admission. Drift INTERVALS are
     * measured from it, never from the wall `timestamp` — that stamp stays a
     * display/compat field only (the repo monotonic law forbids wall clocks
     * for interval arithmetic; unlike the wire-stamp sites, this one had no
     * adjudication note until now).
     *
     * @param int $offset Calculated time offset in milliseconds
     * @param int $rtt Measured round-trip time in milliseconds
     * @return void
     */
    private function addOffsetSample(int $offset, int $rtt): void
    {
        // Only use samples with acceptable RTT — on BOTH axes (review minor
        // asphp-1): a NEGATIVE rtt is physically impossible (the payload's
        // timing fields disagree — clock stepped mid-flight, or a broken /
        // hostile pong). Admitting it poisoned the estimator:
        // getEstimatedLatency() happily averaged negative half-rtts toward
        // negative latency, and the offset window it feeds skewed with it.
        if ($rtt < 0 || $rtt > self::MAX_ACCEPTABLE_RTT) {
            return;
        }

        $this->offsetSamples[] = [
            'offset' => $offset,
            'rtt' => $rtt,
            'timestamp' => ($this->wallClockMs)() / 1000,
            'hrtime_ns' => ($this->monotonicNs)(),
        ];

        // Keep only recent samples
        if (count($this->offsetSamples) > self::OFFSET_SAMPLE_COUNT * 2) {
            array_shift($this->offsetSamples);
        }
    }

    /**
     * Calculate and update the local clock drift rate.
     *
     * Uses exponential moving average of recent offset changes to estimate
     * how fast the local clock drifts relative to the server.
     *
     * S-server-auth-26 (finding auth-037): the per-second interval is taken
     * from the monotonic `hrtime_ns` stamps, so an NTP correction or VM
     * resume between samples can no longer teleport the drift interval (a
     * wall-clock step used to divide the offset delta by a fake duration).
     *
     * @return void
     */
    private function updateDriftRate(): void
    {
        if (count($this->offsetSamples) < 2) {
            return;
        }

        $recent = array_slice($this->offsetSamples, -self::OFFSET_SAMPLE_COUNT);

        if (count($recent) < 2) {
            return;
        }

        $first = $recent[0];
        $last = $recent[count($recent) - 1];

        // Monotonic elapsed seconds — never the wall 'timestamp'
        // (AGENTS.md monotonic-time law; auth-037).
        $timeDelta = ($last['hrtime_ns'] - $first['hrtime_ns']) / 1_000_000_000;
        if ($timeDelta <= 0) {
            return;
        }

        $offsetDelta = $last['offset'] - $first['offset'];
        // Drift rate: how much does offset change per second
        $driftRate = $offsetDelta / $timeDelta;

        // Smooth the drift rate with EMA
        $this->localDriftRate = 1.0 + (self::DRIFT_CORRECTION_FACTOR * $driftRate / 1000);
    }

    /**
     * Feed the estimator one honestly-measured server-side clock observation.
     *
     * S-server-auth-26 (finding auth-022): the SyncPlay advisory must answer
     * from REAL state instead of a process-wide estimator nobody ever fed.
     * The only clock quantity the server can measure from a `time_ping`
     * WITHOUT inventing wire fields is the apparent offset between the
     * client's own supplied stamp and the server receive instant:
     *   apparentOffsetMs = t2 (server_time of the pong) - client_time (t1)
     * — i.e. the client-supplied measurement echoed honestly. It rides the
     * same rolling window as client-side samples with rtt = 0: the network
     * path is NOT server-measurable, so latency stays an honest zero
     * (see getEstimatedLatency()).
     *
     * @param int $apparentOffsetMs Server clock minus client clock at ping arrival, milliseconds
     * @return void
     */
    public function recordClockObservation(int $apparentOffsetMs): void
    {
        $this->addOffsetSample($apparentOffsetMs, 0);
        $this->updateDriftRate();
    }

    /**
     * Get the current estimated time offset from server.
     *
     * Returns a weighted average of recent offset samples, with lower RTT
     * samples given higher weight for better accuracy.
     *
     * @return int Estimated offset in milliseconds (add to local time to get server time)
     */
    public function getTimeOffset(): int
    {
        if (empty($this->offsetSamples)) {
            return 0;
        }

        // Return weighted average of recent samples (favor lower RTT)
        $weightedSum = 0;
        $weightSum = 0;

        $recent = array_slice($this->offsetSamples, -self::OFFSET_SAMPLE_COUNT);

        foreach ($recent as $sample) {
            $weight = 1 / max(1, $sample['rtt']);
            $weightedSum += $sample['offset'] * $weight;
            $weightSum += $weight;
        }

        return (int)($weightedSum / max(1, $weightSum));
    }

    /**
     * Get the estimated one-way latency to server.
     *
     * Honest-zero contract (S-server-auth-26): observations admitted via
     * {@see recordClockObservation()} carry rtt = 0 because the SERVER
     * cannot measure the client's network path; an advisory estimator fed
     * only server-side observations therefore correctly reports 0 — that
     * zero is a truth, not a placeholder.
     *
     * @return int Estimated latency in milliseconds
     */
    public function getEstimatedLatency(): int
    {
        if (empty($this->offsetSamples)) {
            return 0;
        }

        $recent = array_slice($this->offsetSamples, -self::OFFSET_SAMPLE_COUNT);

        $totalLatency = 0;
        $count = 0;

        foreach ($recent as $sample) {
            $totalLatency += $sample['rtt'] / 2;
            $count++;
        }

        return (int)($totalLatency / max(1, $count));
    }

    /**
     * Check if time synchronization is stable.
     *
     * Time sync is considered stable when at least OFFSET_SAMPLE_COUNT
     * samples have been collected and the variance of recent offsets is
     * less than 50 (auth-057 currency: the comparison is over squared
     * milliseconds, so the threshold is ≈ 7.07 ms σ — NOT 50 ms; the
     * math is the ported reference and stays as documented-by-SPEC).
     *
     * @return bool True if synchronization is stable
     */
    public function isSyncStable(): bool
    {
        if (count($this->offsetSamples) < self::OFFSET_SAMPLE_COUNT) {
            return false;
        }

        $recent = array_slice($this->offsetSamples, -self::OFFSET_SAMPLE_COUNT);

        $offsets = array_column($recent, 'offset');
        $mean = array_sum($offsets) / count($offsets);

        $varianceSum = 0;
        foreach ($offsets as $offset) {
            $diff = $offset - $mean;
            $varianceSum += $diff * $diff;
        }
        $variance = $varianceSum / count($offsets);

        // Consider stable if variance is less than 50 SQUARE milliseconds
        // (≈ 7.07 ms σ) — see the method docblock (auth-057 unit honesty).
        return $variance < 50;
    }

    /**
     * Get the local clock drift rate.
     *
     * A drift rate of 1.0 means no drift. Values greater than 1.0 indicate
     * the local clock is gaining time relative to the server. Values less than
     * 1.0 indicate the local clock is losing time.
     *
     * @return float Drift rate multiplier
     */
    public function getDriftRate(): float
    {
        return $this->localDriftRate;
    }

    /**
     * Get estimated synchronized time (local time adjusted by offset).
     *
     * @return int Synchronized timestamp in milliseconds
     */
    public function getSynchronizedTime(): int
    {
        $localTime = ($this->wallClockMs)();
        return $localTime + $this->getTimeOffset();
    }

    /**
     * Convert a local timestamp to synchronized timestamp.
     *
     * @param int $localTimestamp Local timestamp in milliseconds
     * @return int Synchronized timestamp in milliseconds
     */
    public function localToSynchronized(int $localTimestamp): int
    {
        return $localTimestamp + $this->getTimeOffset();
    }

    /**
     * Convert a synchronized timestamp to local time.
     *
     * @param int $synchronizedTimestamp Synchronized timestamp in milliseconds
     * @return int Local timestamp in milliseconds
     */
    public function synchronizedToLocal(int $synchronizedTimestamp): int
    {
        return $synchronizedTimestamp - $this->getTimeOffset();
    }

    /**
     * Apply drift correction to a predicted playback position.
     *
     * Adjusts a target time based on measured drift rate to improve
     * prediction accuracy over longer playback sessions.
     *
     * @param int $targetTime The target synchronized time in milliseconds
     * @param int $currentTime The current local time in milliseconds
     * @return int Corrected target time accounting for drift
     */
    public function applyDriftCorrection(int $targetTime, int $currentTime): int
    {
        $timeDelta = $targetTime - $currentTime;
        return (int)($targetTime + ($timeDelta * (1 - $this->localDriftRate)));
    }

    /**
     * Calculate the expected playback position with time sync.
     *
     * Adjusts a local playback position based on current time synchronization
     * state to account for clock drift since playback started.
     *
     * @internal Reference port material for the `@phlix/syncplay` client
     *           library; zero server-side callers (verified src-wide,
     *           S-server-auth-26). Disclosure (finding auth-057): the
     *           "driftAdjustment" term is dominated by the CLOCK-OFFSET
     *           difference (synchronized − local), not the drift
     *           multiplier, so this method adds clock skew into a media
     *           POSITION — a skew-vs-drift conflation. The math is kept
     *           byte-identical because SPEC names this file as the mirror
     *           authority the out-of-repo port mirrors; estimation
     *           authority for live clients is that tested library.
     *
     * @param int $playbackPosition Local playback position in milliseconds
     * @param int $mediaDuration Total media duration in milliseconds
     * @return int Adjusted position accounting for sync, clamped to valid range
     */
    public function adjustPlaybackPosition(int $playbackPosition, int $mediaDuration): int
    {
        $synchronizedTime = $this->getSynchronizedTime();
        $driftAdjustment = (int)(($synchronizedTime - time() * 1000) * $this->localDriftRate);

        $adjustedPosition = $playbackPosition + $driftAdjustment;

        // Clamp to valid range
        return max(0, min($adjustedPosition, $mediaDuration));
    }

    /**
     * Reset time sync state to initial values.
     *
     * Clears all offset samples, resets drift rate, and clears last sync timestamp.
     * Use this when rejoining a group or after a significant network change.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->offsetSamples = [];
        $this->localDriftRate = 1.0;
        $this->lastSyncTimestamp = 0;
    }

    /**
     * Get time sync status information.
     *
     * @return array{offset: int, latency: int, drift_rate: float, is_stable: bool, sample_count: int, last_sync: float}
     * Status info
     */
    public function getStatus(): array
    {
        return [
            'offset' => $this->getTimeOffset(),
            'latency' => $this->getEstimatedLatency(),
            'drift_rate' => $this->localDriftRate,
            'is_stable' => $this->isSyncStable(),
            'sample_count' => count($this->offsetSamples),
            'last_sync' => $this->lastSyncTimestamp,
        ];
    }

    /**
     * Serialize time sync state for persistence.
     *
     * @return array<string, mixed> Serialized state
     *
     * @see unserialize() For restoring serialized state
     */
    public function serialize(): array
    {
        return [
            'offset_samples' => $this->offsetSamples,
            'drift_rate' => $this->localDriftRate,
            'last_sync' => $this->lastSyncTimestamp,
        ];
    }

    /**
     * Restore time sync state from serialized data.
     *
     * @param array<string, mixed> $data Previously serialized state
     * @return void
     *
     * @see serialize() For creating serializable state
     */
    public function unserialize(array $data): void
    {
        $rawSamples = $data['offset_samples'] ?? [];
        $samples = [];
        if (is_array($rawSamples)) {
            foreach ($rawSamples as $sample) {
                if (
                    is_array($sample)
                    && isset($sample['offset'], $sample['rtt'], $sample['timestamp'], $sample['hrtime_ns'])
                    && is_int($sample['offset'])
                    && is_int($sample['rtt'])
                    && (is_float($sample['timestamp']) || is_int($sample['timestamp']))
                    && is_int($sample['hrtime_ns'])
                ) {
                    $samples[] = [
                        'offset' => $sample['offset'],
                        'rtt' => $sample['rtt'],
                        'timestamp' => (float) $sample['timestamp'],
                        'hrtime_ns' => $sample['hrtime_ns'],
                    ];
                }
            }
        }
        $this->offsetSamples = $samples;

        $driftRate = $data['drift_rate'] ?? 1.0;
        $this->localDriftRate = is_float($driftRate) || is_int($driftRate) ? (float) $driftRate : 1.0;

        $lastSync = $data['last_sync'] ?? 0;
        $this->lastSyncTimestamp = is_float($lastSync) || is_int($lastSync) ? (float) $lastSync : 0.0;
    }

    /**
     * Coerce a mixed value into an int. Numeric strings/floats are accepted;
     * anything else becomes 0.
     *
     * @param mixed $value Untyped value, typically pulled from a WebSocket payload.
     */
    private static function intFromMixed(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        return 0;
    }
}
