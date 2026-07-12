<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice;

use App\Domain\StrategyCompiler\Slice\Parser\MockStrategyParser;
use App\Domain\StrategyCompiler\Slice\Parser\UnsupportedStrategyException;
use App\Domain\StrategyCompiler\Slice\Projection\BuilderProjection;
use App\Domain\StrategyCompiler\Slice\Projection\CanonicalProjection;
use App\Domain\StrategyCompiler\Slice\Projection\CompilationReport;
use App\Domain\StrategyCompiler\Slice\Projection\ExplainProjection;
use App\Domain\StrategyCompiler\Slice\Resolution\SliceReferenceResolver;
use DateTimeImmutable;

/**
 * SliceCompiler is the pure orchestrator for the MVP-001 slice: it composes the
 * existing pieces (parser → symbol resolution → projections) into a single
 * {@see SliceCompilation}. It is the one entry point the Strategy Compiler
 * (Labs) page calls.
 *
 * Pure and lifecycle-free — no Laravel, no Draft/Version, no persistence, no AI.
 * The mock parser is the only swappable seam (mock → Ollama → Claude → hybrid);
 * everything downstream is unchanged.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class SliceCompiler
{
    public function __construct(
        private readonly MockStrategyParser $parser = new MockStrategyParser,
        private readonly SliceReferenceResolver $resolver = new SliceReferenceResolver,
        private readonly BuilderProjection $builder = new BuilderProjection,
        private readonly CanonicalProjection $canonical = new CanonicalProjection,
        private readonly ExplainProjection $explain = new ExplainProjection,
    ) {}

    /**
     * @param  DateTimeImmutable|null  $now  Provenance clock (injectable for determinism).
     *
     * @throws UnsupportedStrategyException When the input is not the supported sentence.
     */
    public function compile(string $input, ?DateTimeImmutable $now = null): SliceCompilation
    {
        $ast = $this->parser->parse($input, $now);
        $resolution = $this->resolver->resolve($ast);
        $canonical = $this->canonical->project($ast, $resolution);

        $report = new CompilationReport(
            $input,
            $ast->astId(),
            $resolution->isFullyResolved(),
            count($resolution->resolutions()),
            $resolution->symbolTable()->count(),
            count($resolution->diagnostics()),
            'sha256:'.hash('sha256', (string) json_encode($canonical, JSON_THROW_ON_ERROR)),
        );

        return new SliceCompilation(
            $input,
            $ast,
            $resolution,
            $this->builder->project($ast),
            $canonical,
            $this->explain->project($input, $ast, $resolution),
            $report,
        );
    }
}
