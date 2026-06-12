<?php

namespace Tests\Feature\Domain\Dataset;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * THE architectural guard (Dataset Explorer, Phase 4). It fails the build if any
 * consumer of market data bypasses DatasetGateway by importing a storage model, a
 * reader/catalog internal, or an MD-3 analytics service. This is what makes
 * DatasetGateway the single source of truth enforceable rather than aspirational.
 *
 * It scans the consumer namespaces (present + future). Existing MD-2/3 surfaces
 * (the OI terminal/replay, analytics) are intentionally NOT consumers of the Dataset
 * context yet and are out of scope.
 */
class DatasetBoundaryGuardTest extends TestCase
{
    /** Namespaces that consume market data and therefore must go through the gateway. */
    private const CONSUMER_PATHS = [
        'tests/Support/Dataset',   // the FakeBacktestConsumer SSOT proof
        'app/Domain/Backtest',
        'app/Domain/Validation',
        'app/Domain/Research',
        'app/Domain/AI',
    ];

    /** FQCN prefixes a consumer may never import — it would bypass the gateway. */
    private const FORBIDDEN = [
        'App\Domain\MarketData\Models\OptionChainCapture',
        'App\Domain\MarketData\Models\OptionChainStrike',
        'App\Domain\MarketData\Models\OptionChainDailyBaseline',
        'App\Domain\MarketData\Models\OptionChainCommentarySnapshot',
        'App\Domain\MarketData\Models\OptionChainPatternOccurrence',
        'App\Domain\Dataset\Models\\',          // the catalog storage model
        'App\Domain\Dataset\Readers\\',         // readers are internal; consumers use the gateway
        'App\Domain\Dataset\Catalog\\',         // catalog impl is internal
        'App\Domain\MarketData\Services\OptionChainMigration',
        'App\Domain\MarketData\Services\PatternStats',
        'App\Domain\MarketData\Services\PatternDetection',
        'App\Domain\MarketData\Services\CommentaryValidation',
        'App\Domain\MarketData\Services\IntelligenceScorecard',
        'App\Domain\MarketData\Services\RegimeClassifier',
    ];

    public function test_no_consumer_bypasses_the_dataset_gateway(): void
    {
        $violations = [];

        foreach (self::CONSUMER_PATHS as $relative) {
            $dir = base_path($relative);
            if (! is_dir($dir)) {
                continue;
            }
            foreach ($this->phpFiles($dir) as $file) {
                foreach ($this->forbiddenImportsIn(file_get_contents($file)) as $import) {
                    $violations[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file).' → '.$import;
                }
            }
        }

        $this->assertSame([], $violations, "Consumer bypasses DatasetGateway:\n".implode("\n", $violations));
    }

    public function test_the_guard_has_teeth(): void
    {
        // A consumer that tried to reach storage directly would be flagged.
        $bypassing = "<?php\nnamespace App\\Domain\\Backtest;\nuse App\\Domain\\MarketData\\Models\\OptionChainCapture;\nclass Engine {}";
        $this->assertNotEmpty($this->forbiddenImportsIn($bypassing));

        // A consumer that only uses the gateway is clean.
        $clean = "<?php\nnamespace App\\Domain\\Backtest;\nuse App\\Domain\\Dataset\\DatasetGateway;\nclass Engine {}";
        $this->assertSame([], $this->forbiddenImportsIn($clean));
    }

    /** @return string[] forbidden FQCNs found among the file's `use` statements */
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

    /** @return string[] absolute paths of every .php file under $dir */
    private function phpFiles(string $dir): array
    {
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
