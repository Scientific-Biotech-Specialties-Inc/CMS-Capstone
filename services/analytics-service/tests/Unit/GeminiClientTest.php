<?php

namespace Tests\Unit;

use App\Services\Gemini\GeminiClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GeminiClientTest extends TestCase
{
    public function test_uses_custom_gemini_base_url_when_configured(): void
    {
        $_ENV['GEMINI_API_KEY'] = $_SERVER['GEMINI_API_KEY'] = 'test-key';
        $_ENV['GEMINI_MODEL_PRIMARY'] = $_SERVER['GEMINI_MODEL_PRIMARY'] = 'gemini-2.5-flash-lite';
        $_ENV['GEMINI_MODEL_FALLBACK'] = $_SERVER['GEMINI_MODEL_FALLBACK'] = 'gemini-2.5-flash';
        $_ENV['GEMINI_BASE_URL'] = $_SERVER['GEMINI_BASE_URL'] = 'https://gemini-proxy.example.test/v1beta/';
        putenv('GEMINI_API_KEY=test-key');
        putenv('GEMINI_MODEL_PRIMARY=gemini-2.5-flash-lite');
        putenv('GEMINI_MODEL_FALLBACK=gemini-2.5-flash');
        putenv('GEMINI_BASE_URL=https://gemini-proxy.example.test/v1beta/');

        Http::fake([
            'https://gemini-proxy.example.test/v1beta/models/gemini-2.5-flash-lite:generateContent*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Summary output.']]]]],
            ], 200),
        ]);

        try {
            $client = new GeminiClient();
            $this->assertSame('Summary output.', $client->generateText('sys', 'user'));
        } finally {
            putenv('GEMINI_BASE_URL');
            unset($_ENV['GEMINI_BASE_URL'], $_SERVER['GEMINI_BASE_URL']);
        }
    }
}
