<?php

namespace App\Content\Folk;

use Anthropic\Client;
use RuntimeException;

/**
 * The Claude API through the official SDK (anthropic-ai/sdk), the same way
 * as the content pipeline's writer. Paid: the command uses it only with
 * --provider=anthropic --allow-paid and a configured credential. The prompt
 * carries the dish name and the ingredient list only.
 */
final class AnthropicFolkRewriter implements FolkRewriter
{
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private const SYSTEM = 'You write short, plain cooking methods for a recipe website. You get only the name of a traditional dish '
        .'and its list of ingredients. Write a new, neutral, step-by-step method in your own words that uses only these ingredients. '
        .'Do not quote or imitate any cookbook, do not invent history, names or quantities that are not given, and keep each step to one or two sentences. '
        .'If the name and ingredients are not enough to describe a sensible method, set insufficient to true and return no steps.';

    /** @param array{model: string, effort: string, max_tokens: int} $cfg */
    public function __construct(private readonly Client $client, private readonly array $cfg) {}

    public function name(): string
    {
        return 'anthropic';
    }

    public function rewrite(string $dish, array $ingredients): array
    {
        $user = "Dish: {$dish}\nIngredients:\n- ".implode("\n- ", $ingredients);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['steps', 'insufficient'], 'properties' => [
            'steps' => ['type' => 'array', 'items' => ['type' => 'string']],
            'insufficient' => ['type' => 'boolean'],
        ]];
        $message = $this->client->beta->messages->create(
            maxTokens: (int) $this->cfg['max_tokens'],
            messages: [['role' => 'user', 'content' => $user]],
            model: (string) $this->cfg['model'],
            system: [['type' => 'text', 'text' => self::SYSTEM, 'cacheControl' => ['type' => 'ephemeral']]],
            outputConfig: ['effort' => $this->cfg['effort'], 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            fallbacks: 'default',
            betas: [self::FALLBACK_BETA],
        );
        if ($message->stopReason !== 'end_turn') {
            throw new RuntimeException("folk rewrite: no usable output (stop reason {$message->stopReason})");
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
            throw new RuntimeException('folk rewrite: the answer is not JSON');
        }

        return [
            'steps' => array_values(array_map('strval', (array) ($data['steps'] ?? []))),
            'insufficient' => (bool) ($data['insufficient'] ?? false),
            'model' => (string) $message->model,
            'input_tokens' => $message->usage->inputTokens + (int) $message->usage->cacheReadInputTokens + (int) $message->usage->cacheCreationInputTokens,
            'output_tokens' => $message->usage->outputTokens,
            'publishable' => true,
        ];
    }
}
