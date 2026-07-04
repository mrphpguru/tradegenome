<?php

namespace App\Domain\MarketData\Structure\Strategy\Schema;

/**
 * The editable condition palette a strategy family exposes to the Structure Strategy Builder
 * (docs/smc-engine-clasic/20; todo — family-driven, not Price-Structure-hardcoded). Each family
 * (structure_smc now; structure_option / behavior / market_state later) provides its own schema, and
 * the Builder renders forms from it — so adding a family is registering a schema, not rewriting the UI.
 */
interface FamilyConditionSchema
{
    public function family(): string;

    /**
     * @return array<int,array{type:string,label:string,direction:bool,lookback:bool}>
     *         the condition types this family supports and which parameters each takes
     */
    public function conditions(): array;
}
