<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/** Bulk import progress files are shared by all stores on the server: a store may only open its own. */
final class ImportBatchFile
{
    /** The path of the batch file, or null when it does not exist or belongs to another store. */
    public static function path(string $folder, string $batchId): ?string
    {
        if ($batchId === '' || preg_match('/[^A-Za-z0-9_-]/', $batchId)) {
            return null;
        }

        $path = "{$folder}/{$batchId}.json";
        $disk = Storage::disk('local');
        $data = $disk->exists($path) ? json_decode((string) $disk->get($path), true) : null;
        if (!is_array($data)) {
            return null;
        }

        $database = (string) ($data['database'] ?? '');

        return $database === '' || $database === (string) config('database.connections.mysql.database') ? $path : null;
    }
}
