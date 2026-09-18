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

    // ---- Write side: our editor input → Meta's components (item 22b) ---------

    /** Default example value Meta reviews a variable with when none is given. */
    private const SAMPLE_VALUES = [
        'first_name' => 'Olivia',
        'product_name' => 'Overnight Serum',
        'discount_value' => '10%',
        'discount_code' => 'COMEBACK10',
        'order_number' => '#1042',
        'order_total' => 'PKR 3,890',
        'cart_items' => 'Canvas Tote',
        'cart_total' => 'PKR 2,600',
        'delivery_date' => 'Sep 18',
        'tracking_number' => 'TRK123456',
        'shop_name' => 'our store',
    ];

    public static function sampleValueFor(string $key): string
    {
        return self::SAMPLE_VALUES[strtolower($key)] ?? '';
    }

    /**
     * Meta wants POSITIONAL {{1}} variables on submit. Rewrite our named body and
     * collect the example values in the same order.
     *
     * @param  array<string, string>  $values
     * @return array{text: string, examples: array<int, string>}
     */
    public static function toPositionalBody(string $body, array $values = []): array
    {
        $vars = self::extractVariables($body);

        $text = $body;
        foreach ($vars as $i => $key) {
            $text = preg_replace('/\{\{\s*'.preg_quote($key, '/').'\s*\}\}/i', '{{'.($i + 1).'}}', $text);
        }

        return ['text' => $text, 'examples' => self::exampleValues($vars, $values)];
    }

    /**
     * @param  array<int, string>  $vars
     * @param  array<string, string>  $values
     * @return array<int, string>
     */
    private static function exampleValues(array $vars, array $values): array
    {
        return array_map(function (string $key) use ($values): string {
            $value = $values[$key] ?? self::sampleValueFor($key);

            return $value !== '' ? $value : $key;
        }, $vars);
    }

    /**
     * Build Meta's components from our editor input.
     *
     * @param  array{body: string, footer?: ?string, buttons?: array<int, array{type: string, text?: string, value?: ?string}>, values?: array<string, string>}  $input
     * @param  bool  $positional  true for a Meta submit ({{1}}); false to keep named {{vars}} for a local draft
     * @return array<int, array<string, mixed>>
     */
    public static function buildComponents(array $input, bool $positional, ?array $header = null): array
    {
        $body = (string) ($input['body'] ?? '');
        $values = (array) ($input['values'] ?? []);

        if ($positional) {
            $built = self::toPositionalBody($body, $values);
            $bodyText = $built['text'];
            $examples = $built['examples'];
        } else {
            $bodyText = $body;
            $examples = self::exampleValues(self::extractVariables($body), $values);
        }

        $body = [
            'type' => 'BODY',
            'text' => $bodyText,
        ];
        if ($examples !== []) {
            $body['example'] = ['body_text' => [$examples]];
        }
        $components = [$body];

        $footer = trim((string) ($input['footer'] ?? ''));
        if ($footer !== '') {
            $components[] = ['type' => 'FOOTER', 'text' => $footer];
        }

        $buttons = [];
        foreach ((array) ($input['buttons'] ?? []) as $button) {
            $type = (string) ($button['type'] ?? '');
            $text = trim((string) ($button['text'] ?? ''));
            // Skip blank buttons, except copy_code which has a fixed label.
            if ($text === '' && $type !== 'copy_code') {
                continue;
            }
            $buttons[] = self::toMetaButton($type, $text, $button['value'] ?? null);
        }
        if ($buttons !== []) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        // The editor doesn't author headers, so its input never carries one.
        // Preserve an existing template's HEADER (Meta wants it first) — without
        // this, editing a synced template silently strips its image/text header.
        if ($header !== null) {
            array_unshift($components, $header);
        }

        return $components;
    }

    /** @return array<string, mixed> */
    private static function toMetaButton(string $type, string $text, ?string $value): array
    {
        return match ($type) {
            'visit_website' => ['type' => 'URL', 'text' => $text, 'url' => $value ?: 'https://example.com'],
            'call' => ['type' => 'PHONE_NUMBER', 'text' => $text, 'phone_number' => (string) $value],
            // COPY_CODE has a fixed label (no text) and a sample coupon.
            'copy_code' => ['type' => 'COPY_CODE', 'example' => $value ?: 'SAVE10'],
            default => ['type' => 'QUICK_REPLY', 'text' => $text],
        };
    }

    // ---- Send side: send_spec + caller params → send components (item 22b) --

    /**
     * True when every param the template's send_spec requires has a value.
     *
     * @param  array<string, mixed>  $spec  a send_spec from sendSpec()
     * @param  array{header_media?: string, header_text?: string, body?: array<string, string>, buttons?: array<int|string, string>}  $params
     */
    public static function paramsComplete(array $spec, array $params): bool
    {
        $headerFormat = (string) ($spec['header_format'] ?? 'NONE');
        if (in_array($headerFormat, ['IMAGE', 'VIDEO', 'DOCUMENT'], true) && trim((string) ($params['header_media'] ?? '')) === '') {
            return false;
        }
        if (($spec['header_has_var'] ?? false) && trim((string) ($params['header_text'] ?? '')) === '') {
            return false;
        }
        foreach ($spec['body_vars'] ?? [] as $var) {
            if (trim((string) (($params['body'] ?? [])[$var] ?? '')) === '') {
                return false;
            }
        }
        foreach ($spec['buttons'] ?? [] as $button) {
            if ($button['needs_param'] !== null && trim((string) (($params['buttons'] ?? [])[$button['index']] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Build the `components` array for CloudApi::sendTemplate from a send_spec and
     * the caller's params. Only emits what the template actually needs, so we
     * never send params that don't match its structure (Meta error 132012).
     *
     * @param  array<string, mixed>  $spec
     * @param  array{header_media?: string, header_text?: string, body?: array<string, string>, buttons?: array<int|string, string>}  $params
     * @return array<int, array<string, mixed>>
     */
    public static function buildSendComponents(array $spec, array $params): array
    {
        $components = [];

        $headerFormat = (string) ($spec['header_format'] ?? 'NONE');
        if (in_array($headerFormat, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $type = strtolower($headerFormat);
            $components[] = ['type' => 'header', 'parameters' => [
                ['type' => $type, $type => ['link' => (string) ($params['header_media'] ?? '')]],
            ]];
        } elseif ($headerFormat === 'TEXT' && ($spec['header_has_var'] ?? false)) {
            $components[] = ['type' => 'header', 'parameters' => [
                ['type' => 'text', 'text' => (string) ($params['header_text'] ?? '')],
            ]];
        }

        $bodyVars = $spec['body_vars'] ?? [];
        if ($bodyVars !== []) {
            $components[] = ['type' => 'body', 'parameters' => array_map(
                fn (string $var): array => ['type' => 'text', 'text' => (string) (($params['body'] ?? [])[$var] ?? '')],
                $bodyVars,
            )];
        }

        foreach ($spec['buttons'] ?? [] as $button) {
            $value = (string) (($params['buttons'] ?? [])[$button['index']] ?? '');
            if ($button['needs_param'] === 'coupon') {
                $components[] = ['type' => 'button', 'sub_type' => 'copy_code', 'index' => (string) $button['index'],
                    'parameters' => [['type' => 'coupon_code', 'coupon_code' => $value]]];
            } elseif ($button['needs_param'] === 'url_suffix') {
                $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $button['index'],
                    'parameters' => [['type' => 'text', 'text' => $value]]];
            }
        }

        return $components;
    }
}
