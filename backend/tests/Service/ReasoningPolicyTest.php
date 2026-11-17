<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Provider;
use App\Service\ReasoningPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReasoningPolicyTest extends TestCase
{
    private ReasoningPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new ReasoningPolicy();
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function presetProvider(): iterable
    {
        yield 'OpenAI / совместимые' => [
            ReasoningPolicy::MODE_OPENAI,
            ['reasoning_effort' => 'none'],
        ];
        yield 'OpenRouter' => [
            ReasoningPolicy::MODE_OPENROUTER,
            ['reasoning' => ['enabled' => false]],
        ];
        yield 'Qwen / DashScope' => [
            ReasoningPolicy::MODE_QWEN,
            ['enable_thinking' => false],
        ];
        yield 'Z.AI GLM' => [
            ReasoningPolicy::MODE_GLM,
            ['thinking' => ['type' => 'disabled']],
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('presetProvider')]
    public function testPresetReplacesClientReasoning(string $mode, array $expected): void
    {
        $provider = (new Provider())->setReasoningMode($mode);

        $payload = $this->payload() + [
            'reasoning_effort' => 'high',
            'reasoning' => ['effort' => 'high'],
            'enable_thinking' => true,
            'thinking' => ['type' => 'enabled'],
        ];

        $result = $this->policy->apply($payload, $provider);

        // Настройка провайдера главнее клиента.
        self::assertSame($expected, array_intersect_key($result, $expected));

        foreach (array_diff(ReasoningPolicy::REASONING_KEYS, array_keys($expected)) as $key) {
            self::assertArrayNotHasKey($key, $result);
        }

        // Остальные поля запроса не тронуты.
        self::assertSame('gpt-4o', $result['model']);
        self::assertSame([['role' => 'user', 'content' => 'hi']], $result['messages']);
        self::assertSame(0.2, $result['temperature']);
    }

    public function testWithoutModePayloadIsUntouched(): void
    {
        $provider = new Provider();
        $payload = $this->payload() + ['reasoning_effort' => 'high'];

        self::assertSame($payload, $this->policy->apply($payload, $provider));
    }

    public function testCustomParamsAreMergedAndOverrideClientValues(): void
    {
        $provider = (new Provider())
            ->setReasoningMode(ReasoningPolicy::MODE_CUSTOM)
            ->setReasoningParams([
                'chat_template_kwargs' => ['enable_thinking' => false],
                'reasoning_effort' => 'none',
            ]);

        $payload = $this->payload() + [
            'reasoning_effort' => 'high',
            'thinking_budget' => 2000,
        ];

        $result = $this->policy->apply($payload, $provider);

        self::assertSame(['enable_thinking' => false], $result['chat_template_kwargs']);
        self::assertSame('none', $result['reasoning_effort']);
        // Ключи, которых нет в custom-параметрах, остаются клиентскими.
        self::assertSame(2000, $result['thinking_budget']);
    }

    public function testCustomWithoutParamsLeavesPayloadUntouched(): void
    {
        $provider = (new Provider())->setReasoningMode(ReasoningPolicy::MODE_CUSTOM);
        $payload = $this->payload();

        self::assertSame($payload, $this->policy->apply($payload, $provider));
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'model' => 'gpt-4o',
            'messages' => [['role' => 'user', 'content' => 'hi']],
            'temperature' => 0.2,
        ];
    }
}
