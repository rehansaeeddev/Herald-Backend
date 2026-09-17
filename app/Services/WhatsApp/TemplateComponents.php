<?php

namespace App\Services\WhatsApp;

/**
 * Pure helpers for reading Meta's `components` array. No I/O, no models — just
 * the parsing that turns Meta's template structure into the shapes our API and
 * the eventual editor need. Mirrors the Node app's toTemplate() mapping.
 *
 * Meta's components look like:
 *   [
 *     {type: HEADER, format: TEXT|IMAGE|VIDEO|DOCUMENT, text?, example?},
 *     {type: BODY,   text, example: {body_text: [[ex1, ex2, ...]]}},
 *     {type: FOOTER, text},
 *     {type: BUTTONS, buttons: [{type: URL|PHONE_NUMBER|QUICK_REPLY|COPY_CODE, ...}]},
 *   ]
 *
 * Body variables are POSITIONAL ({{1}}, {{2}}) on synced templates and NAMED
 * ({{first_name}}) on local drafts; extractVariables() handles both.
 */
class TemplateComponents
{
    /** The four button kinds the editor supports, keyed by Meta's type. */
    private const BUTTON_TYPES = [
        'URL' => 'visit_website',
        'PHONE_NUMBER' => 'call',
        'COPY_CODE' => 'copy_code',
        'QUICK_REPLY' => 'quick_reply',
    ];

    /** Unique {{variable}} tokens in the order they first appear. */
    public static function extractVariables(string $body): array
    {
        preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', $body, $matches);

        $out = [];
        foreach ($matches[1] as $token) {
            $key = strtolower($token);
            if (! in_array($key, $out, true)) {
                $out[] = $key;
            }
        }

        return $out;
    }

    /** @param  array<int, array<string, mixed>>  $components */
    public static function find(array $components, string $type): ?array
    {
        foreach ($components as $component) {
            if (strtoupper((string) ($component['type'] ?? '')) === $type) {
                return $component;
            }
        }

        return null;
    }

    /** @param  array<int, array<string, mixed>>  $components */
    public static function bodyText(array $components): string
    {
        return (string) (self::find($components, 'BODY')['text'] ?? '');
    }

    /** @param  array<int, array<string, mixed>>  $components */
    public static function footer(array $components): ?string
    {
        $text = self::find($components, 'FOOTER')['text'] ?? null;

        return ($text !== null && $text !== '') ? (string) $text : null;
    }

    /**
     * Header as {format, text}. Media headers carry no text; a text header may
     * contain a {{var}}.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array{format: string, text: ?string}
     */
    public static function header(array $components): array
    {
        $header = self::find($components, 'HEADER');
        $format = strtoupper((string) ($header['format'] ?? 'NONE'));
        if (! in_array($format, ['TEXT', 'IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $format = 'NONE';
        }

        return [
            'format' => $format,
            'text' => $format === 'TEXT' ? ($header['text'] ?? null) : null,
        ];
    }

    /**
     * Normalised button specs: [{type, text, value}]. `value` is the URL, phone
     * number, or coupon example depending on the kind.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<int, array{type: string, text: string, value: ?string}>
     */
    public static function buttons(array $components): array
    {
        $buttons = self::find($components, 'BUTTONS')['buttons'] ?? [];

        return array_map(fn (array $b): array => [
            'type' => self::mapButtonType((string) ($b['type'] ?? '')),
            'text' => (string) ($b['text'] ?? ''),
            'value' => $b['url'] ?? $b['phone_number'] ?? $b['example'] ?? null,
        ], $buttons);
    }

    public static function mapButtonType(string $metaType): string
    {
        return self::BUTTON_TYPES[strtoupper($metaType)] ?? 'quick_reply';
    }

    /**
     * Example values Meta reviews the template with, keyed by body-variable token
     * (positional "1","2",… on synced templates) so they line up with bodyVars.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<string, string>
     */
    public static function sampleValues(array $components): array
    {
        $body = self::bodyText($components);
        $vars = self::extractVariables($body);
        $examples = self::find($components, 'BODY')['example']['body_text'][0] ?? [];

        $values = [];
        foreach ($vars as $i => $token) {
            if (isset($examples[$i])) {
                $values[$token] = (string) $examples[$i];
            }
        }

        return $values;
    }

    /**
     * Exactly what a SEND needs — drives the param inputs and prevents Meta error
     * 132012 (params that don't match the template's structure).
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array{
     *     header_format: string,
     *     header_has_var: bool,
     *     body_vars: array<int, string>,
     *     buttons: array<int, array{index: int, sub_type: string, needs_param: ?string}>
     * }
     */
    public static function sendSpec(array $components): array
    {
        $header = self::header($components);
        $metaButtons = self::find($components, 'BUTTONS')['buttons'] ?? [];

        $buttons = [];
        foreach ($metaButtons as $i => $b) {
            $type = strtoupper((string) ($b['type'] ?? ''));
            $buttons[] = [
                'index' => $i,
                'sub_type' => match ($type) {
                    'COPY_CODE' => 'copy_code',
                    'URL' => 'url',
                    'PHONE_NUMBER' => 'phone_number',
                    default => 'quick_reply',
                },
                'needs_param' => match (true) {
                    $type === 'COPY_CODE' => 'coupon',
                    // A URL button only needs a param when its URL is dynamic ({{1}}).
                    $type === 'URL' && str_contains((string) ($b['url'] ?? ''), '{{') => 'url_suffix',
                    default => null,
                },
            ];
        }

        return [
            'header_format' => $header['format'],
            'header_has_var' => $header['format'] === 'TEXT' && str_contains((string) $header['text'], '{{'),
            'body_vars' => self::extractVariables(self::bodyText($components)),
            'buttons' => $buttons,
        ];
    }

    /** Meta category (UTILITY / MARKETING / AUTHENTICATION) → our lowercase form. */
    public static function categoryFromMeta(string $category): string
    {
        return match (strtoupper(trim($category))) {
            'UTILITY' => 'utility',
            'AUTHENTICATION' => 'authentication',
            default => 'marketing',
        };
    }
}
