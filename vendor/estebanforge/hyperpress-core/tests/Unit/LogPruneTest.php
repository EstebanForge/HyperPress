<?php

declare(strict_types=1);

namespace HyperPress\Tests\Unit;

use HyperPress\Log;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the hyperpress-logs retention prune (Log::prune_old_logs).
 *
 * Daily log files accumulate forever otherwise: Log.php rotates by filename
 * day but nothing deletes yesterday's files. The prune keys on the date
 * embedded in the filename (source-YYYY-MM-DD-<hmac>.log), so tests drive it
 * through filenames instead of file mtimes.
 */
class LogPruneTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hyperpress-log-prune-' . uniqid('', true);
        mkdir($this->dir, 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    private function makeLog(string $name): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, 'entry' . PHP_EOL);

        return $path;
    }

    private function datedName(int $daysAgo, string $source = 'src'): string
    {
        $date = date('Y-m-d', strtotime("-{$daysAgo} days"));

        return "{$source}-{$date}-" . str_repeat('a', 32) . '.log';
    }

    public function test_prunes_files_older_than_30_days_and_keeps_recent(): void
    {
        $old = $this->makeLog($this->datedName(31));
        $edge = $this->makeLog($this->datedName(30));
        $recent = $this->makeLog($this->datedName(1));
        $today = $this->makeLog($this->datedName(0));

        $deleted = Log::prune_old_logs(null, $this->dir);

        $this->assertSame(1, $deleted);
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($edge);
        $this->assertFileExists($recent);
        $this->assertFileExists($today);
    }

    public function test_skips_files_without_parseable_log_names(): void
    {
        $garbage = $this->makeLog('random.log');
        $noHash = $this->makeLog('src-2026-01-01.log');
        $protected = $this->makeLog('.htaccess');
        $otherExt = $this->makeLog('src-2026-01-01-' . str_repeat('b', 32) . '.txt');

        $deleted = Log::prune_old_logs(null, $this->dir);

        $this->assertSame(0, $deleted);
        $this->assertFileExists($garbage);
        $this->assertFileExists($noHash);
        $this->assertFileExists($protected);
        $this->assertFileExists($otherExt);
    }

    public function test_custom_retention_days(): void
    {
        $old = $this->makeLog($this->datedName(8));
        $kept = $this->makeLog($this->datedName(6));

        $deleted = Log::prune_old_logs(7, $this->dir);

        $this->assertSame(1, $deleted);
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($kept);
    }

    public function test_zero_or_negative_retention_disables_pruning(): void
    {
        $old = $this->makeLog($this->datedName(400));

        $deleted = Log::prune_old_logs(0, $this->dir);

        $this->assertSame(0, $deleted);
        $this->assertFileExists($old);
    }

    public function test_missing_directory_is_a_clean_noop(): void
    {
        $deleted = Log::prune_old_logs(null, $this->dir . '/does-not-exist');

        $this->assertSame(0, $deleted);
    }

    public function test_default_retention_is_30_days(): void
    {
        $this->assertSame(30, Log::DEFAULT_RETENTION_DAYS);
    }
}
