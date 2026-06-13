<?php

namespace Tests\Feature\Domain\Validation;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Keeps the Validation context independent: it may consume the Dataset *public* surface
 * (DatasetGateway + DTOs/enums/contracts) but must NOT reach into market-data storage,
 * Dataset internals, or sibling product contexts (Replay/Backtest/Research/AI). Complements
 * the Dataset boundary guard, which already forbids Validation from bypassing the gateway.
 */
class ValidationBoundaryTest extends TestCase
{
    private const VALIDATION_PATH = 'app/Domain/Validation';

    /** Import prefixes Validation may never use. */
    private const FORBIDDEN = [
        'App\Domain\Replay\\',
        'App\Domain\Backtest\\',
        'App\Domain\Research\\',
        'App\Domain\AI\\',
        'App\Domain\MarketData\Models\\',
        'App\Domain\MarketData\Services\OptionChainMigration',
        'App\Domain\MarketData\Services\RegimeClassifier',
        'App\Domain\Dataset\Models\\',
        'App\Domain\Dataset\Readers\\',
        'App\Domain\Dataset\Catalog\\',
        'App\Domain\Dataset\Providers\\',
    ];

    public function test_validation_stays_independent_of_storage_and_sibling_contexts(): void
    {
        $violations = [];
        $dir = base_path(self::VALIDATION_PATH);
        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    foreach ($this->forbiddenImportsIn(file_get_contents($file->getPathname())) as $import) {
                        $violations[] = $file->getFilename().' → '.$import;
                    }
                }
            }
        }

        $this->assertSame([], $violations, "Validation crosses a forbidden boundary:\n".implode("\n", $violations));
    }

    public function test_the_guard_has_teeth(): void
    {
        $bypassing = "<?php\nnamespace App\\Domain\\Validation\\Services;\nuse App\\Domain\\Backtest\\Engine;\nclass X {}";
        $this->assertNotEmpty($this->forbiddenImportsIn($bypassing));

        $clean = "<?php\nnamespace App\\Domain\\Validation;\nuse App\\Domain\\Dataset\\DatasetGateway;\nclass X {}";
        $this->assertSame([], $this->forbiddenImportsIn($clean));
    }

    /** @return string[] */
    private function forbiddenImportsIn(string $code): array
    {
        $found = [];
        foreach (self::FORBIDDEN as $prefix) {
            if (preg_match('/^\s*use\s+'.preg_quote($prefix, '/').'/m', $code) === 1) {
                $found[] = $prefix;
            }
        }

        return $found;
    }
}
