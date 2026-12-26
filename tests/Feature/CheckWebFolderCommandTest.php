<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckWebFolderCommandTest extends TestCase
{
    public function test_a_server_that_refuses_private_files_passes(): void
    {
        Http::fake(['*' => Http::response('', 403)]);

        $this->artisan('server:check-web-folder', ['url' => ['https://api.shop.test/']])
            ->expectsOutputToContain('none of the checked private files')
            ->assertExitCode(0);
        Http::assertNotSent(fn ($request) => $request->method() !== 'HEAD');
    }

    public function test_an_open_env_file_is_reported(): void
    {
        Http::fake(['*/.env' => Http::response('', 200), '*' => Http::response('', 404)]);

        $this->artisan('server:check-web-folder', ['url' => ['https://api.shop.test']])
            ->expectsOutputToContain('can be opened by anyone: .env')
            ->assertExitCode(1);
    }

    public function test_no_clean_result_when_the_server_cannot_be_judged(): void
    {
        Http::fake(['https://always.test/*' => Http::response('', 200), '*' => fn () => throw new ConnectionException('down')]);

        $this->artisan('server:check-web-folder', ['url' => ['https://always.test']])->assertExitCode(1);
        $this->artisan('server:check-web-folder', ['url' => ['https://down.test']])->assertExitCode(1);
        $this->artisan('server:check-web-folder', ['url' => ['down.test/path']])->assertExitCode(1);
    }
}
