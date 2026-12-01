<?php

declare(strict_types=1);

/**
 * CP-05 Upstash ACL smoke — Laravel/Predis side only.
 *
 * Uses Predis (same client as production) against a rediss:// URL supplied at runtime.
 * Does NOT read Parameter Store, write secrets, or run FLUSHDB/FLUSHALL.
 *
 * Owner supplies (PowerShell example, session-only):
 *   $env:REDIS_API_URL = 'rediss://battle_arena_api:<token>@<host>:<port>'
 *   php scripts/acl-smoke-upstash.php
 *
 * Optional:
 *   REDIS_SMOKE_ID  unique run id (default: random hex)
 *   REDIS_TICKET_PAYLOAD_FILE  path to write ticket key for the realtime redeem step
 *
 * Exit 0 on pass; non-zero on failure. Never prints tokens or full URLs.
 */

use Predis\Client;

require dirname(__DIR__).'/vendor/autoload.php';

final class SmokeFailure extends RuntimeException {}

function redactUrl(string $url): string
{
    $parts = parse_url($url);
    if ($parts === false || ! isset($parts['host'])) {
        return '(unparseable)';
    }
    $scheme = $parts['scheme'] ?? '?';
    $user = $parts['user'] ?? '(none)';
    $port = isset($parts['port']) ? ':'.$parts['port'] : '';

    return "{$scheme}://{$user}@{$parts['host']}{$port}";
}

function expectOk(bool $ok, string $label): void
{
    if (! $ok) {
        throw new SmokeFailure("FAIL: {$label}");
    }
    fwrite(STDOUT, "OK  {$label}\n");
}

function expectNoperm(callable $fn, string $label): void
{
    try {
        $fn();
        throw new SmokeFailure("FAIL: {$label} (expected NOPERM)");
    } catch (SmokeFailure $e) {
        throw $e;
    } catch (Throwable $e) {
        $msg = strtolower($e->getMessage());
        if (str_contains($msg, 'noperm') || str_contains($msg, 'noper') || str_contains($msg, 'permission')) {
            fwrite(STDOUT, "OK  {$label} (denied)\n");

            return;
        }
        throw new SmokeFailure("FAIL: {$label} — unexpected error: ".$e->getMessage(), 0, $e);
    }
}

$url = getenv('REDIS_API_URL') ?: '';
if ($url === '') {
    fwrite(STDERR, "REDIS_API_URL is required (rediss://battle_arena_api:…@host:port). Do not commit it.\n");
    exit(2);
}

if (! str_starts_with($url, 'rediss://')) {
    fwrite(STDERR, "REDIS_API_URL must use rediss:// (TLS).\n");
    exit(2);
}

$runId = getenv('REDIS_SMOKE_ID') ?: bin2hex(random_bytes(6));
$laravelKey = "battle-arena:laravel:cp05:{$runId}:probe";
$ticketKey = "battle-arena:ws-ticket:cp05-{$runId}";
$ticketPayload = json_encode([
    'user_id' => 900001,
    'issued_at' => gmdate('c'),
    'session_id' => "cp05-{$runId}",
], JSON_THROW_ON_ERROR);
$forbiddenKey = "battle-arena:ws-registry:cp05-{$runId}:forbidden-to-api";
$lockKey = "battle-arena:laravel:cp05:{$runId}:lock";
$rlKey = "battle-arena:laravel:cp05:{$runId}:rl";

fwrite(STDOUT, 'CP-05 Predis smoke run_id='.$runId.' target='.redactUrl($url)."\n");

// Predis parses rediss:// + username/password from the URL (HELLO 2 AUTH …).
$client = new Client($url);

/** @var list<string> $cleanup Keys safe to DEL (never the shared presence keys). */
$cleanup = [];

