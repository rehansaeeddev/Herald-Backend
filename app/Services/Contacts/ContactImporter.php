<?php

namespace App\Services\Contacts;

use App\Models\ContactImport;
use App\Models\Shop;
use App\Services\Contacts\Exceptions\EmptyImport;
use App\Services\Contacts\Exceptions\ImportTooLarge;
use App\Services\Contacts\Exceptions\NoPhoneColumn;
use App\Services\WhatsApp\Exceptions\CountryCodeRequired;
use App\Services\WhatsApp\Exceptions\InvalidPhoneNumber;
use App\Services\WhatsApp\PhoneNumber;
use App\Support\PhoneMask;
use Illuminate\Support\Facades\Storage;

/**
 * Processes one CSV contact import (item 23b). Dedup is by (shop, wa_id); existing
 * contacts are updated without wiping populated fields, tags are merged, and
 * consent is gated: an import can only move none → subscribed (with the merchant's
 * confirmation), never resurrect an unsubscribe.
 */
class ContactImporter
{
    private const MAX_ROWS = 50_000;

    /** Cap the stored per-row problem report so a huge file can't bloat the row. */
    private const MAX_REPORT = 500;

    /** Header aliases → our field. Lower-cased, trimmed header cells are matched. */
    private const ALIASES = [
        'name' => ['name', 'full name', 'customer', 'customer name', 'contact'],
        'phone' => ['phone', 'phone number', 'number', 'whatsapp', 'whatsapp number', 'mobile'],
        'email' => ['email', 'email address'],
        'tags' => ['tags', 'tag'],
        'consent' => ['consent', 'consent status', 'subscribed', 'opt in', 'opt-in', 'optin'],
    ];

    public function __construct(
        private readonly CsvReader $csv,
        private readonly PhoneNumber $phoneNumber,
    ) {}

    /** Header-only validation used at upload time. @throws NoPhoneColumn|EmptyImport */
    public function assertImportable(string $contents): void
    {
        $rows = $this->csv->rows($contents);
        if (count($rows) < 2) {
            throw new EmptyImport('That file has no data rows.');
        }
        $this->headerMap($rows[0]); // throws NoPhoneColumn if absent
    }

    /**
     * Run the import against its uploaded file, writing counts, the report and the
     * final status back to the import row.
     *
     * @throws NoPhoneColumn|EmptyImport|ImportTooLarge
     */
    public function run(ContactImport $import): void
    {
        $shop = $import->shop;
        $rows = $this->csv->rows((string) Storage::get((string) $import->file_path));

        if (count($rows) < 2) {
            throw new EmptyImport('That file has no data rows.');
        }

        $map = $this->headerMap($rows[0]);
        $data = array_slice($rows, 1);

        if (count($data) > self::MAX_ROWS) {
            throw new ImportTooLarge('This file has more than '.number_format(self::MAX_ROWS).' rows. Split it and import in batches.');
        }

        $import->update(['total_rows' => count($data)]);

        $counts = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'subscribed' => 0];
        $report = [];
        $seen = [];
        $line = 1; // header occupies line 1; data starts at line 2

        foreach ($data as $i => $row) {
            $line++;
            $record = $this->extract($row, $map);

            [$waId, $reason] = $this->normalizePhone($shop, $record['phone']);
            if ($waId === null) {
                $counts['skipped']++;
                $this->report($report, $line, $reason, $record['phone']);

                continue;
            }

            if (isset($seen[$waId])) {
                $counts['skipped']++;
                $this->report($report, $line, 'duplicate_in_file', $record['phone']);

                continue;
            }
            $seen[$waId] = true;

            $result = $this->upsert($shop, $waId, $record, (bool) $import->confirm_consent);
            $counts[$result['outcome']]++;
            if ($result['subscribed']) {
                $counts['subscribed']++;
            }
            if ($result['previously_unsubscribed']) {
                $this->report($report, $line, 'previously_unsubscribed', $record['phone']);
            }

            // Periodic progress so a long import isn't opaque.
            if ($i % 500 === 0) {
                $import->update(['processed_rows' => $i + 1]);
            }
        }

