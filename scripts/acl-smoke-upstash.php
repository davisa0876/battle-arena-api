<?php

declare(strict_types=1);

/**
 * CP-05 Redis ACL smoke — Laravel/Predis side.
 *
 * Production (default): rediss:// + username battle_arena_api.
 * Local disposable validation: redis:// with REDIS_SMOKE_ALLOW_PLAINTEXT=1
 * and REDIS_SMOKE_EXPECT_USER=<disposable user>.
 *
 * Never runs FLUSHDB/FLUSHALL/KEYS. Never touches shared presence keys.
 * Credentials must come from the environment at runtime — never commit them.
 */

use Predis\Client;

$autoload = getenv('REDIS_SMOKE_AUTOLOAD') ?: (dirname(__DIR__).'/vendor/autoload.php');
require $autoload;

final class SmokeFailure extends RuntimeException {}

const EXPECTED_USER = 'battle_arena_api';
const CONNECT_TIMEOUT_SEC = 5.0;
const RW_TIMEOUT_SEC = 5.0;
const TICKET_TTL_SEC = 30;

/**
 * Strip credentials / URLs / userinfo from any diagnostic string.
 */
function sanitize(string $message): string
{
    $message = preg_replace('#rediss?://[^\s\'"]+#i', '[redacted-url]', $message) ?? $message;
    $message = preg_replace('#(?i)(password|passwd|token|auth)\s*[:=]\s*\S+#', '$1=[redacted]', $message) ?? $message;
    $message = preg_replace('#[A-Za-z0-9_-]{20,}@#', '[redacted]@', $message) ?? $message;

    return $message;
}

function targetSummary(string $url): string
{
    $parts = parse_url($url);
    if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
        return '(unparseable)';
    }
    $user = $parts['user'] ?? '(none)';
    $port = isset($parts['port']) ? ':'.$parts['port'] : '';

    return $parts['scheme'].'://'.$user.'@'.$parts['host'].$port;
}

function expectOk(bool $ok, string $label): void
{
    if (! $ok) {
        throw new SmokeFailure('FAIL: '.$label);
    }
    fwrite(STDOUT, 'OK  '.$label."\n");
}

function isNopermMessage(string $message): bool
{
    $msg = strtolower(sanitize($message));

    return str_contains($msg, 'noperm')
        || str_contains($msg, 'noper')
        || str_contains($msg, 'permission')
        || str_contains($msg, 'not allowed');
}

function expectNoperm(callable $fn, string $label): void
{
    try {
        $result = $fn();
        // Predis executeRaw may return an Error reply as object or plain string.
        if ((is_object($result) || is_string($result)) && isNopermMessage((string) $result)) {
            fwrite(STDOUT, 'OK  '.$label." (denied)\n");

            return;
        }
        throw new SmokeFailure('FAIL: '.$label.' (expected NOPERM)');
    } catch (SmokeFailure $e) {
        throw $e;
    } catch (Throwable $e) {
        if (isNopermMessage($e->getMessage())) {
            fwrite(STDOUT, 'OK  '.$label." (denied)\n");

            return;
        }
        throw new SmokeFailure('FAIL: '.$label.' — unexpected error: '.sanitize($e->getMessage()), 0, $e);
    }
}

function uniqueRunId(): string
{
    return bin2hex(random_bytes(8));
}

function uniquePlayerId(): int
{
    // Positive int well outside typical trainer IDs; unique per run.
    return random_int(2_100_000_000, 2_147_000_000);
}

$url = getenv('REDIS_API_URL') ?: '';
$urlFile = getenv('REDIS_API_URL_FILE') ?: '';
if ($url === '' && $urlFile !== '') {
    if (! is_readable($urlFile)) {
        fwrite(STDERR, "REDIS_API_URL_FILE is not readable.\n");
        exit(2);
    }
    $url = trim((string) file_get_contents($urlFile));
}
if ($url === '') {
    fwrite(STDERR, "REDIS_API_URL or REDIS_API_URL_FILE is required. Do not commit it.\n");
    exit(2);
}

