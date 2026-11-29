<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MicrosoftConnectivityCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_microsoft_check_succeeds_when_hosts_respond(): void
    {
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['token_endpoint' => 'https://example.test'], 200),
            'https://graph.microsoft.com/*' => Http::response('', 401),
        ]);

        $this->artisan('microsoft:check')
            ->expectsOutputToContain('This server can reach Microsoft.')
            ->assertSuccessful();
    }

    public function test_microsoft_check_fails_when_hosts_are_blocked(): void
    {
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect');
        });

        $this->artisan('microsoft:check')
            ->expectsOutputToContain('cURL error 7')
            ->assertFailed();
    }
}
