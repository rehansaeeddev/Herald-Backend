<?php

namespace Tests\Unit\WhatsApp;

use App\Services\WhatsApp\TemplateComponents;
use PHPUnit\Framework\TestCase;

class TemplateComponentsWriteTest extends TestCase
{
    public function test_to_positional_body_rewrites_named_variables_in_order(): void
    {
        $result = TemplateComponents::toPositionalBody(
            'Hi {{first_name}}, use {{discount_code}}',
            ['first_name' => 'Olivia', 'discount_code' => 'SAVE10'],
        );

        $this->assertSame('Hi {{1}}, use {{2}}', $result['text']);
        $this->assertSame(['Olivia', 'SAVE10'], $result['examples']);
    }

    public function test_to_positional_body_reuses_one_index_for_a_repeated_variable(): void
    {
        $result = TemplateComponents::toPositionalBody('Hi {{name}}, bye {{name}}');

        $this->assertSame('Hi {{1}}, bye {{1}}', $result['text']);
        $this->assertCount(1, $result['examples']);
    }

    public function test_to_positional_body_falls_back_to_sample_then_key(): void
    {
        $result = TemplateComponents::toPositionalBody('Hi {{first_name}} at {{unknown_var}}');

        // first_name has a built-in sample; unknown_var falls back to its own name.
        $this->assertSame(['Olivia', 'unknown_var'], $result['examples']);
    }

    public function test_build_components_positional_for_a_meta_submit(): void
    {
        $components = TemplateComponents::buildComponents([
            'body' => 'Hi {{first_name}}',
            'footer' => 'Aurora Skin',
            'buttons' => [
                ['type' => 'visit_website', 'text' => 'Shop', 'value' => 'https://x.co'],
                ['type' => 'copy_code', 'value' => 'SAVE10'],
                ['type' => 'quick_reply', 'text' => ''],   // blank → dropped
            ],
            'values' => ['first_name' => 'Olivia'],
        ], positional: true);

        $this->assertSame('BODY', $components[0]['type']);
        $this->assertSame('Hi {{1}}', $components[0]['text']);
        $this->assertSame([['Olivia']], $components[0]['example']['body_text']);
        $this->assertSame(['type' => 'FOOTER', 'text' => 'Aurora Skin'], $components[1]);

        $buttons = $components[2]['buttons'];
        $this->assertCount(2, $buttons);                       // blank quick_reply dropped
        $this->assertSame('URL', $buttons[0]['type']);
        $this->assertSame('https://x.co', $buttons[0]['url']);
        $this->assertSame('COPY_CODE', $buttons[1]['type']);
        $this->assertSame('SAVE10', $buttons[1]['example']);
    }

    public function test_build_components_keeps_named_variables_for_a_draft(): void
    {
        $components = TemplateComponents::buildComponents([
            'body' => 'Hi {{first_name}}',
            'values' => ['first_name' => 'Olivia'],
        ], positional: false);

        $this->assertSame('Hi {{first_name}}', $components[0]['text']);
    }

    public function test_params_complete_requires_every_needed_value(): void
    {
        $spec = [
            'header_format' => 'IMAGE',
            'header_has_var' => false,
            'body_vars' => ['1'],
            'buttons' => [['index' => 0, 'sub_type' => 'copy_code', 'needs_param' => 'coupon']],
        ];

        $this->assertFalse(TemplateComponents::paramsComplete($spec, ['body' => ['1' => 'x'], 'buttons' => [0 => 'C']]));  // no header_media
        $this->assertFalse(TemplateComponents::paramsComplete($spec, ['header_media' => 'u', 'buttons' => [0 => 'C']]));   // no body var
        $this->assertFalse(TemplateComponents::paramsComplete($spec, ['header_media' => 'u', 'body' => ['1' => 'x']]));    // no coupon
        $this->assertTrue(TemplateComponents::paramsComplete($spec, ['header_media' => 'u', 'body' => ['1' => 'x'], 'buttons' => [0 => 'C']]));
    }

    public function test_build_send_components_emits_only_what_the_template_needs(): void
    {
        $spec = [
            'header_format' => 'IMAGE',
            'header_has_var' => false,
            'body_vars' => ['1', '2'],
            'buttons' => [
                ['index' => 0, 'sub_type' => 'copy_code', 'needs_param' => 'coupon'],
                ['index' => 1, 'sub_type' => 'url', 'needs_param' => 'url_suffix'],
                ['index' => 2, 'sub_type' => 'quick_reply', 'needs_param' => null],   // no param → omitted
            ],
        ];

        $components = TemplateComponents::buildSendComponents($spec, [
            'header_media' => 'https://img.co/a.jpg',
            'body' => ['1' => 'Olivia', '2' => '#1042'],
            'buttons' => [0 => 'SAVE10', 1 => 'order/1042'],
        ]);

        $this->assertSame('header', $components[0]['type']);
        $this->assertSame('image', $components[0]['parameters'][0]['type']);
        $this->assertSame('https://img.co/a.jpg', $components[0]['parameters'][0]['image']['link']);

        $this->assertSame('body', $components[1]['type']);
        $this->assertSame('Olivia', $components[1]['parameters'][0]['text']);
        $this->assertSame('#1042', $components[1]['parameters'][1]['text']);

        $this->assertSame('button', $components[2]['type']);
        $this->assertSame('copy_code', $components[2]['sub_type']);
        $this->assertSame('0', $components[2]['index']);
        $this->assertSame('SAVE10', $components[2]['parameters'][0]['coupon_code']);

        $this->assertSame('url', $components[3]['sub_type']);
        $this->assertSame('order/1042', $components[3]['parameters'][0]['text']);
        // Only 4 components — the paramless quick_reply is not sent.
        $this->assertCount(4, $components);
    }
}
