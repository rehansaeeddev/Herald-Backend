<?php

namespace Tests\Feature\WhatsApp;

use App\Enums\TemplateStatus;
use App\Models\Shop;
use App\Models\Template;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Exceptions\NotATestNumber;
use App\Services\WhatsApp\Exceptions\TemplateNotApproved;
use App\Services\WhatsApp\Exceptions\TemplateParamsIncomplete;
use App\Services\WhatsApp\Exceptions\TemplateDeleteBlocked;
use App\Services\WhatsApp\Exceptions\TestSendThrottled;
use App\Services\WhatsApp\TemplateManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TemplateWriteTest extends TestCase
{
    use RefreshDatabase;

    private function connectedShop(string $waba = 'WABA1', array $testNumbers = []): Shop
    {
        $shop = Shop::factory()->create();
        // phone_number_id is unique — let the factory generate a distinct one so
        // two shops can share a WABA.
        WhatsappConnection::factory()->create([
            'shop_id' => $shop->id, 'status' => 'connected',
            'waba_id' => $waba, 'access_token' => 'TOK', 'test_numbers' => $testNumbers,
        ]);

        return $shop;
    }

    private function manager(): TemplateManager
    {
        return app(TemplateManager::class);
    }

    private function input(array $overrides = []): array
    {
        return array_merge([
            'name' => 'promo', 'category' => 'marketing', 'language' => 'en_US',
            'body' => 'Hi {{first_name}}, welcome', 'footer' => null, 'buttons' => [], 'values' => [],
        ], $overrides);
    }

    public function test_save_draft_creates_a_draft_row_without_calling_meta(): void
    {
        Http::fake();
        $shop = $this->connectedShop();

        $draft = $this->manager()->saveDraft($shop, $this->input());

        $this->assertSame(TemplateStatus::Draft, $draft->status);
        $this->assertNull($draft->meta_template_id);
        // Draft keeps NAMED variables (not rewritten to {{1}}).
        $this->assertSame('Hi {{first_name}}, welcome', $draft->components[0]['text']);
        Http::assertNothingSent();
    }

    public function test_submit_creates_on_meta_and_marks_in_review(): void
    {
        $shop = $this->connectedShop();
        $draft = Template::factory()->draft()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['id' => 'NEWMETA', 'status' => 'PENDING'])]);

        $result = $this->manager()->submit($shop, $draft, $this->input())->fresh();

        $this->assertSame(TemplateStatus::InReview, $result->status);
        $this->assertSame('NEWMETA', $result->meta_template_id);
        $this->assertSame('Hi {{1}}, welcome', $result->body);   // positional now
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/message_templates')
            && $r->method() === 'POST'
            && $r['name'] === 'promo'
            && $r['category'] === 'MARKETING');
    }

    public function test_submit_edits_an_existing_synced_template(): void
    {
        $shop = $this->connectedShop();
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US',
            'meta_template_id' => 'EXIST', 'status' => TemplateStatus::Approved,
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/*' => Http::response(['success' => true])]);

        $result = $this->manager()->submit($shop, $tpl, $this->input(['category' => 'utility']))->fresh();

        $this->assertSame(TemplateStatus::InReview, $result->status);
        $this->assertSame('EXIST', $result->meta_template_id);   // unchanged
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/EXIST')
            && $r->method() === 'POST'
            && $r['category'] === 'UTILITY');
    }

    public function test_editing_a_synced_template_keeps_its_existing_header(): void
    {
        // A synced template with an image header. The editor doesn't carry the
        // header field, so an edit must NOT strip it (silent data loss otherwise).
        $shop = $this->connectedShop();
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US',
            'meta_template_id' => 'EXIST', 'status' => TemplateStatus::Approved,
            'components' => [
                ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['h1']]],
                ['type' => 'BODY', 'text' => 'Old body {{1}}', 'example' => ['body_text' => [['Ada']]]],
            ],
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/*' => Http::response(['success' => true])]);

        $this->manager()->submit($shop, $tpl, $this->input(['body' => 'Fresh body text with no header field']));

        $header = collect($tpl->fresh()->components)->firstWhere('type', 'HEADER');
        $this->assertNotNull($header, 'The image header must survive an edit.');
        $this->assertSame('IMAGE', $header['format']);

        // …and it's actually sent to Meta on the edit, not just kept locally.
        Http::assertSent(fn (Request $r) => collect($r['components'] ?? [])->contains(fn ($c) => ($c['type'] ?? '') === 'HEADER'));
    }

    public function test_delete_removes_a_draft_without_calling_meta(): void
    {
        Http::fake();
        $shop = $this->connectedShop();
        $draft = Template::factory()->draft()->create(['shop_id' => $shop->id]);

        $this->manager()->delete($shop, $draft);

        $this->assertModelMissing($draft);
        Http::assertNothingSent();
    }

    public function test_delete_synced_template_calls_meta_and_drops_the_row(): void
    {
        $shop = $this->connectedShop();
        $tpl = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['success' => true])]);

        $this->manager()->delete($shop, $tpl);

        $this->assertModelMissing($tpl);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'name=promo'));
    }

    public function test_delete_removes_every_language_of_the_name(): void
    {
        $shop = $this->connectedShop();
        // Meta deletes by name — every language goes at once, so the local rows must too.
        $en = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M_EN']);
        $ur = Template::factory()->create(['shop_id' => $shop->id, 'name' => 'promo', 'language' => 'ur', 'meta_template_id' => 'M_UR']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['success' => true])]);

        $this->manager()->delete($shop, $en);

        $this->assertModelMissing($en);
        $this->assertModelMissing($ur);   // the other language is gone too
    }

    public function test_delete_is_blocked_when_another_shop_shares_the_template(): void
    {
        $shopA = $this->connectedShop('SHARED');
        $shopB = $this->connectedShop('SHARED');
        $a = Template::factory()->create(['shop_id' => $shopA->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Template::factory()->create(['shop_id' => $shopB->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Http::fake();

        try {
            $this->manager()->delete($shopA, $a);
            $this->fail('Expected TemplateDeleteBlocked.');
        } catch (TemplateDeleteBlocked $e) {
            $shared = collect($e->warnings)->firstWhere('code', 'template_shared');
            $this->assertNotNull($shared);
            $this->assertContains($shopB->domain, $shared['shops']);
        }

        $this->assertModelExists($a);       // nothing deleted
        Http::assertNothingSent();          // no Meta call
    }

    public function test_delete_shared_with_confirm_removes_every_sharing_shops_row(): void
    {
        $shopA = $this->connectedShop('SHARED');
        $shopB = $this->connectedShop('SHARED');
        $a = Template::factory()->create(['shop_id' => $shopA->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        $b = Template::factory()->create(['shop_id' => $shopB->id, 'name' => 'promo', 'language' => 'en_US', 'meta_template_id' => 'M1']);
        Http::fake(['https://graph.facebook.com/v26.0/*/message_templates*' => Http::response(['success' => true])]);

        $this->manager()->delete($shopA, $a, confirm: true);

        $this->assertModelMissing($a);
        $this->assertModelMissing($b);      // removed on Meta for the whole account
    }

    public function test_test_send_delivers_an_approved_template(): void
    {
        $shop = $this->connectedShop('WABA1', ['923001234567']);
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'name' => 'promo', 'language' => 'en_US', 'status' => TemplateStatus::Approved,
            'body' => 'Hi {{1}}', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}', 'example' => ['body_text' => [['Olivia']]]]],
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        $wamid = $this->manager()->testSend($shop, $tpl, ['to' => '+923001234567', 'body' => ['1' => 'Ali']]);

        $this->assertSame('wamid.SENT', $wamid);
        $this->assertSame(1, $tpl->fresh()->sends_count);
        $this->assertNotNull($tpl->fresh()->last_used_at);

        // The send is audited.
        $this->assertDatabaseHas('activity_events', ['shop_id' => $shop->id, 'category' => 'system']);
        $event = $shop->activityEvents()->latest('id')->first();
        $this->assertSame('template_test_send', $event->meta['type']);
        // Recipient is masked — the full number is never stored in the audit log.
        $this->assertSame('923•••4567', $event->meta['to']);
        $this->assertStringNotContainsString('923001234567', json_encode($event->meta));
    }

    public function test_test_send_refuses_a_number_not_in_the_saved_list(): void
    {
        Http::fake();
        $shop = $this->connectedShop('WABA1', ['923009999999']);   // a different saved number
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'status' => TemplateStatus::Approved,
            'body' => 'Hi {{1}}', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);

        $this->expectException(NotATestNumber::class);
        $this->manager()->testSend($shop, $tpl, ['to' => '+923001234567', 'body' => ['1' => 'Ali']]);
    }

    public function test_test_send_is_rate_limited_per_shop(): void
    {
        $shop = $this->connectedShop('WABA1', ['923001234567']);
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'status' => TemplateStatus::Approved,
            'body' => 'Hi {{1}}', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);
        Http::fake(['https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid.X']]])]);

        // 10 sends are allowed; the 11th is throttled.
        for ($i = 0; $i < 10; $i++) {
            $this->manager()->testSend($shop, $tpl, ['to' => '+923001234567', 'body' => ['1' => 'Ali']]);
        }

        $this->expectException(TestSendThrottled::class);
        $this->manager()->testSend($shop, $tpl, ['to' => '+923001234567', 'body' => ['1' => 'Ali']]);
    }

    public function test_test_send_refuses_an_unapproved_template(): void
    {
        Http::fake();
        $shop = $this->connectedShop();
        $draft = Template::factory()->draft()->create(['shop_id' => $shop->id]);

        $this->expectException(TemplateNotApproved::class);
        $this->manager()->testSend($shop, $draft, ['to' => '+923001234567']);
    }

    public function test_test_send_requires_complete_params(): void
    {
        Http::fake();
        $shop = $this->connectedShop();
        $tpl = Template::factory()->create([
            'shop_id' => $shop->id, 'status' => TemplateStatus::Approved,
            'body' => 'Hi {{1}}', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);

        $this->expectException(TemplateParamsIncomplete::class);
        $this->manager()->testSend($shop, $tpl, ['to' => '+923001234567']);   // missing body {{1}}
    }
}
