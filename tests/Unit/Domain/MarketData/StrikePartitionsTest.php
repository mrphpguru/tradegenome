<?php

namespace Tests\Unit\Domain\MarketData;

use App\Domain\MarketData\Retention\StrikePartitions;
use PHPUnit\Framework\TestCase;

class StrikePartitionsTest extends TestCase
{
    public function test_each_finished_month_ends_where_the_next_begins_and_the_open_month_is_pmax(): void
    {
        $this->assertSame(
            'PARTITION BY RANGE (id) (PARTITION p202609 VALUES LESS THAN (500), PARTITION p202610 VALUES LESS THAN (900), '
            .'PARTITION pmax VALUES LESS THAN MAXVALUE)',
            StrikePartitions::plan(['202609' => 1, '202610' => 500, '202611' => 900]));
    }

    public function test_an_empty_table_is_one_open_partition(): void
    {
        $this->assertSame('PARTITION BY RANGE (id) (PARTITION pmax VALUES LESS THAN MAXVALUE)', StrikePartitions::plan(['202611' => 1]));
    }
}
