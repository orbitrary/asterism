<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Tests\Fixtures\PortalCase;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Successful model use is visible. Debug content requires a separate, explicit opt-in. */
final class AskLogTest extends PortalCase
{
    public function testModelAndLog(): void
    {
        $owner = $this->signIn();
        $token = $this->accounts->key($owner);
        $this->service();
        $key = 'synthetic-model-token';
        $settings = $this->action('settings.update', [
            'ASTERISM_ASK_ENABLED' => '1', 'ASTERISM_ASK_MODEL' => 'synthetic-model',
            'ASTERISM_ASK_URL' => 'https://model.example.org/v1/chat/completions', 'ASTERISM_ASK_API_KEY' => $key,
        ]);
        self::assertStringNotContainsString($key, serialize($settings));
        foreach (['0', '1'] as $debug) {
            $this->action('settings.update', ['ASTERISM_ASK_DEBUG' => $debug]);
            $this->upstream->setResponseFactory($response = new JsonMockResponse(['choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Synthetic answer ' . $debug],
                'finish_reason' => 'stop',
            ]]]));
            $this->client->jsonRequest('POST', self::ORIGIN . '/api/ask', [
                'question' => 'Synthetic question ' . $debug,
            ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
            self::assertResponseIsSuccessful();
            self::assertContains('Authorization: Bearer ' . $key, $response->getRequestOptions()['headers']);
        }
        $events = $this->action('logs.list', ['category' => 'ask'])['events'];
        $text = serialize($events);
        self::assertStringNotContainsString('Synthetic question 0', $text);
        self::assertStringNotContainsString('Synthetic answer 0', $text);
        self::assertStringContainsString('Synthetic question 1', $text);
        self::assertStringContainsString('Synthetic answer 1', $text);
        self::assertStringNotContainsString($key, $text);
        $page = $this->get('/admin/logs?category=ask');
        self::assertStringContainsString('Synthetic question 1', $page->text());
        foreach (['asterism_events', 'asterism_vault', 'asterism_state'] as $table) {
            $stored = serialize($this->db->run("SELECT payload FROM $table")->fetchAll());
            self::assertStringNotContainsString($key, $stored);
            self::assertStringNotContainsString('Synthetic question', $stored);
        }
    }
}
