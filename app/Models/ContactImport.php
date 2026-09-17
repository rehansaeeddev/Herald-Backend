<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactImport extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->contactImports(). */
    protected $fillable = [
        'status',
        'total_rows',
        'processed_rows',
        'added',
        'updated',
        'skipped',
        'subscribed',
        'report',
        'error',
        'confirm_consent',
        'consent_confirmed_by',
        'consent_confirmed_at',
        'file_path',
        'original_filename',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'processed_rows' => 'integer',
            'added' => 'integer',
            'updated' => 'integer',
            'skipped' => 'integer',
            'subscribed' => 'integer',
            'report' => 'array',
            'confirm_consent' => 'boolean',
            'consent_confirmed_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
