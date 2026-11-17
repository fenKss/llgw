<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Provider;

/**
 * Отключение reasoning у провайдера.
 *
 * Единого поля нет: OpenAI-совместимые сервисы просят `reasoning_effort: none`,
 * OpenRouter — `reasoning: {enabled: false}`, Qwen/DashScope — `enable_thinking:
 * false`, Z.AI GLM — `thinking: {type: disabled}`. Поэтому у провайдера
 * выбирается «диалект», а произвольный вариант задаётся JSON-объектом.
 *
 * Настройка провайдера главнее клиента: конфликтующие reasoning-поля из запроса
 * клиента удаляются, затем подставляется payload пресета.
 */
class ReasoningPolicy
{
    public const MODE_OPENAI = 'openai';
    public const MODE_OPENROUTER = 'openrouter';
    public const MODE_QWEN = 'qwen';
    public const MODE_GLM = 'glm';
    public const MODE_CUSTOM = 'custom';

    public const MODES = [
        self::MODE_OPENAI,
        self::MODE_OPENROUTER,
        self::MODE_QWEN,
        self::MODE_GLM,
        self::MODE_CUSTOM,
    ];

    /** Ключи, которыми клиенты управляют reasoning. */
    public const REASONING_KEYS = ['reasoning_effort', 'reasoning', 'enable_thinking', 'thinking'];

    /** Ключи запроса, которые нельзя переопределять через reasoning_params. */
    public const RESERVED_KEYS = ['model', 'messages', 'stream'];

    private const PRESETS = [
        self::MODE_OPENAI => ['reasoning_effort' => 'none'],
        self::MODE_OPENROUTER => ['reasoning' => ['enabled' => false]],
        self::MODE_QWEN => ['enable_thinking' => false],
        self::MODE_GLM => ['thinking' => ['type' => 'disabled']],
    ];

    /**
     * @param array<string, mixed> $payload тело запроса клиента
     *
     * @return array<string, mixed>
     */
    public function apply(array $payload, Provider $provider): array
    {
        $mode = $provider->getReasoningMode();

        if ($mode === null) {
            return $payload;
        }

        if ($mode === self::MODE_CUSTOM) {
            foreach ($provider->getReasoningParams() ?? [] as $field => $value) {
                $payload[$field] = $value;
            }

            return $payload;
        }

        $preset = self::PRESETS[$mode] ?? null;
        if ($preset === null) {
            return $payload;
        }

        foreach (self::REASONING_KEYS as $field) {
            unset($payload[$field]);
        }

        foreach ($preset as $field => $value) {
            $payload[$field] = $value;
        }

        return $payload;
    }
}