$allowPlain = getenv('REDIS_SMOKE_ALLOW_PLAINTEXT') === '1';
$schemeOk = str_starts_with($url, 'rediss://') || ($allowPlain && str_starts_with($url, 'redis://'));
if (! $schemeOk) {
    fwrite(STDERR, $allowPlain
        ? "REDIS_API_URL must use redis:// or rediss://.\n"
        : "REDIS_API_URL must use rediss:// (TLS). Set REDIS_SMOKE_ALLOW_PLAINTEXT=1 only for disposable local Redis.\n");
    exit(2);
}

$parts = parse_url($url);
if ($parts === false || ! isset($parts['user'])) {
    fwrite(STDERR, "REDIS_API_URL must include an ACL username.\n");
    exit(2);
}

$expectedUser = getenv('REDIS_SMOKE_EXPECT_USER') ?: EXPECTED_USER;
if ($parts['user'] !== $expectedUser) {
    fwrite(STDERR, 'ACL username mismatch: expected '.$expectedUser.".\n");
    exit(2);
}

if (! $allowPlain && ($parts['scheme'] ?? '') !== 'rediss') {
    fwrite(STDERR, "TLS required (rediss://) for non-local smoke.\n");
    exit(2);
}

$runId = uniqueRunId();
if (! preg_match('/^[0-9a-f]{16}$/', $runId)) {
    fwrite(STDERR, "internal run id must be 16 lowercase hex chars\n");
    exit(2);
}
$playerId = uniquePlayerId();
$laravelKey = "battle-arena:laravel:cp05:{$runId}:probe";
$lockKey = "battle-arena:laravel:cp05:{$runId}:lock";
$rlKey = "battle-arena:laravel:cp05:{$runId}:rl";
$ticketKey = "battle-arena:ws-ticket:cp05-{$runId}";
// Permitted command (GET) against a key pattern the API ACL must refuse.
$forbiddenKey = "battle-arena:ws-registry:cp05-{$runId}:foreign";
// Isolated presence keys — only exercised when REDIS_SMOKE_PRESENCE_ISOLATED=1 (local harness).
$presencePrefix = "battle-arena:presence:cp05:{$runId}:";
$presenceOnline = $presencePrefix.'online';
$presenceConns = $presencePrefix.'conns';
$presenceExpiry = $presencePrefix.'expiry';
$ticketPayload = json_encode([
    'user_id' => $playerId,
    'issued_at' => gmdate('c'),
    'session_id' => 'cp05-'.$runId,
], JSON_THROW_ON_ERROR);

fwrite(STDOUT, 'CP-05 Predis smoke run_id='.$runId.' player_id='.$playerId.' target='.targetSummary($url)."\n");

/** @var Client|null $client */
$client = null;
/** @var list<string> $cleanup */
$cleanup = [];
$ticketCreated = false;

