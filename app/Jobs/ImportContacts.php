<?php

namespace App\Jobs;

use App\Models\ContactImport;
use App\Services\Contacts\ContactImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs a CSV contact import in the background (item 23b). The uploaded file is
 * deleted once processing finishes, whether it succeeded or failed.
 */
class ImportContacts implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly int $importId) {}

    public function handle(ContactImporter $importer): void
    {
        $import = ContactImport::find($this->importId);
        if ($import === null) {
            return;
        }

        $import->update(['status' => 'processing']);

        try {
            $importer->run($import);
        } catch (Throwable $e) {
            $import->update([
                'status' => 'failed',
                'error' => Str::limit($e->getMessage(), 500),
                'finished_at' => now(),
            ]);
        } finally {
            if ($import->file_path !== null) {
                Storage::delete($import->file_path);
                $import->forceFill(['file_path' => null])->save();
            }
        }
    }
}
