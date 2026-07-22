{{-- 4 · Option Structure — derivatives positioning.

     ACTIVATED (Sprint 2): values come from option.* facts the engine already stored, plus the
     existing Greeks solver for ATM IV. LAYOUT UNCHANGED — same panel, same two columns, same
     field labels in the same order. x-market.field still renders "--" for anything the project
     does not compute, so nothing here can fabricate a value. --}}
<x-market.panel
    title="Option Structure"
    subtitle="How are derivatives positioned?"
    :meta="$os->hasData ? ($os->expiry ? 'Exp '.$os->expiry.' · as of '.$os->asOf : 'as of '.$os->asOf) : 'Collecting...'"
>
    <div class="grid grid-cols-1 gap-x-6 gap-y-4 md:grid-cols-2 md:divide-x md:divide-gray-100 dark:md:divide-gray-800">

        <div class="md:pr-6">
            <h3 class="mb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Option Summary</h3>
            <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                <x-market.field label="ATM Strike" :value="$os->atmStrike" />
                <x-market.field label="Max Pain" :value="$os->maxPain" />
                <x-market.field label="PCR" :value="$os->pcr" />
                <x-market.field label="ATM IV" :value="$os->atmIv" />
                <x-market.field label="IV Rank" :value="$os->ivRank" />
            </dl>
        </div>

        <div class="md:pl-6">
            <h3 class="mb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Writers</h3>
            <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                <x-market.field label="Call Wall" :value="$os->callWall" />
                <x-market.field label="Put Wall" :value="$os->putWall" />
                <x-market.field label="Defenders" :value="$os->defenders" />
                <x-market.field label="OI Migration" :value="$os->oiMigration" />
                <x-market.field label="Dealer Bias" :value="$os->dealerBias" />
            </dl>
        </div>
    </div>

    @if ($os->hasData)
        <p class="mt-2 border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
            Walls, max pain, PCR and migration are engine facts; ATM IV is solved from the ATM
            premium. IV Rank and Dealer Bias are not computed yet.
        </p>
    @endif
</x-market.panel>
