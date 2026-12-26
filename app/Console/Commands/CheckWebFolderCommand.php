<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Asks a server whether it hands out private project files. That happens when its web folder is the
 * project folder instead of "public". Only the status is asked for (HEAD), so no secret is downloaded.
 */
class CheckWebFolderCommand extends Command
{
    private const PRIVATE_FILES = [
        '.env',
        '.git/config',
        'artisan',
        'composer.json',
        'config/database.php',
        'storage/logs/laravel.log',
        'vendor/autoload.php',
    ];

    protected $signature = 'server:check-web-folder {url* : Address of your own API server, e.g. https://api.example.com}';
    protected $description = 'Check that a server does not hand out private project files (changes nothing)';

    public function handle(): int
    {
        $failed = false;
        foreach ($this->argument('url') as $url) {
            $failed = !$this->check(rtrim((string) $url, '/')) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function check(string $url): bool
    {
        if (!preg_match('#^https?://[^/]+$#i', $url)) {
            $this->error("{$url}: give the address without a path, starting with https://");

            return false;
        }

        try {
            // A server that answers 200 to everything would make every file look open.
            if ($this->isServed($url, 'no-such-file-' . Str::random(16) . '.txt')) {
                $this->error("{$url}: answers 200 even for a file that does not exist, so it cannot be checked this way.");

                return false;
            }
            $open = array_values(array_filter(self::PRIVATE_FILES, fn (string $file) => $this->isServed($url, $file)));
        } catch (\Throwable $e) {
            $this->error("{$url}: no answer from the server.");

            return false;
        }

        if ($open !== []) {
            $this->error("{$url}: these private files can be opened by anyone: " . implode(', ', $open));
            $this->line('Set the web folder of this server to the "public" folder now, then change the keys in .env.');

            return false;
        }
        $this->info("{$url}: none of the checked private files can be opened.");

        return true;
    }

    private function isServed(string $url, string $file): bool
    {
        return Http::timeout(10)->withoutRedirecting()->head("{$url}/{$file}")->successful();
    }
}
