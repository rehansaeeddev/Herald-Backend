<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationStep extends Model
{
    use HasFactory;

    /** automation_id is intentionally excluded — create via $automation->steps(). */
    protected $fillable = [
        'position',
        'template_name',
        'delay_minutes',
        'body',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'delay_minutes' => 'integer',
        ];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }
}
