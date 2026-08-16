<?php

namespace Tests\Feature\Architecture;

use Tests\TestCase;

/**
 * The wall clock is reachable from exactly one line of the replay-aware layer.
 *
 * A replay-aware class that calls now() acquires a second clock. It keeps working, keeps passing
 * its own tests, and quietly answers from the wrong instant — the failure mode this whole layer
 * exists to prevent, and one no functional test reliably catches. So it is guarded structurally.
 *
 * The single sanctioned use is MarketClock's LIVE branch, which is explicit and visible. Anything
 * else added to these directories must take its instant from MarketClock or be given one.
 *
 * If this test fails, the fix is to inject the instant — not to widen the allowlist.
 */
class WallClockGuardTest extends TestCase
{
    /** Domains whose correctness depends on honouring a cursor rather than the system clock. */
    private const REPLAY_AWARE_PATHS = [
        'app/Domain/MarketData/Time',
        'app/Domain/MarketData/PointInTime',
        'app/Domain/MarketData/Context',
        'app/Domain/MarketData/Chart',
    ];

    /**
     * Files permitted to read the wall clock, each for a stated reason.
     *
     * MarketClock       the LIVE composition root — the one sanctioned reader.
     * MarketContextBinding  bindLive() stamps a live context's creation-time marker.
     * ContextConductor  createLive() likewise; its replay paths take an explicit cursor.
     */
    private const ALLOWED = [
        'MarketClock.php',
        'MarketContextBinding.php',
        'ContextConductor.php',
    ];

    private const FORBIDDEN = [
        'CarbonImmutable::now(',
        'Carbon::now(',
        'now()',
        'today()',
        'time()',
        'microtime(',
        'date_create(',
        "new DateTime(",
        "new DateTimeImmutable(",
    ];

    public function test_replay_aware_domains_do_not_read_the_wall_clock(): void
    {
        $violations = [];

        foreach (self::REPLAY_AWARE_PATHS as $path) {
            $full = base_path($path);

            if (! is_dir($full)) {
                continue;
            }

            foreach ($this->phpFilesIn($full) as $file) {
                if (in_array(basename($file), self::ALLOWED, true)) {
                    continue;
                }

                foreach ($this->offendingLines($file) as $line => $text) {
                    $violations[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file).":{$line}  {$text}";
                }
            }
        }

        $this->assertSame([], $violations, implode("\n", array_merge(
            ['Replay-aware code must take its instant from MarketClock, not the system clock.', ''],
            $violations,
            ['', 'Inject the instant instead of widening the allowlist.'],
        )));
    }

    /** The guard must actually be capable of failing — a guard that cannot fail proves nothing. */
    public function test_the_guard_detects_a_wall_clock_call(): void
    {
        $sample = "<?php\n\$x = CarbonImmutable::now();\n";
        $tmp = tempnam(sys_get_temp_dir(), 'guard').'.php';
        file_put_contents($tmp, $sample);

        $found = $this->offendingLines($tmp);

        @unlink($tmp);

        $this->assertNotEmpty($found, 'the wall-clock guard would not catch a real violation');
    }

    /** @return array<int, string> line number => trimmed source line */
    private function offendingLines(string $file): array
    {
        $found = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
            $trimmed = trim($line);

            // Comments and docblocks discuss the wall clock constantly; only code counts.
            if ($trimmed === '' || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*')) {
                continue;
            }

            foreach (self::FORBIDDEN as $needle) {
                if (str_contains($line, $needle)) {
                    $found[$i + 1] = $trimmed;
                    break;
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function phpFilesIn(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }
}
