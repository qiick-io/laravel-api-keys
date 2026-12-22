<?php

declare(strict_types=1);

/**
 * Real-store proof of CacheAttemptLimiterService across processes, on Redis, Memcached
 * and Laravel's database cache store (sqlite, mysql, mariadb, pgsql).
 *
 * Runs only in the CI databases smoke job (API_KEYS_LIMITER_STORE=<store>)
 * or locally against a reachable server; every worker is a separate PHP
 * process started at the same instant, like parallel PHP-FPM workers.
 */
function limiterStoreUnderTest(): ?string
{
    $store = getenv('API_KEYS_LIMITER_STORE');

    // "both" is the in-process mutation job; the races run once per store in the smoke matrix.
    return in_array($store, ['redis', 'memcached', 'sqlite', 'mysql', 'mariadb', 'pgsql'], true) ? $store : null;
}

/**
 * Starts every operation in its own process at the same instant and returns
 * each process's output.
 *
 * @param  list<array{0: string, 1: string}>  $operations  [operation, ip-or-key]
 * @return list<string>
 */
function raceLimiterWorkers(array $operations, int $maxAttempts, int $previousDeadline = 0): array
{
    // Enough lead for every process to boot before the common start instant.
    $startAt = sprintf('%.6F', max($previousDeadline + 0.1, microtime(true) + 0.5 + 0.05 * count($operations)));
    $processes = [];

    foreach ($operations as [$operation, $target]) {
        $command = [PHP_BINARY, __DIR__.'/../Support/attempt-limiter-worker.php', (string) limiterStoreUnderTest(), $operation, $target, (string) $maxAttempts, $startAt];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start an attempt limiter test worker.');
        }

        $processes[] = [$process, $pipes];
    }

    $outputs = [];

    foreach ($processes as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);

        expect($errors)->toBe('');
        $outputs[] = trim((string) $output);
    }

    return $outputs;
}

function limiterWorker(string $operation, string $target): string
{
    return raceLimiterWorkers([[$operation, $target]], 0)[0];
}

beforeEach(function (): void {
    if (limiterStoreUnderTest() === null) {
        $this->markTestSkipped('Set API_KEYS_LIMITER_STORE=redis|memcached|sqlite|mysql|mariadb|pgsql to race a real store.');
    }

    if (! in_array(limiterStoreUnderTest(), ['redis', 'memcached'], true)) {
        limiterWorker('setup', 'cache');
    }

    limiterWorker('forget', 'api-keys:v1:failures:v4:203.0.113.10');
    limiterWorker('forget', 'race:key');
    limiterWorker('forget', 'api-keys:v1:key:race-quota');
    limiterWorker('forget', 'api-keys:v1:key:race-quota:day');
});

/**
 * How many of the racing operations were admitted.
 *
 * @param  list<array{0: string, 1: string}>  $operations
 */
function admittedRacers(array $operations, int $maxAttempts): int
{
    return array_sum(array_map(intval(...), raceLimiterWorkers($operations, $maxAttempts)));
}

/*
 * Laravel's RateLimiter resets a counter with put() when a window opens: the
 * worker whose increment returned 1 without having created the key writes 1
 * back. On a loaded machine that put() can land after the rest of the burst has
 * counted, so the reset can erase most of the window's count, but it happens at
 * most once per window (accepted in docs/security.md). Every worker of a burst
 * has exited before the next burst starts, so after a second burst in the same
 * window the reset is over. The bounds below hold whatever the timing: the two
 * bursts together admit at least the limit and less than twice the limit, and
 * the next attempt is refused.
 */
it('admits less than twice the limit per window when guesses from one IP race', function (): void {
    $admitted = admittedRacers(array_fill(0, 50, ['guess', '203.0.113.10']), 10)
        + admittedRacers(array_fill(0, 50, ['guess', '203.0.113.10']), 10);

    expect($admitted)->toBeGreaterThanOrEqual(10)->toBeLessThan(20)
        ->and(raceLimiterWorkers([['guess', '203.0.113.10']], 10)[0])->toBe('0')
        ->and((int) limiterWorker('count', 'api-keys:v1:failures:v4:203.0.113.10'))->toBeGreaterThanOrEqual(10);
});

