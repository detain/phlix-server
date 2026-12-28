<?php

/**
 * S266 guard support — probe bootstrap for the static-residue child process.
 *
 * Used ONLY as `--bootstrap` of a child `vendor/bin/phpunit` run spawned by
 * tests/Unit/Support/WorkermanStaticStateLeakGuardTest.php. It loads the
 * normal tests/bootstrap.php, then registers a shutdown hook that writes the
 * end-of-process state of the two Workerman statics the S266 skip-determinism
 * fix hinges on — `Workerman\Worker::$workers` and `Workerman\Timer::$event`
 * (protected statics, read via reflection — the idiom the retired S266 relay
 * fixture used, and the one this probe itself carries) — as JSON to the file named by
 * PHLIX_S266_STATIC_DUMP. `Timer::$tasks` and `Timer::$status` counts are
 * implementation details of this vendor version and ride along as DIAGNOSTICS
 * ONLY; the guard asserts neither. Without the env var set this file is a
 * plain bootstrap with no hook — inert for every other consumer.
 *
 * Side effects only; declares no symbols (PSR-1).
 */

declare(strict_types=1);

require __DIR__ . '/../../bootstrap.php';

$probeDumpPath = getenv('PHLIX_S266_STATIC_DUMP');

if (is_string($probeDumpPath) && $probeDumpPath !== '') {
    register_shutdown_function(static function () use ($probeDumpPath): void {
        // Cancel any pcntl_alarm still pending when the child's work is done.
        // The four ex-leaker classes touch Workerman timer paths, and the
        // kernel alarm one of them armed can fire DURING PHP shutdown — after
        // the no-op SIGALRM swallow from tests/bootstrap.php has been reset
        // to SIG_DFL by the engine, so the default disposition kills the
        // child with SIGALRM (exit 142) and the guard reads a healthy run as
        // a residue failure (measured 2026-12-28, PHP 8.4.29 full-suite leg:
        // probe child printed its `OK, but there were issues!` summary and
        // THEN died on `Alarm clock`; 8.5.14/8.3.38 timing did not reproduce,
        // but the pending alarm is real on every leg — only the shutdown
        // window differs). The dump below is all that remains of the child's
        // contract; a stray timer tick cannot inform it.
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }

        $workersProperty = new ReflectionProperty(Workerman\Worker::class, 'workers');
        $eventProperty = new ReflectionProperty(Workerman\Timer::class, 'event');
        $workersValue = $workersProperty->getValue();
        $eventValue = $eventProperty->getValue();

        $dump = [
            'workers' => is_countable($workersValue) ? count($workersValue) : -1,
            'timerEventNull' => $eventValue === null,
            'timerEventClass' => is_object($eventValue) ? get_class($eventValue) : null,
            'timerTasks' => null,
            'timerStatus' => null,
        ];

        foreach (['tasks' => 'timerTasks', 'status' => 'timerStatus'] as $prop => $key) {
            if ((new ReflectionClass(Workerman\Timer::class))->hasProperty($prop)) {
                $value = (new ReflectionProperty(Workerman\Timer::class, $prop))->getValue();
                $dump[$key] = is_countable($value) ? count($value) : -1;
            }
        }

        file_put_contents($probeDumpPath, json_encode($dump, JSON_PRETTY_PRINT));
    });
}
