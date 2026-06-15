<?php

namespace App\Domain\Validation\Inspector;

/**
 * Fully assembled, render-ready data for the Trade Inspector modal (TI-1). Produced by
 * TradeInspectorAssembler so the blade stays pure presentation and any host (backtest now;
 * forward / broker later) renders the identical modal. All geometry is pre-scaled to the SVG
 * viewBox; all numbers are pre-formatted where it keeps the view dumb.
 *
 * @phpstan-type Candle array{x:float,bodyY:float,bodyH:float,wickHi:float,wickLo:float,up:bool}
 * @phpstan-type Marker array{x:float,y:float,kind:string,label:string}
 * @phpstan-type Overlay array{name:string,color:string,points:string}
 */
final readonly class TradeInspectorView
{
    public function __construct(
        public array $header,         // identity + entry/exit/pnl/duration
        public array $chart,          // {w,h,candles[],overlays[],markers[],entryX,exitX}
        public array $strategyState,  // {rows[{name,value}],close,distance,structure}
        public array $metrics,        // {mfePts,maePts,realizedPts,capturePct,durationBars}
        public array $assessment,     // {lines[{icon,text}],reviewArea}
        public array $postExit,       // {rows[{label,pts}],maxMovePts}
        public array $entryExplain,   // [{met,text,detail}]
        public array $exitExplain,    // [{met,text,detail}]
        public bool $adjustRulesEnabled,
    ) {}
}
