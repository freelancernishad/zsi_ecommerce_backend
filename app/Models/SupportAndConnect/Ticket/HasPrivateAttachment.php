<?php

namespace App\Models\SupportAndConnect\Ticket;

use App\Support\UploadType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Ticket files hold private things (receipts, ID photos), so they are kept outside the public storage
 * and are only sent by a route that checks who asks. Files of older tickets are still public addresses.
 */
trait HasPrivateAttachment
{
    private static string $privatePrefix = 'private:';

    public function saveAttachment(UploadedFile $file): string
    {
        $name = Str::uuid() . '.' . UploadType::of($file)['ext'];
        // Every store has its own folder, as they share one disk.
        $folder = 'support/' . Str::slug((string) config('database.connections.mysql.database')) . '/' . $this->getTable();
        $path = $file->storeAs($folder, $name, 'local');
        if ($path === false) {
            throw new \RuntimeException('The attachment could not be saved.');
        }
        $this->attachment = self::$privatePrefix . $path;
        $this->save();

        return $this->attachment;
    }

    public function attachmentResponse()
    {
        $path = Str::after((string) $this->attachment, self::$privatePrefix);
        $isPrivate = str_starts_with((string) $this->attachment, self::$privatePrefix . 'support/');
        if (!$isPrivate || !Storage::disk('local')->exists($path)) {
            return response()->json(['message' => 'Attachment not found.'], 404);
        }

        return Storage::disk('local')->download($path, basename($path), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
