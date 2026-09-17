<?php

namespace Tests\Feature\Contacts;

use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\Shop;
use App\Services\Contacts\ContactImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContactImporterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
    }

    private function runImport(Shop $shop, string $csv, bool $confirm = false): ContactImport
    {
        $path = 'contact-imports/'.uniqid().'.csv';
        Storage::put($path, $csv);

        $import = $shop->contactImports()->create([
            'status' => 'processing', 'file_path' => $path, 'confirm_consent' => $confirm,
        ]);

        app(ContactImporter::class)->run($import);

        return $import->refresh();
    }

    public function test_adds_new_contacts_deduped_by_wa_id(): void
    {
        $shop = Shop::factory()->create();
        $csv = "name,phone\nAli,+923001234567\nSara,+923009999999\n";

        $import = $this->runImport($shop, $csv);

        $this->assertSame(2, $import->added);
        $this->assertSame('completed', $import->status);
        $this->assertSame('923001234567', $shop->contacts()->where('name', 'Ali')->value('wa_id'));
        $this->assertSame('none', $shop->contacts()->where('name', 'Ali')->value('consent_status'));
    }

    public function test_reimport_updates_and_merges_tags_without_wiping(): void
    {
        $shop = Shop::factory()->create();
        Contact::factory()->create([
            'shop_id' => $shop->id, 'wa_id' => '923001234567',
            'name' => 'Ali Khan', 'tags' => ['vip'],
        ]);

        // Blank name must not wipe; tags merge (union).
        $import = $this->runImport($shop, "name,phone,tags\n,+923001234567,wholesale|vip\n");

        $contact = $shop->contacts()->where('wa_id', '923001234567')->first();
        $this->assertSame(1, $import->updated);
        $this->assertSame('Ali Khan', $contact->name);            // not wiped
        $this->assertEqualsCanonicalizing(['vip', 'wholesale'], $contact->tags);   // merged, deduped
    }

    public function test_subscribes_none_contacts_only_with_confirmation(): void
    {
        $shop = Shop::factory()->create();
        $csv = "name,phone,consent\nAli,+923001234567,subscribed\n";

        // Without confirmation, consent stays none.
        $noConfirm = $this->runImport($shop, $csv, confirm: false);
        $this->assertSame(0, $noConfirm->subscribed);
        $this->assertSame('none', $shop->contacts()->where('wa_id', '923001234567')->value('consent_status'));

        // With confirmation, none → subscribed (source = import).
        $confirmed = $this->runImport($shop, $csv, confirm: true);
        $contact = $shop->contacts()->where('wa_id', '923001234567')->first();
        $this->assertSame(1, $confirmed->subscribed);
        $this->assertSame('subscribed', $contact->consent_status);
        $this->assertSame('import', $contact->opt_in_source);
        $this->assertNotNull($contact->opt_in_at);
    }

    public function test_never_resurrects_an_unsubscribe_and_reports_it(): void
    {
        $shop = Shop::factory()->create();
        Contact::factory()->unsubscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);

        $import = $this->runImport($shop, "name,phone,consent\nAli,+923001234567,subscribed\n", confirm: true);

        $this->assertSame('unsubscribed', $shop->contacts()->where('wa_id', '923001234567')->value('consent_status'));
        $this->assertSame(0, $import->subscribed);
        $this->assertSame('previously_unsubscribed', $import->report[0]['reason']);
    }

    public function test_skips_invalid_missing_and_duplicate_rows_with_reasons(): void
    {
        // A known country lets libphonenumber reject "not-a-number" as invalid
        // (rather than country_required).
        $shop = Shop::factory()->create(['country_code' => 'PK']);
        $csv = "name,phone\n"
            ."Good,+923001234567\n"
            ."Dupe,+923001234567\n"     // same number → duplicate_in_file
            ."Bad,not-a-number\n"        // invalid_phone
            ."Blank,\n";                 // missing_phone

        $import = $this->runImport($shop, $csv);

        $this->assertSame(1, $import->added);
        $this->assertSame(3, $import->skipped);
        $reasons = collect($import->report)->pluck('reason')->all();
        $this->assertContains('duplicate_in_file', $reasons);
        $this->assertContains('invalid_phone', $reasons);
        $this->assertContains('missing_phone', $reasons);

        // The report masks the phone — no full number is stored.
        $dupe = collect($import->report)->firstWhere('reason', 'duplicate_in_file');
        $this->assertStringContainsString('•', $dupe['value']);
        $this->assertStringNotContainsString('923001234567', json_encode($import->report));
    }

    public function test_unsubscribe_directive_suppresses_regardless_of_confirmation(): void
    {
        $shop = Shop::factory()->create();
        Contact::factory()->subscribed()->create(['shop_id' => $shop->id, 'wa_id' => '923001234567']);

        $this->runImport($shop, "name,phone,consent\nAli,+923001234567,unsubscribed\n", confirm: false);

        $this->assertSame('unsubscribed', $shop->contacts()->where('wa_id', '923001234567')->value('consent_status'));
    }
}
