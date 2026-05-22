<?php

namespace App\Domain\Seeds\Models;

use Illuminate\Database\Eloquent\Model;

class SeedProvenance extends Model
{
    protected $table = 'seed_provenance';

    protected $fillable = [
        'entity_type',
        'entity_id',
        'seed_source',
        'seed_persona',
        'seed_scenario',
        'seed_version',
        'payload',
        'seeded_at',
    ];

    protected function casts(): array
    {
        return [
            'payload'   => 'array',
            'seeded_at' => 'datetime',
        ];
    }
}
