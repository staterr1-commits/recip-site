<?php

namespace App\Content\Pipeline\Generation;

use Anthropic\Client;
use App\Content\Pipeline\ContentBrief;
use RuntimeException;

/**
 * The AI roles on the Claude API, through the official SDK
 * (anthropic-ai/sdk). Structured outputs return JSON that matches the
 * schema; a response with another stop reason is refused. Server-side
 * refusal fallbacks are on ("default" routing). Paid: it runs only when the
 * command is given --allow-paid and a credential is configured.
 */
final class AnthropicTextGenerator implements TextGenerator
{
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** @param  array{writer: array, reviewer: array}  $roles */
    public function __construct(private readonly Client $client, private readonly array $roles) {}

    public function name(): string
    {
        return 'anthropic';
    }

    public function write(ContentBrief $brief): GeneratedDraft
    {
        [$data, $model, $in, $out] = $this->ask('writer', Prompts::WRITER_SYSTEM, Prompts::writerUser($brief), Prompts::writerSchema());

        return new GeneratedDraft(
            (string) $data['title'], (string) $data['intro'],
            array_values(array_map('strval', (array) $data['ingredients'])),
            array_values(array_map('strval', (array) $data['steps'])),
            (string) $data['meta_description'], $model, $in, $out, false,
        );
    }

    public function review(ContentBrief $brief, GeneratedDraft $draft): array
    {
        [$data, $model, $in, $out] = $this->ask('reviewer', Prompts::REVIEWER_SYSTEM, Prompts::reviewerUser($brief, $draft), Prompts::reviewerSchema());

        return [
            'unsupported' => array_values(array_map('strval', (array) ($data['unsupported'] ?? []))),
            'model' => $model, 'input_tokens' => $in, 'output_tokens' => $out,
        ];
    }

    /** @return array{0: array, 1: string, 2: int, 3: int} */
    private function ask(string $role, string $system, string $user, array $schema): array
    {
        $cfg = $this->roles[$role];
        $message = $this->client->beta->messages->create(
            maxTokens: (int) $cfg['max_tokens'],
            messages: [['role' => 'user', 'content' => $user]],
            model: (string) $cfg['model'],
            system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
            outputConfig: ['effort' => $cfg['effort'], 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            fallbacks: 'default',
            betas: [self::FALLBACK_BETA],
        );

        if ($message->stopReason !== 'end_turn') {
            throw new RuntimeException("{$role}: no usable output (stop reason {$message->stopReason})");
        }
        $text = null;
        foreach (array_reverse($message->content) as $block) {
            if ($block->type === 'text') {
                $text = $block->text;
                break;
            }
        }
        $data = json_decode((string) $text, true);
        if (! is_array($data)) {
            throw new RuntimeException("{$role}: the answer is not JSON");
        }

        return [$data, $message->model, $message->usage->inputTokens + (int) $message->usage->cacheReadInputTokens + (int) $message->usage->cacheCreationInputTokens, $message->usage->outputTokens];
    }
}
