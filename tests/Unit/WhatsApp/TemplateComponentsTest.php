<?php

namespace Tests\Unit\WhatsApp;

use App\Services\WhatsApp\TemplateComponents;
use PHPUnit\Framework\TestCase;

class TemplateComponentsTest extends TestCase
{
    public function test_extract_variables_dedupes_and_keeps_first_appearance_order(): void
    {
        $vars = TemplateComponents::extractVariables(
            'Hi {{first_name}}, your {{order_number}} ships to {{first_name}}.',
        );

        $this->assertSame(['first_name', 'order_number'], $vars);
    }

    public function test_extract_variables_reads_positional_tokens(): void
    {
        $this->assertSame(['1', '2'], TemplateComponents::extractVariables('Hi {{1}}, code {{2}}'));
    }

    public function test_reads_header_footer_and_buttons_from_components(): void
    {
        $components = [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{1}}'],
            ['type' => 'BODY', 'text' => 'Thanks {{1}}'],
            ['type' => 'FOOTER', 'text' => 'Aurora Skin'],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'Track', 'url' => 'https://x.co/{{1}}'],
                ['type' => 'PHONE_NUMBER', 'text' => 'Call us', 'phone_number' => '+123'],
                ['type' => 'COPY_CODE', 'example' => 'SAVE10'],
            ]],
        ];

        $this->assertSame(['format' => 'TEXT', 'text' => 'Order {{1}}'], TemplateComponents::header($components));
        $this->assertSame('Aurora Skin', TemplateComponents::footer($components));

        $buttons = TemplateComponents::buttons($components);
        $this->assertSame('visit_website', $buttons[0]['type']);
        $this->assertSame('https://x.co/{{1}}', $buttons[0]['value']);
        $this->assertSame('call', $buttons[1]['type']);
        $this->assertSame('copy_code', $buttons[2]['type']);
        $this->assertSame('SAVE10', $buttons[2]['value']);
    }

    public function test_media_header_has_no_text(): void
    {
        $header = TemplateComponents::header([['type' => 'HEADER', 'format' => 'IMAGE']]);

        $this->assertSame('IMAGE', $header['format']);
        $this->assertNull($header['text']);
    }

    public function test_sample_values_are_keyed_by_body_variable_token(): void
    {
        $components = [
            ['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}}', 'example' => ['body_text' => [['Olivia', '#1042']]]],
        ];

        $this->assertSame(['1' => 'Olivia', '2' => '#1042'], TemplateComponents::sampleValues($components));
    }

    public function test_send_spec_flags_each_param_the_template_needs(): void
    {
        $components = [
            ['type' => 'HEADER', 'format' => 'IMAGE'],
            ['type' => 'BODY', 'text' => 'Hi {{1}}, save with {{2}}'],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'URL', 'text' => 'Shop', 'url' => 'https://x.co/{{1}}'], // dynamic → needs a suffix
                ['type' => 'URL', 'text' => 'Home', 'url' => 'https://x.co'],       // static → no param
                ['type' => 'COPY_CODE', 'example' => 'SAVE10'],
                ['type' => 'QUICK_REPLY', 'text' => 'Stop'],
            ]],
        ];

        $spec = TemplateComponents::sendSpec($components);

        $this->assertSame('IMAGE', $spec['header_format']);
        $this->assertFalse($spec['header_has_var']);
        $this->assertSame(['1', '2'], $spec['body_vars']);
        $this->assertSame('url_suffix', $spec['buttons'][0]['needs_param']);
        $this->assertNull($spec['buttons'][1]['needs_param']);
        $this->assertSame('coupon', $spec['buttons'][2]['needs_param']);
        $this->assertNull($spec['buttons'][3]['needs_param']);
    }

    public function test_text_header_with_a_variable_is_flagged(): void
    {
        $spec = TemplateComponents::sendSpec([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hello {{1}}'],
            ['type' => 'BODY', 'text' => 'Body'],
        ]);

        $this->assertSame('TEXT', $spec['header_format']);
        $this->assertTrue($spec['header_has_var']);
    }

    public function test_category_mapping(): void
    {
        $this->assertSame('utility', TemplateComponents::categoryFromMeta('UTILITY'));
        $this->assertSame('authentication', TemplateComponents::categoryFromMeta('AUTHENTICATION'));
        $this->assertSame('marketing', TemplateComponents::categoryFromMeta('MARKETING'));
        $this->assertSame('marketing', TemplateComponents::categoryFromMeta('anything else'));
    }
}
