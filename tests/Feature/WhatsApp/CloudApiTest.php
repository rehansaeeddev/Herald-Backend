<?php

namespace Tests\Feature\WhatsApp;

use App\Models\WhatsappConnection;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\DownloadedMedia;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use App\Services\WhatsApp\MediaType;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class CloudApiTest extends TestCase
{
    private const MESSAGES_URL = 'https://graph.facebook.com/v26.0/PHONE_ID/messages';

    private function api(): CloudApi
    {
        return new CloudApi;
    }

    /** A non-persisted connection (the client never needs the DB). */
    private function connection(array $overrides = []): WhatsappConnection
    {
        return new WhatsappConnection(array_merge([
            'status' => 'connected',
            'phone_number_id' => 'PHONE_ID',
            'access_token' => 'TEST_TOKEN',
        ], $overrides));
    }

    // ---- request shape, one per method -----------------------------------

    public function test_send_text_posts_expected_body(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEXT']]])]);

        $wamid = $this->api()->sendText($this->connection(), '923001234456', 'Hello there', true);

        $this->assertSame('wamid.TEXT', $wamid);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === self::MESSAGES_URL
            && $r->hasHeader('Authorization', 'Bearer TEST_TOKEN')
            && $r['messaging_product'] === 'whatsapp'
            && $r['to'] === '923001234456'
            && $r['type'] === 'text'
            && $r['text']['body'] === 'Hello there'
            && $r['text']['preview_url'] === true);
    }

    public function test_send_template_posts_expected_body(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TPL']]])]);

        $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ali']]]];
        $wamid = $this->api()->sendTemplate($this->connection(), '923001234456', 'order_update', 'en_US', $components);

        $this->assertSame('wamid.TPL', $wamid);
        Http::assertSent(fn (Request $r) => $r['type'] === 'template'
            && $r['template']['name'] === 'order_update'
            && $r['template']['language']['code'] === 'en_US'
            && $r['template']['components'] === $components);
    }

    public function test_send_media_posts_expected_body(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.IMG']]])]);

        $wamid = $this->api()->sendMedia($this->connection(), '923001234456', MediaType::Image, ['id' => 'MEDIA_1'], 'nice pic');

        $this->assertSame('wamid.IMG', $wamid);
        Http::assertSent(fn (Request $r) => $r['type'] === 'image'
            && $r['image']['id'] === 'MEDIA_1'
            && $r['image']['caption'] === 'nice pic');
    }

    public function test_mark_read_posts_status_read(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['success' => true])]);

        $this->api()->markRead($this->connection(), 'wamid.INBOUND');

        Http::assertSent(fn (Request $r) => $r->url() === self::MESSAGES_URL
            && $r['messaging_product'] === 'whatsapp'
            && $r['status'] === 'read'
            && $r['message_id'] === 'wamid.INBOUND');
    }

    public function test_upload_media_posts_multipart_and_returns_id(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['id' => 'MEDIA_UP'])]);

        $id = $this->api()->uploadMedia($this->connection(), 'the-bytes', 'photo.jpg', 'image/jpeg');

        $this->assertSame('MEDIA_UP', $id);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://graph.facebook.com/v26.0/PHONE_ID/media'
            && $r->isMultipart()
            && $r->hasHeader('Authorization', 'Bearer TEST_TOKEN')
            && collect($r->data())->pluck('name')->contains('file'));
    }

    public function test_download_media_verifies_sha_and_returns_dto(): void
    {
        $bytes = 'the-media-bytes';
        $sha = hash('sha256', $bytes);
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/m/MEDIA_ID',
                'mime_type' => 'image/png',
                'sha256' => $sha,
                'file_size' => strlen($bytes),
            ]),
            'https://lookaside.fbsbx.com/*' => Http::response($bytes, 200),
        ]);

        $media = $this->api()->downloadMedia($this->connection(), 'MEDIA_ID');

        $this->assertInstanceOf(DownloadedMedia::class, $media);
        $this->assertSame($bytes, $media->contents);
        $this->assertSame('image/png', $media->mimeType);
        $this->assertSame($sha, $media->sha256);
        $this->assertSame(strlen($bytes), $media->sizeBytes);

        // Metadata request carried ?phone_number_id=.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v26.0/MEDIA_ID')
            && str_contains($r->url(), 'phone_number_id=PHONE_ID'));
    }

    // ---- error mapping ----------------------------------------------------

    public function test_error_code_190_maps_to_reauth_required(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response([
            'error' => ['message' => 'Invalid OAuth access token', 'code' => 190, 'fbtrace_id' => 'TRACE1'],
        ], 401)]);

        try {
            $this->api()->sendText($this->connection(), '923001234456', 'hi');
            $this->fail('expected WhatsAppReauthRequired');
        } catch (WhatsAppReauthRequired $e) {
            $this->assertSame(190, $e->metaCode);
            $this->assertSame(401, $e->httpStatus);
            $this->assertSame('TRACE1', $e->fbtraceId);
        }
    }

    public function test_error_code_0_maps_to_reauth_regardless_of_http_status(): void
    {
        // HTTP 200 but Meta error code 0 — must still be reauth.
        Http::fake(['https://graph.facebook.com/*' => Http::response([
            'error' => ['message' => 'Unknown error', 'code' => 0],
        ], 200)]);

        $this->expectException(WhatsAppReauthRequired::class);
        $this->api()->sendText($this->connection(), '923001234456', 'hi');
    }

    public function test_error_code_131047_flags_window_closed(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response([
            'error' => ['message' => 'Re-engagement message', 'code' => 131047, 'error_data' => ['details' => 'window closed']],
        ], 400)]);

        try {
            $this->api()->sendText($this->connection(), '923001234456', 'hi');
            $this->fail('expected WhatsAppApiException');
        } catch (WhatsAppApiException $e) {
            $this->assertTrue($e->isWindowClosed());
            $this->assertFalse($e->isRateLimited());
            $this->assertSame(131047, $e->metaCode);
            $this->assertSame('window closed', $e->details);
        }
    }

    public function test_error_code_130429_flags_rate_limited(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response([
            'error' => ['message' => 'Rate limit hit', 'code' => 130429],
        ], 429)]);

        try {
            $this->api()->sendText($this->connection(), '923001234456', 'hi');
            $this->fail('expected WhatsAppApiException');
        } catch (WhatsAppApiException $e) {
            $this->assertTrue($e->isRateLimited());
            $this->assertFalse($e->isWindowClosed());
        }
    }

    // ---- guards, retry, integrity ----------------------------------------

    public function test_not_connected_guard_throws_before_any_http_call(): void
    {
        Http::fake();

        foreach ([
            ['status' => 'disconnected'],
            ['access_token' => ''],
            ['phone_number_id' => ''],
        ] as $broken) {
            $threw = false;
            try {
                $this->api()->sendText($this->connection($broken), '923001234456', 'hi');
            } catch (WhatsAppNotConnected) {
                $threw = true;
            }
            $this->assertTrue($threw, 'expected WhatsAppNotConnected for '.json_encode($broken));
        }

        Http::assertNothingSent();
    }

    public function test_send_media_document_requires_filename(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->api()->sendMedia($this->connection(), '923001234456', MediaType::Document, ['id' => 'DOC_1']);
    }

    public function test_send_media_audio_rejects_caption(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->api()->sendMedia($this->connection(), '923001234456', MediaType::Audio, ['id' => 'AUD_1'], 'no captions');
    }

    public function test_download_media_retries_once_on_404_with_fresh_url(): void
    {
        $bytes = 'fresh-bytes';
        $sha = hash('sha256', $bytes);
        Http::fake([
            'https://graph.facebook.com/*' => Http::sequence()
                ->push(['url' => 'https://lookaside.fbsbx.com/stale', 'mime_type' => 'image/png', 'sha256' => $sha, 'file_size' => strlen($bytes)])
                ->push(['url' => 'https://lookaside.fbsbx.com/fresh', 'mime_type' => 'image/png', 'sha256' => $sha, 'file_size' => strlen($bytes)]),
            'https://lookaside.fbsbx.com/stale' => Http::response('', 404),
            'https://lookaside.fbsbx.com/fresh' => Http::response($bytes, 200),
        ]);

        $media = $this->api()->downloadMedia($this->connection(), 'MEDIA_ID');

        $this->assertSame($bytes, $media->contents);
        // metadata x2 (initial + refetch) + binary x2 (stale 404 + fresh 200)
        Http::assertSentCount(4);
    }

    public function test_download_media_sha256_mismatch_throws(): void
    {
        $bytes = 'actual-bytes';
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/m/X',
                'mime_type' => 'image/png',
                'sha256' => hash('sha256', 'SOMETHING-ELSE'),
                'file_size' => strlen($bytes),
            ]),
            'https://lookaside.fbsbx.com/*' => Http::response($bytes, 200),
        ]);

        $this->expectException(WhatsAppApiException::class);
        $this->expectExceptionMessage('sha256');
        $this->api()->downloadMedia($this->connection(), 'X');
    }
}