try {
    $pong = $client->ping();
    $pongStr = is_object($pong) ? (string) $pong : (string) $pong;
    expectOk(strtoupper($pongStr) === 'PONG' || $pongStr === '1', 'TLS + HELLO/AUTH + PING');

    $client->select(0);
    expectOk(true, 'SELECT 0');

    $client->set($laravelKey, '1', 'EX', 60, 'NX');
    $cleanup[] = $laravelKey;
    expectOk((string) $client->get($laravelKey) === '1', 'SET/GET under battle-arena:laravel:*');

    $incr = (int) $client->incrby($laravelKey, 2);
    expectOk($incr === 3, 'INCRBY');

    // Laravel cache/lock style Lua (GET + DEL).
    $client->set($lockKey, 'owner-cp05', 'EX', 60);
    $cleanup[] = $lockKey;
    $released = $client->eval(
        'if redis.call("GET", KEYS[1]) == ARGV[1] then return redis.call("DEL", KEYS[1]) else return 0 end',
        1,
        $lockKey,
        'owner-cp05',
    );
    expectOk((int) $released === 1, 'EVAL lock-release Lua (GET+DEL)');

    // Rate-limiter style Lua (EXISTS + SETEX).
    $cleanup[] = $rlKey;
    $rl = $client->eval(
        'if redis.call("EXISTS", KEYS[1]) == 0 then redis.call("SETEX", KEYS[1], ARGV[1], 1) end return redis.call("GET", KEYS[1])',
        1,
        $rlKey,
        '30',
    );
    expectOk((string) $rl === '1', 'EVAL rate-limit Lua (EXISTS+SETEX+GET)');

    // Ticket write as IssueRealtimeTicketService (empty-prefix SET EX NX). Leave key for realtime GETDEL (TTL 60s).
    $set = $client->set($ticketKey, $ticketPayload, 'EX', 60, 'NX');
    $ok = $set === true || $set === 'OK' || (is_object($set) && (string) $set === 'OK');
    expectOk($ok, 'SET ticket battle-arena:ws-ticket:* EX NX');

    $payloadFile = getenv('REDIS_TICKET_PAYLOAD_FILE') ?: '';
    if ($payloadFile !== '') {
        file_put_contents($payloadFile, json_encode([
            'key' => $ticketKey,
            'run_id' => $runId,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        fwrite(STDOUT, "OK  wrote ticket handoff file (key only, no Redis token)\n");
    }
    fwrite(STDOUT, "INFO ticket_key={$ticketKey}\n");

    // Presence read path (CP-04 corrective): ZRANGEBYSCORE — read only, no writes.
    $client->zrangebyscore('battle-arena:presence:expiry', (string) (int) floor(microtime(true) * 1000), '+inf');
    expectOk(true, 'ZRANGEBYSCORE battle-arena:presence:expiry (read)');

    expectNoperm(static fn () => $client->executeRaw(['FLUSHDB']), 'FLUSHDB denied');
    expectNoperm(static fn () => $client->executeRaw(['KEYS', '*']), 'KEYS denied');
    expectNoperm(static fn () => $client->get($forbiddenKey), 'foreign ws-registry key denied');
    expectNoperm(static fn () => $client->executeRaw(['GETDEL', $ticketKey]), 'API GETDEL denied');
    expectNoperm(static fn () => $client->executeRaw(['PUBLISH', 'battle-arena:realtime:notifications:v1', 'x']), 'PUBLISH denied');

    fwrite(STDOUT, "PASS Predis Upstash ACL smoke ({$runId})\n");
    fwrite(STDOUT, "Next: realtime smoke with REDIS_TICKET_KEY={$ticketKey}\n");
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    // Best-effort: remove ticket if we failed after creating it (avoid orphan).
    try {
        $client->del($ticketKey);
    } catch (Throwable) {
    }
    foreach ($cleanup as $key) {
        try {
            $client->del($key);
        } catch (Throwable) {
        }
    }
    exit(1);
}

foreach ($cleanup as $key) {
    try {
        $client->del($key);
    } catch (Throwable) {
    }
}

exit(0);
