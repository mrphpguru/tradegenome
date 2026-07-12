<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Enforces the MVP-001 removability rule: nothing in the application depends on
 * `App\Domain\StrategyCompiler\Slice\` except the single permitted consumer, the
 * Strategy Compiler (Labs) Livewire page. The whole `Slice/` namespace (plus the
 * Labs page) must be removable in one deletion.
 */
class SliceIsolationTest extends TestCase
{
    public function test_only_the_labs_page_imports_the_slice(): void
    {
        $appDir = dirname(__DIR__, 5).'/app';

        $violations = [];
        /** @var \SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());

            // The slice itself, and the single permitted consumer, are exempt.
            if (str_contains($path, '/app/Domain/StrategyCompiler/Slice/')) {
                continue;
            }
            if (str_contains($path, '/app/Livewire/Labs/')) {
                continue;
            }

            if (str_contains((string) file_get_contents($path), 'StrategyCompiler\\Slice')) {
                $violations[] = $path;
            }
        }

        $this->assertSame(
            [],
            $violations,
            'Only the Strategy Compiler (Labs) page may depend on the Slice namespace.',
        );
    }
}
