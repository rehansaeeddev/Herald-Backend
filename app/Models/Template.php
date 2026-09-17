<?php

namespace App\Models;

use App\Enums\TemplateStatus;
use App\Services\WhatsApp\TemplateComponents;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Template extends Model
{
    use HasFactory;

    /** shop_id is intentionally excluded — create via $shop->templates(). */
    protected $fillable = [
        'name',
        'category',
        'language',
        'status',
        'body',
        'components',
        'meta_template_id',
        'rejection_reason',
        'sends_count',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => TemplateStatus::class,
            'components' => 'array',
            'sends_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    // ---- Structure read from `components` (Meta's canonical shape) -----------

    /** @return array{format: string, text: ?string} */
    protected function header(): Attribute
    {
        return Attribute::get(fn (): array => TemplateComponents::header($this->components ?? []));
    }

    protected function footer(): Attribute
    {
        return Attribute::get(fn (): ?string => TemplateComponents::footer($this->components ?? []));
    }

    /** @return Attribute<array<int, array{type: string, text: string, value: ?string}>, never> */
    protected function buttons(): Attribute
    {
        return Attribute::get(fn (): array => TemplateComponents::buttons($this->components ?? []));
    }

    /** @return Attribute<array<int, string>, never> */
    protected function bodyVariables(): Attribute
    {
        return Attribute::get(fn (): array => TemplateComponents::extractVariables((string) $this->body));
    }

    /** @return Attribute<array<string, string>, never> */
    protected function sampleValues(): Attribute
    {
        return Attribute::get(fn (): array => TemplateComponents::sampleValues($this->components ?? []));
    }

    /** What a send needs (header/body/button params) — computed from components. */
    protected function sendSpec(): Attribute
    {
        return Attribute::get(fn (): array => TemplateComponents::sendSpec($this->components ?? []));
    }

    protected function isDraft(): Attribute
    {
        return Attribute::get(fn (): bool => $this->status === TemplateStatus::Draft);
    }

    protected function canSend(): Attribute
    {
        return Attribute::get(fn (): bool => $this->status?->canSend() ?? false);
    }
}
