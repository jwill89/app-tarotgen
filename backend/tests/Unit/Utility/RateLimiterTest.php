<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Utility\RateLimiter;

/**
 * Exercises the file-backed, IP-keyed rate limiter that guards register / login
 * / forgot-password. Uses a unique namespace per test run and removes the
 * backing temp file afterwards so runs stay independent.
 */
#[CoversClass(RateLimiter::class)]
final class RateLimiterTest extends TestCase
{
    private string $namespace;

    protected function setUp(): void
    {
        // Unique per test so a leftover file can never bleed across tests.
        $this->namespace = 'test_' . bin2hex(random_bytes(6));
        $this->removeBackingFile();
    }

    protected function tearDown(): void
    {
        $this->removeBackingFile();
    }

    private function removeBackingFile(): void
    {
        $file = $this->backingFile();
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** Mirrors RateLimiter::file(): the namespace is sanitized to [A-Za-z0-9_]. */
    private function backingFile(): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_]/', '_', $this->namespace);
        $safe = $safe === null || $safe === '' ? 'default' : $safe;
        return sys_get_temp_dir() . '/tarot_rl_' . $safe . '.json';
    }

    public function testRetryAfterIsTheTimeLeftInTheWindow(): void
    {
        $limiter = new RateLimiter($this->namespace, 1, 600);
        $this->assertSame(0, $limiter->retryAfter('1.2.3.4'), 'no window running');

        $limiter->hit('1.2.3.4');
        $this->assertTrue($limiter->isLimited('1.2.3.4'));
        $this->assertGreaterThanOrEqual(600, $limiter->retryAfter('1.2.3.4'));
        $this->assertLessThanOrEqual(601, $limiter->retryAfter('1.2.3.4'));

        // A window that has run out leaves nothing to wait for.
        file_put_contents($this->backingFile(), json_encode(['1.2.3.4' => ['count' => 1, 'first' => time() - 700]]));
        $this->assertSame(0, $limiter->retryAfter('1.2.3.4'));
    }

    public function testMalformedEntriesInTheFileAreIgnored(): void
    {
        // The file sits in a shared temp dir: a stray or half-written entry must
        // neither throw nor count — not even a numeric string a cast would accept.
        file_put_contents($this->backingFile(), json_encode([
            'good'    => ['count' => 5, 'first' => time()],
            'stringy' => ['count' => '5', 'first' => time()],
            'partial' => ['count' => 5],
            'scalar'  => 7,
        ]));
        $limiter = new RateLimiter($this->namespace, 3, 3600);

        $this->assertTrue($limiter->isLimited('good'));
        $this->assertFalse($limiter->isLimited('stringy'));
        $this->assertFalse($limiter->isLimited('partial'));
        $this->assertFalse($limiter->isLimited('scalar'));

        // The next write keeps only well-formed entries.
        $limiter->hit('stringy');
        $stored = json_decode((string) file_get_contents($this->backingFile()), true);
        $this->assertIsArray($stored);
        $this->assertSame(['good', 'stringy'], array_keys($stored));
        $this->assertSame(1, $stored['stringy']['count']);
    }

    public function testUnknownKeyIsNotLimited(): void
    {
        $limiter = new RateLimiter($this->namespace, 3, 3600);
        $this->assertFalse($limiter->isLimited('1.2.3.4'));
    }

    public function testBecomesLimitedOnlyAtTheThreshold(): void
    {
        $limiter = new RateLimiter($this->namespace, 3, 3600);
        $ip = '1.2.3.4';

        $limiter->hit($ip); // 1
        $this->assertFalse($limiter->isLimited($ip));
        $limiter->hit($ip); // 2
        $this->assertFalse($limiter->isLimited($ip));
        $limiter->hit($ip); // 3 → reaches max
        $this->assertTrue($limiter->isLimited($ip));
    }

    public function testKeysAreTrackedIndependently(): void
    {
        $limiter = new RateLimiter($this->namespace, 2, 3600);
        $limiter->hit('10.0.0.1');
        $limiter->hit('10.0.0.1'); // 10.0.0.1 now limited

        $this->assertTrue($limiter->isLimited('10.0.0.1'));
        $this->assertFalse($limiter->isLimited('10.0.0.2'));
    }

    public function testTakeAllowsTheLimitAndCountsNoFurther(): void
    {
        $limiter = new RateLimiter($this->namespace, 2, 3600);
        $ip = '1.2.3.4';

        $this->assertTrue($limiter->take($ip));
        $this->assertTrue($limiter->take($ip));
        $this->assertFalse($limiter->take($ip));
        $this->assertFalse($limiter->take($ip));
        $this->assertTrue($limiter->take('5.6.7.8'), 'another key has its own count');

        // Two refused tries didn't count, so giving one back makes room for one.
        $limiter->giveBack($ip);
        $this->assertTrue($limiter->take($ip));
        $this->assertFalse($limiter->take($ip));
    }

    public function testGivingBackATryNobodyTookLeavesTheLimitAsItWas(): void
    {
        $limiter = new RateLimiter($this->namespace, 1, 3600);
        $limiter->giveBack('1.2.3.4');

        $this->assertTrue($limiter->take('1.2.3.4'));
        $this->assertFalse($limiter->take('1.2.3.4'));
    }

    public function testWindowExpiryResetsTheCount(): void
    {
        // A 1-second window: after it elapses, the prior hits no longer count.
        $limiter = new RateLimiter($this->namespace, 1, 1);
        $ip = '1.2.3.4';

        $limiter->hit($ip);
        $this->assertTrue($limiter->isLimited($ip), 'limited within the window');

        sleep(2); // let the window lapse
        $this->assertFalse($limiter->isLimited($ip), 'window expired → no longer limited');

        // A fresh hit starts a brand-new window/count rather than incrementing.
        $limiter->hit($ip);
        $this->assertTrue($limiter->isLimited($ip));
    }

    public function testAReadWaitsForAWriteThatHasEmptiedTheFile(): void
    {
        $count = json_encode(['1.2.3.4' => ['count' => 1, 'first' => time()]], JSON_THROW_ON_ERROR);
        file_put_contents($this->backingFile(), $count);
        // Another request, part way through its write: the file is locked and empty.
        $write = <<<'PHP'
            $fp = fopen($argv[1], 'c+');
            flock($fp, LOCK_EX);
            ftruncate($fp, 0);
            echo "emptied\n";
            usleep(300_000);
            fwrite($fp, $argv[2]);
            fclose($fp);
            PHP;
        $writer = proc_open([PHP_BINARY, '-r', $write, '--', $this->backingFile(), $count], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($writer);
        $this->assertSame("emptied\n", fgets($pipes[1]));

        $limited = new RateLimiter($this->namespace, 1, 3600)->isLimited('1.2.3.4');

        fclose($pipes[1]);
        proc_close($writer);
        $this->assertTrue($limited);
    }

    public function testMaxHitsAndWindowAreFlooredToOne(): void
    {
        // Constructor floors maxHits/window to >= 1; a "0 max" limiter still
        // trips after a single hit rather than being permanently open.
        $limiter = new RateLimiter($this->namespace, 0, 0);
        $this->assertFalse($limiter->isLimited('1.2.3.4'));
        $limiter->hit('1.2.3.4');
        $this->assertTrue($limiter->isLimited('1.2.3.4'));
    }
}
