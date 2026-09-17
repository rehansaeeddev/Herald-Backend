<?php

namespace Tests\Feature\Contacts;

use App\Models\ContactImport;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class ContactImportControllerTest extends TestCase
{
    use InteractsWithShopify;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureShopify();
        Storage::fake();
    }

    private function upload(string $csv): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('contacts.csv', $csv);
    }

    public function test_upload_runs_the_import_and_reports_counts(): void
    {
        $shop = $this->installedShop();
        $csv = "name,phone\nAli,+923001234567\nSara,+923009999999\n";

        // Sync queue → the job runs during dispatch, so the response is already done.
        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/contacts/import', ['file' => $this->upload($csv)])
            ->assertStatus(202)
            ->assertJsonPath('import.status', 'completed')
            ->assertJsonPath('import.added', 2);

        $this->assertSame(2, $shop->contacts()->count());

        // The uploaded file is cleaned up after processing.
        $import = ContactImport::first();
        $this->assertNull($import->file_path);
    }

    public function test_records_the_consent_confirmation(): void
    {
        $shop = $this->installedShop();
        $csv = "name,phone,consent\nAli,+923001234567,subscribed\n";

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/contacts/import', ['file' => $this->upload($csv), 'confirm_consent' => true])
            ->assertStatus(202)
            ->assertJsonPath('import.subscribed', 1)
            ->assertJsonPath('import.consent_confirmed_by', $shop->domain);

        $this->assertNotNull(ContactImport::first()->consent_confirmed_at);
    }

    public function test_a_file_without_a_phone_column_is_rejected(): void
    {
        $this->installedShop();

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/contacts/import', ['file' => $this->upload("name,email\nAli,ali@x.co\n")])
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_phone_column');

        $this->assertDatabaseCount('contact_imports', 0);   // nothing queued
    }

    public function test_only_one_import_may_run_per_shop(): void
    {
        $shop = $this->installedShop();
        $shop->contactImports()->create(['status' => 'processing']);

        $this->withToken($this->sessionToken())
            ->postJson('/api/herald/contacts/import', ['file' => $this->upload("name,phone\nAli,+923001234567\n")])
            ->assertStatus(409)
            ->assertJsonPath('code', 'import_in_progress');
    }

    public function test_import_status_is_shop_scoped(): void
    {
        $this->installedShop();
        $othersImport = Shop::factory()->create()->contactImports()->create(['status' => 'completed']);

        $this->withToken($this->sessionToken())
            ->getJson("/api/herald/contacts/imports/{$othersImport->id}")
            ->assertNotFound();
    }
}
