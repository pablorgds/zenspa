<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsPatchTest extends TestCase
{
    public function test_the_browser_preflight_for_patch_is_allowed_from_the_frontend(): void
    {
        $response = $this->call('OPTIONS', '/api/professional/bookings/1', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PATCH',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ]);

        $response->assertSuccessful();
        $this->assertStringContainsString('PATCH', (string) $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertSame('http://localhost:5173', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
