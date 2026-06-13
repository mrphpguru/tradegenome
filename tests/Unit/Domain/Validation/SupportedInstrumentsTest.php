<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\ValueObjects\SupportedInstruments;
use Tests\TestCase;

class SupportedInstrumentsTest extends TestCase
{
    public function test_v1_scope_is_the_six_dataset_covered_instruments(): void
    {
        $this->assertCount(6, SupportedInstruments::all());
        $this->assertEqualsCanonicalizing(
            ['NIFTY', 'BANKNIFTY', 'FINNIFTY', 'SENSEX', 'CRUDEOIL', 'NATURALGAS'],
            SupportedInstruments::all(),
        );
    }

    public function test_supports_is_case_insensitive_and_rejects_uncovered(): void
    {
        $this->assertTrue(SupportedInstruments::supports('NIFTY'));
        $this->assertTrue(SupportedInstruments::supports('crudeoil')); // case-insensitive
        $this->assertFalse(SupportedInstruments::supports('RELIANCE')); // not covered in v1
    }
}