        $import->update([
            'status' => 'completed',
            'processed_rows' => count($data),
            'added' => $counts['added'],
            'updated' => $counts['updated'],
            'skipped' => $counts['skipped'],
            'subscribed' => $counts['subscribed'],
            'report' => $report,
            'finished_at' => now(),
        ]);
    }

    /**
     * @param  array<int, string>  $header
     * @return array<string, int>  field → column index
     *
     * @throws NoPhoneColumn
     */
    private function headerMap(array $header): array
    {
        $normalized = array_map(fn (string $h) => strtolower(trim($h)), $header);

        $map = [];
        foreach (self::ALIASES as $field => $aliases) {
            foreach ($normalized as $index => $cell) {
                if (in_array($cell, $aliases, true)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }

        if (! isset($map['phone'])) {
            throw new NoPhoneColumn('Your CSV needs a phone column (e.g. "Phone").');
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $row
     * @param  array<string, int>  $map
     * @return array{name: string, phone: string, email: string, tags: array<int, string>, consent: string}
     */
    private function extract(array $row, array $map): array
    {
        $get = fn (string $field): string => isset($map[$field]) ? trim($row[$map[$field]] ?? '') : '';

        $tagsRaw = $get('tags');
        $tags = $tagsRaw === ''
            ? []
            : array_values(array_filter(array_map('trim', preg_split('/[;|]/', $tagsRaw) ?: [])));

        return [
            'name' => $get('name'),
            'phone' => $get('phone'),
            'email' => $get('email'),
            'tags' => $tags,
            'consent' => $this->consentWord($get('consent')),
        ];
    }

    /** Map a free-text consent cell to 'subscribed' | 'unsubscribed' | '' (unknown). */
    private function consentWord(string $value): string
    {
        $value = strtolower(trim($value));

        return match (true) {
            in_array($value, ['subscribed', 'yes', 'true', '1', 'opt in', 'opt-in', 'optin', 'opted in'], true) => 'subscribed',
            in_array($value, ['unsubscribed', 'no', 'false', '0', 'opt out', 'opt-out', 'optout', 'opted out', 'stop'], true) => 'unsubscribed',
            default => '',
        };
    }

    /**
     * @return array{0: ?string, 1: ?string}  [wa_id, skip reason]
     */
    private function normalizePhone(Shop $shop, string $phone): array
    {
        if (trim($phone) === '') {
            return [null, 'missing_phone'];
        }

        try {
            return [$this->phoneNumber->normalize($shop, $phone), null];
        } catch (CountryCodeRequired) {
            return [null, 'country_required'];
        } catch (InvalidPhoneNumber) {
            return [null, 'invalid_phone'];
        }
    }

    /**
     * @param  array{name: string, phone: string, email: string, tags: array<int, string>, consent: string}  $record
     * @return array{outcome: string, subscribed: bool, previously_unsubscribed: bool}
     */
    private function upsert(Shop $shop, string $waId, array $record, bool $confirmConsent): array
    {
        $contact = $shop->contacts()->firstOrNew(['wa_id' => $waId]);
        $isNew = ! $contact->exists;

        // Update populated fields only — never wipe an existing value with a blank.
        if ($record['name'] !== '') {
            $contact->name = $record['name'];
        }
        if ($record['phone'] !== '') {
            $contact->phone = $record['phone'];
        }
        if ($record['email'] !== '') {
            $contact->email = $record['email'];
        }
        // Merge tags (union, de-duplicated) rather than replacing.
        if ($record['tags'] !== []) {
            $contact->tags = array_values(array_unique(array_merge($contact->tags ?? [], $record['tags'])));
        }

        $subscribed = false;
        $previouslyUnsubscribed = false;
        $current = $isNew ? 'none' : ($contact->consent_status ?? 'none');

        if ($record['consent'] === 'unsubscribed') {
            // Suppression is always allowed.
            $contact->consent_status = 'unsubscribed';
            $contact->opt_in_source = null;
            $contact->opt_in_at = null;
        } elseif ($record['consent'] === 'subscribed' && $confirmConsent) {
            if ($current === 'unsubscribed') {
                $previouslyUnsubscribed = true; // never resurrect an opt-out
            } elseif ($current === 'none') {
                $contact->consent_status = 'subscribed';
                $contact->opt_in_source = 'import';
                $contact->opt_in_at = now();
                $subscribed = true;
            }
            // already subscribed → nothing to do
        }

        if ($isNew && $contact->consent_status === null) {
            $contact->consent_status = 'none';
        }

        $contact->save();

        return [
            'outcome' => $isNew ? 'added' : 'updated',
            'subscribed' => $subscribed,
            'previously_unsubscribed' => $previouslyUnsubscribed,
        ];
    }

    /**
     * @param  array<int, array{row: int, reason: string, value: string}>  $report
     */
    private function report(array &$report, int $line, ?string $reason, string $value): void
    {
        if (count($report) >= self::MAX_REPORT) {
            return;
        }

        // Never persist a full number in the report — mask it.
        $report[] = ['row' => $line, 'reason' => $reason ?? 'invalid_phone', 'value' => PhoneMask::mask($value)];
    }
}
