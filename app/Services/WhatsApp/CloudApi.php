<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Concerns\InteractsWithGraphApi;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/** WhatsApp Cloud API client — outbound messages and media for one connection. */
final class CloudApi
{
    use InteractsWithGraphApi;

    public function sendText(WhatsappConnection $connection, string $to, string $body, bool $previewUrl = false): string
    {
        return $this->postMessage($connection, [
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => $previewUrl, 'body' => $body],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    public function sendTemplate(WhatsappConnection $connection, string $to, string $name, string $language, array $components = []): string
    {
        $template = ['name' => $name, 'language' => ['code' => $language]];

        if ($components !== []) {
            $template['components'] = $components;
        }

        return $this->postMessage($connection, [
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /**
     * @param  array{id?: string, link?: string}  $media
     */
    public function sendMedia(
        WhatsappConnection $connection,
        string $to,
        MediaType $type,
        array $media,
        ?string $caption = null,
        ?string $filename = null,
    ): string {
        if (! isset($media['id']) && ! isset($media['link'])) {
            throw new InvalidArgumentException('Media must have an "id" or a "link".');
        }

        if ($caption !== null && ! $type->supportsCaption()) {
            throw new InvalidArgumentException("{$type->value} messages do not support captions.");
        }

        if ($type === MediaType::Document && $filename === null) {
            throw new InvalidArgumentException('Document messages require a filename.');
        }

        $object = $media;

        if ($caption !== null) {
            $object['caption'] = $caption;
        }

        if ($filename !== null && $type->supportsFilename()) {
            $object['filename'] = $filename;
        }

        return $this->postMessage($connection, [
            'to' => $to,
            'type' => $type->value,
            $type->value => $object,
        ]);
    }

    public function markRead(WhatsappConnection $connection, string $waMessageId): void
    {
        $this->ensureConnected($connection);

        $this->graphRequest(fn () => $this->client($connection)->asJson()->post(
            $this->graphUrl("{$connection->phone_number_id}/messages"),
            [
                'messaging_product' => 'whatsapp',
                'status' => 'read',
                'message_id' => $waMessageId,
            ],
        ));
    }

    public function uploadMedia(WhatsappConnection $connection, string $contents, string $filename, string $mime): string
    {
        $this->ensureConnected($connection);

        $data = $this->graphRequest(fn () => $this->client($connection)
            ->attach('file', $contents, $filename, ['Content-Type' => $mime])
            ->post($this->graphUrl("{$connection->phone_number_id}/media"), [
                'messaging_product' => 'whatsapp',
                'type' => $mime,
            ]));

        return (string) data_get($data, 'id', '');
    }

    /**
     * Two hops: fetch the media metadata (with ?phone_number_id=), then the
     * signed URL. That URL is short-lived, so a 404 triggers one refetch. The
     * bytes are size-capped and verified against the declared sha256.
     */
    public function downloadMedia(WhatsappConnection $connection, string $mediaId): DownloadedMedia
    {
        $this->ensureConnected($connection);

        $cap = (int) config('whatsapp.max_media_bytes');

        $meta = $this->fetchMediaMetadata($connection, $mediaId);
        $declaredSize = (int) data_get($meta, 'file_size', 0);
        if ($declaredSize > $cap) {
            throw new WhatsAppApiException("Media {$mediaId} is {$declaredSize} bytes, over the {$cap}-byte cap.");
        }

        $response = $this->fetchMediaBinary($connection, (string) data_get($meta, 'url'));

        if ($response->status() === 404) {
            $meta = $this->fetchMediaMetadata($connection, $mediaId);
            $response = $this->fetchMediaBinary($connection, (string) data_get($meta, 'url'));
        }

        if (! $response->successful()) {
            throw new WhatsAppApiException(
                "Downloading media {$mediaId} failed with HTTP {$response->status()}.",
                $response->status(),
            );
        }

        $contents = $response->body();
        $size = strlen($contents);
        if ($size > $cap) {
            throw new WhatsAppApiException("Media {$mediaId} is {$size} bytes, over the {$cap}-byte cap.");
        }

        $sha = hash('sha256', $contents);
        $expected = (string) data_get($meta, 'sha256', '');
        if ($expected !== '' && ! hash_equals($expected, $sha)) {
            throw new WhatsAppApiException("Media {$mediaId} failed sha256 verification.");
        }

        return new DownloadedMedia(
            contents: $contents,
            mimeType: (string) data_get($meta, 'mime_type', 'application/octet-stream'),
            sha256: $sha,
            sizeBytes: $size,
        );
    }

    /**
     * The one place a message is POSTed; returns the wamid Meta assigns.
     *
     * @param  array<string, mixed>  $payload
     */
    private function postMessage(WhatsappConnection $connection, array $payload): string
    {
        $this->ensureConnected($connection);

        $data = $this->graphRequest(fn () => $this->client($connection)->asJson()->post(
            $this->graphUrl("{$connection->phone_number_id}/messages"),
            ['messaging_product' => 'whatsapp'] + $payload,
        ));

        return (string) data_get($data, 'messages.0.id', '');
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchMediaMetadata(WhatsappConnection $connection, string $mediaId): array
    {
        return $this->graphRequest(fn () => $this->client($connection)->get(
            $this->graphUrl($mediaId),
            ['phone_number_id' => $connection->phone_number_id],
        ));
    }

    private function fetchMediaBinary(WhatsappConnection $connection, string $url): Response
    {
        try {
            return $this->client($connection)->get($url);
        } catch (ConnectionException $e) {
            throw new WhatsAppApiException('Could not download WhatsApp media: '.$e->getMessage(), previous: $e);
        }
    }

    private function client(WhatsappConnection $connection): PendingRequest
    {
        return Http::withToken((string) $connection->access_token)
            ->timeout((int) config('whatsapp.http_timeout', 20));
    }

    private function ensureConnected(WhatsappConnection $connection): void
    {
        if ($connection->status !== 'connected'
            || blank($connection->access_token)
            || blank($connection->phone_number_id)) {
            throw new WhatsAppNotConnected("WhatsApp is not connected for shop {$connection->shop_id}.");
        }
    }
}
