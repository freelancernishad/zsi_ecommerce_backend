<?php

namespace App\Services\FileSystem;

use App\Support\UploadType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class FileUploadService
{
    /**
     * Upload a file to the S3 disk.
     *
     * @param UploadedFile $file
     * @param string $directory
     * @return string
     * @throws \Exception
     */
    public function uploadFileToS3(UploadedFile $file, string $directory = 'uploads'): string
    {
        if (!$file->isValid()) {
            Log::error('Invalid file upload');
            throw new \Exception('Invalid file upload');
        }

        // The visitor's file name and type are not used: a page saved as "photo.html" must stay unusable.
        ['ext' => $extension, 'mime' => $mime] = UploadType::of($file);
        $fileName = Str::uuid() . '.' . $extension;

        try {
            $filePath = $file->storeAs($directory, $fileName, ['disk' => 's3', 'ContentType' => $mime]);

            if ($filePath === false) {
                Log::error('S3 file upload failed');
                throw new \Exception('Failed to upload file to S3');
            }

            Log::info('File uploaded to S3', ['file_path' => $filePath]);

            $baseUrl = config('AWS_FILE_LOAD_BASE');
            if (empty($baseUrl)) {
                $baseUrl = Storage::disk('s3')->url('/');
            }

            return rtrim($baseUrl, '/') . '/' . ltrim($filePath, '/');
        } catch (\Exception $e) {
            Log::error('Error uploading file to S3: ' . $e->getMessage());
            throw $e;
        }
    }



    /**
     * Upload raw content to S3.
     *
     * @param string $content
     * @param string $path
     * @return string
     * @throws \Exception
     */
    public function uploadContentToS3(string $content, string $path): string
    {
        try {
            $stored = Storage::disk('s3')->put($path, $content);

            if (!$stored) {
                Log::error('Failed to upload content to S3', ['path' => $path]);
                throw new \Exception('Failed to upload content to S3');
            }

            Log::info('File content uploaded to S3', ['file_path' => $path]);

            $baseUrl = config('AWS_FILE_LOAD_BASE') ?: Storage::disk('s3')->url('/');

            return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        } catch (\Exception $e) {
            Log::error('Error uploading content to S3: ' . $e->getMessage());
            throw $e;
        }
    }
}
