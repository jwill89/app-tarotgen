<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit;

use FilesystemIterator;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * bin/seed.php, run as `composer seed` runs it, on a data folder of its own.
 */
#[CoversNothing]
final class SeedTest extends TestCase
{
    private string $dataDir;

    protected function setUp(): void
    {
        $this->dataDir = sys_get_temp_dir() . '/tarot-seed-' . bin2hex(random_bytes(4));
        mkdir($this->dataDir);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dataDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dataDir);
    }

    public function testItFillsANewDatabaseAndRefusesOneThatHoldsData(): void
    {
        file_put_contents($this->dataDir . '/.env', "APP_ENV=development\n");

        [$exitCode, $output] = $this->seed();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('reader@example.test', $output);
        $this->assertSame([
            'users' => 7,
            'decks' => 5,
            'deck_systems' => 3,
            'deck_system_cards' => 114,
            'special_cards' => 2,
            'spreads' => 7,
            'pending_spreads' => 2,
            'user_spreads' => 2,
            'readings' => 76,
            'daily_cards' => 13,
            'contacts' => 4,
            'card_reports' => 5,
        ], $this->counts());
        // Every card of the three decks that can be drawn from, and their backs.
        $drawn = $this->dataDir . '/db/seed-assets/decks';
        $this->assertCount(78 + 80 + 24 + 3, (array) glob("{$drawn}/*/Card_*.png"));
        $this->assertFileExists("{$drawn}/1/thumbs/Card_0001.webp");

        $before = md5_file($this->database());
        [$exitCode, $output] = $this->seed();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('already holds data. Move or delete that file first.', $output);
        $this->assertSame($before, md5_file($this->database()));
    }

    public function testItRefusesAnywhereButDevelopment(): void
    {
        [$exitCode, $output] = $this->seed();
        $this->assertSame(1, $exitCode, 'without an .env');
        $this->assertStringContainsString('only into a development database', $output);

        file_put_contents($this->dataDir . '/.env', "APP_ENV=production\n");
        [$exitCode, $output] = $this->seed();
        $this->assertSame(1, $exitCode, 'in production');
        $this->assertStringContainsString('only into a development database', $output);

        $this->assertFileDoesNotExist($this->database());
    }

    private function database(): string
    {
        return $this->dataDir . '/db/tarotdb.db';
    }

    /** @return array<string,int> */
    private function counts(): array
    {
        $db = new PDO('sqlite:' . $this->database());
        $counts = [];
        foreach (['users', 'decks', 'deck_systems', 'deck_system_cards', 'special_cards', 'spreads', 'pending_spreads', 'user_spreads', 'readings', 'daily_cards', 'contacts', 'card_reports'] as $table) {
            $count = $db->prepare("SELECT COUNT(*) FROM {$table}");
            $count->execute();
            $counts[$table] = (int) $count->fetchColumn();
        }

        return $counts;
    }

    /**
     * One run of the script.
     *
     * @return array{int, string} Its exit code, and all it printed.
     */
    private function seed(): array
    {
        $environment = ['TAROT_DATA_DIR' => $this->dataDir, 'APP_ENV' => ''] + getenv();
        $run = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/seed.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, env_vars: $environment);
        $this->assertIsResource($run);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [proc_close($run), $output];
    }
}
