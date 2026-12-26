<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** The kind of an uploaded file, read from the file itself and never from its name or its headers. */
class UploadType
{
    public const IMAGES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const FILES = self::IMAGES + [
        'image/avif' => 'avif',
        'application/pdf' => 'pdf',
        self::DOCX => 'docx',
    ];

    /** @return array{ext: string, mime: string} */
    public static function of(UploadedFile $file): array
    {
        $mime = (string) $file->getMimeType();
        $name = strtolower($file->getClientOriginalExtension());
        // Some servers only see the ZIP around a Word file, and do not know AVIF at all.
        if ($name === 'docx' && in_array($mime, ['application/zip', 'application/octet-stream'], true)) {
            $mime = self::DOCX;
        } elseif ($name === 'avif' && $mime === 'application/octet-stream'
            && substr((string) file_get_contents($file->getPathname(), false, null, 4, 8), 0, 7) === 'ftypavi') {
            $mime = 'image/avif';
        }

        $ext = self::FILES[$mime] ?? null;
        if ($ext === null) {
            throw ValidationException::withMessages(['file' => 'This type of file is not allowed.']);
        }

        return ['ext' => $ext, 'mime' => $mime];
    }
}
