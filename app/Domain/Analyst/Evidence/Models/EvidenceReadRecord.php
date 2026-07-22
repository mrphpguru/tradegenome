<?php

namespace App\Domain\Analyst\Evidence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Persistence for one reading. Append-only by convention — nothing in the platform updates or
 * deletes a row here.
 */
class EvidenceReadRecord extends Model
{
    protected $table = 'evidence_reads';

    protected $fillable = [
        'user_id', 'subject_key', 'underlying', 'expiry_date', 'strike', 'right',
        'snapshot', 'evidence_version', 'signature_version', 'read_at',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'expiry_date' => 'date',
            'strike' => 'decimal:4',
            'read_at' => 'datetime',
        ];
    }
}