it('caps visible guesses when valid requests from the same IP race them', function (): void {
    $operations = [];

    foreach (range(1, 60) as $index) {
        $operations[] = ['request', '203.0.113.10'];
        $operations[] = ['guess', '203.0.113.10'];
    }

    // Keep every worker in the test while staying within the PostgreSQL
    // connection limit. The bursts use the same live failure window.
    $outcomes = [];

    foreach (array_chunk($operations, 60) as $batch) {
        array_push($outcomes, ...raceLimiterWorkers($batch, 10));
    }

    $admittedGuesses = 0;

    foreach ($operations as $index => [$operation]) {
        if ($operation === 'guess') {
            $admittedGuesses += (int) $outcomes[$index];
        }
    }

    $admittedGuesses += admittedRacers(array_fill(0, 50, ['guess', '203.0.113.10']), 10);

    expect($admittedGuesses)->toBeGreaterThanOrEqual(10)->toBeLessThan(20)
        ->and(raceLimiterWorkers([['guess', '203.0.113.10']], 10)[0])->toBe('0')
        ->and((int) limiterWorker('count', 'api-keys:v1:failures:v4:203.0.113.10'))->toBeGreaterThanOrEqual(10);
});

it('admits every valid request from one IP however many are verified at once', function (): void {
    $outcomes = raceLimiterWorkers(array_fill(0, 30, ['slow-request', '203.0.113.10']), 20);

    expect(array_sum(array_map(intval(...), $outcomes)))->toBe(30);
});

it('admits less than twice the limit per window on a per-key bucket', function (): void {
    $admitted = admittedRacers(array_fill(0, 50, ['hit', 'race:key']), 10)
        + admittedRacers(array_fill(0, 50, ['hit', 'race:key']), 10);

    expect($admitted)->toBeGreaterThanOrEqual(10)->toBeLessThan(20)
        ->and(raceLimiterWorkers([['hit', 'race:key']], 10)[0])->toBe('0')
        ->and((int) limiterWorker('count', 'race:key'))->toBeGreaterThanOrEqual(10);
});

it('enforces a shared quota across successive parallel request batches', function (): void {
    $limit = 5;
    $outcomes = [];

    foreach (range(1, 4) as $batch) {
        array_push($outcomes, ...raceLimiterWorkers(array_fill(0, 20, ['quota', 'race-quota']), $limit));
    }

    $admitted = array_filter($outcomes, fn (string $outcome): bool => $outcome === '200');
    $refused = array_diff($outcomes, $admitted);

    expect($admitted)->toHaveCount($limit)
        ->and($refused)->toHaveCount(count($outcomes) - $limit)
        ->and(limiterWorker('count', 'api-keys:v1:key:race-quota:day'))->toBe((string) $limit)
        ->and(limiterWorker('count', 'api-keys:v1:key:race-quota'))->toBe((string) $limit);

    foreach ($refused as $response) {
        expect($response)->toMatch('/^429:[0-9]+$/D')
            ->and((int) substr($response, 4))->toBeBetween(86_300, 86_400);
    }
});

it('ignores a decrement that arrives after the window expired', function (): void {
    expect(limiterWorker('hit-short', 'race:key'))->toBe('1');

    usleep(2_100_000);

    limiterWorker('decrement', 'race:key');
    limiterWorker('decrement', 'race:key');

    expect(limiterWorker('count', 'race:key'))->toBe('missing')
        ->and(limiterWorker('hit-short', 'race:key'))->toBe('1');
});

it('enforces quota across consecutive short database windows', function (): void {
    if (! in_array(limiterStoreUnderTest(), ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Runs on MySQL and PostgreSQL.');
    }

    $limit = 5;
    $workers = 16;
    $previousDeadline = 0;
    $expectedCounts = [...range(1, $limit), ...array_fill(0, $workers - $limit, $limit + 1)];

    for ($window = 0; $window < 4; $window++) {
        $outcomes = raceLimiterWorkers(array_fill(0, $workers, ['charge-short', 'race:short']), $limit, $previousDeadline);
        $counts = [];
        $deadlines = [];

        foreach ($outcomes as $outcome) {
            expect($outcome)->toMatch('/^\d+:\d+$/D');
            [$deadline, $count] = array_map(intval(...), explode(':', $outcome));
            $counts[] = $count;
            $deadlines[] = $deadline;
        }

        sort($counts);
        expect($counts)->toBe($expectedCounts)
            ->and(array_unique($deadlines))->toBe([$deadlines[0]])
            ->and($deadlines[0])->toBeGreaterThan($previousDeadline);
        $previousDeadline = $deadlines[0];
    }
});
