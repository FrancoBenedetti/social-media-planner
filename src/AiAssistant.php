<?php
declare(strict_types=1);

namespace App;

use App\Publishers\HttpClient;
use RuntimeException;

/**
 * Optional AI caption and hashtag generator using an OpenAI-compatible API.
 */
final class AiAssistant
{
    private readonly HttpClient $http;

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $apiKey,
        private readonly string $model = 'gpt-4o-mini',
        ?HttpClient $http = null
    ) {
        $this->http = $http ?? new HttpClient();
    }

    public function suggest(string $topic, string $platform = 'instagram', string $tone = 'engaging'): array
    {
        if (trim($this->apiKey) === '') {
            throw new RuntimeException('AI_API_KEY is not configured in .env.');
        }

        $topic = trim($topic);
        if ($topic === '') {
            throw new RuntimeException('Please provide a topic or draft caption first.');
        }

        $prompt = sprintf(
            'Write a %s %s social media caption about: "%s". Return strict JSON with keys "caption" and "hashtags" (space-separated #tags).',
            $tone,
            $platform,
            $topic
        );

        $res = $this->http->postJson($this->apiUrl, [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => 'You are a social media copywriter. Respond with valid JSON only.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.7,
        ], [
            "Authorization: Bearer {$this->apiKey}",
        ]);

        $content = (string) ($res['choices'][0]['message']['content'] ?? '');
        $parsed = json_decode($content, true);
        if (!is_array($parsed) || !isset($parsed['caption'])) {
            throw new RuntimeException('Unexpected AI response format.');
        }

        return [
            'caption' => trim((string) $parsed['caption']),
            'hashtags' => trim((string) ($parsed['hashtags'] ?? '')),
        ];
    }
}