try {
    $client = new Client($url, [
        'parameters' => [
            'timeout' => CONNECT_TIMEOUT_SEC,
            'read_write_timeout' => RW_TIMEOUT_SEC,
        ],
        'exceptions' => true,
    ]);

    $pong = $client->ping();
    $pongStr = is_object($pong) ? (string) $pong : (string) $pong;
    expectOk(
        strtoupper($pongStr) === 'PONG' || $pongStr === '1',
        ($allowPlain ? 'AUTH' : 'TLS').' + username + HELLO/AUTH + PING (timeouts '.CONNECT_TIMEOUT_SEC.'s)',
    );

    $client->select(0);
    expectOk(true, 'SELECT 0');

    $client->set($laravelKey, '1', 'EX', 60, 'NX');
    $cleanup[] = $laravelKey;
    expectOk((string) $client->get($laravelKey) === '1', 'SET/GET under battle-arena:laravel:*');

    $incr = (int) $client->incrby($laravelKey, 2);
    expectOk($incr === 3, 'INCRBY');

    $client->set($lockKey, 'owner-'.$runId, 'EX', 60);
    $cleanup[] = $lockKey;
    $released = $client->eval(
        'if redis.call("GET", KEYS[1]) == ARGV[1] then return redis.call("DEL", KEYS[1]) else return 0 end',
        1,
        $lockKey,
        'owner-'.$runId,
    );
    expectOk((int) $released === 1, 'EVAL lock-release Lua (GET+DEL)');

    $cleanup[] = $rlKey;
    $rl = $client->eval(
        'if redis.call("EXISTS", KEYS[1]) == 0 then redis.call("SETEX", KEYS[1], ARGV[1], 1) end return redis.call("GET", KEYS[1])',
        1,
        $rlKey,
        '30',
    );
    expectOk((string) $rl === '1', 'EVAL rate-limit Lua (EXISTS+SETEX+GET)');

    // Key-pattern denial with an otherwise permitted command (GET).
    expectNoperm(static fn () => $client->get($forbiddenKey), 'GET foreign ws-registry key denied (key ACL)');

    // Command-level denials (not FLUSH*/KEYS* — those are local-harness only).
    expectNoperm(static fn () => $client->executeRaw(['GETDEL', $laravelKey]), 'GETDEL command denied');
    expectNoperm(static fn () => $client->executeRaw(['CONFIG', 'GET', 'save']), 'CONFIG GET denied');
    expectNoperm(
        static fn () => $client->executeRaw(['PUBLISH', 'battle-arena:realtime:notifications:v1', 'x']),
        'PUBLISH denied',
    );

    if (getenv('REDIS_SMOKE_PRESENCE_ISOLATED') === '1') {
        // Local harness only: pattern ~battle-arena:presence:cp05:* (never shared production keys).
        // API ACL has zrangebyscore/zrem only — no writes that would need +zadd/+expire.
        $nowMs = (string) (int) floor(microtime(true) * 1000);
        $live = $client->zrangebyscore($presenceExpiry, $nowMs, '+inf');
        expectOk(is_array($live), 'ZRANGEBYSCORE isolated presence expiry (local only)');
        $client->zrem($presenceExpiry, (string) $playerId);
        expectOk(true, 'ZREM isolated presence member (local only)');
    } else {
        fwrite(STDOUT, "SKIP shared presence keys (live smoke never reads/writes battle-arena:presence:online|conns|expiry)\n");
        fwrite(STDOUT, "LIMIT presence Lua / shared expiry not exercised here — see REDIS_ACL_CP05.md\n");
    }

    // Ticket SET last so GETDEL handoff stays inside TTL.
    $set = $client->set($ticketKey, $ticketPayload, 'EX', TICKET_TTL_SEC, 'NX');
    $ok = $set === true || $set === 'OK' || (is_object($set) && (string) $set === 'OK');
    expectOk($ok, 'SET ticket battle-arena:ws-ticket:* EX '.TICKET_TTL_SEC.' NX');
    $ticketCreated = true;

    $payloadFile = getenv('REDIS_TICKET_PAYLOAD_FILE') ?: '';
    if ($payloadFile !== '') {
        file_put_contents($payloadFile, json_encode([
            'key' => $ticketKey,
            'run_id' => $runId,
            'player_id' => $playerId,
            'ttl_seconds' => TICKET_TTL_SEC,
        ], JSON_THROW_ON_ERROR));
        fwrite(STDOUT, "OK  wrote ticket handoff file (key only)\n");
    }
    fwrite(STDOUT, 'INFO ticket_key='.$ticketKey.' ttl='.TICKET_TTL_SEC."s — run realtime smoke immediately\n");

    fwrite(STDOUT, 'PASS Predis ACL smoke ('.$runId.")\n");
} catch (Throwable $e) {
    fwrite(STDERR, sanitize($e->getMessage())."\n");
    if ($client instanceof Client) {
        if ($ticketCreated) {
            try {
                $client->del($ticketKey);
            } catch (Throwable) {
            }
        }
        foreach ($cleanup as $key) {
            try {
                $client->del($key);
            } catch (Throwable) {
            }
        }
    }
    exit(1);
}

if ($client instanceof Client) {
    foreach ($cleanup as $key) {
        try {
            $client->del($key);
        } catch (Throwable) {
        }
    }
}

exit(0);
