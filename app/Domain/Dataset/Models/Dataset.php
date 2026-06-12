<?php

namespace App\Domain\Dataset\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A catalog registry row (Dataset Explorer context, Phase 2). A derived artifact —
 * written only by the DatasetRegistrar from a scan, never hand-edited. Indexes real
 * MD-2/3 storage; holds no market data itself, only the coverage/health summary.
 */
class Dataset extends Model
{
    protected $fillable = [
        'kind', 'instrument', 'source', 'granularity', 'segment',
        'coverage_start', 'coverage_end', 'point_count', 'expected_points',
        'completeness', 'gap_count', 'health', 'storage_ref', 'schema_version',
        'metadata_json', 'last_refreshed_at',
    ];

    protected function casts(): array
    {
        return [
            'coverage_start'    => 'datetime',
            'coverage_end'      => 'datetime',
            'point_count'       => 'integer',
            'expected_points'   => 'integer',
            'completeness'      => 'decimal:2',
            'gap_count'         => 'integer',
            'schema_version'    => 'integer',
            'metadata_json'     => 'array',
            'last_refreshed_at' => 'datetime',
        ];
    }
}
