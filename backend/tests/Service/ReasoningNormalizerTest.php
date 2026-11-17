<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ReasoningNormalizer;
use PHPUnit\Framework\TestCase;

final class ReasoningNormalizerTest extends TestCase
{
    // Собираем теги из частей, чтобы их не «съел» редактор.
    private const OPEN = '<' . 'think' . '>';
    private const CLOSE = '<' . '/' . 'think' . '>';

    private ReasoningNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new ReasoningNormalizer();
    }

    public function testNonStreamMovesLeadingThinkBlockToReasoning(): void
    {
        $body = $this->completionBody(
            self::OPEN . 'размышления' . self::CLOSE . "\n\nОтвет: 4",
        );

        $decoded = json_decode($this->normalizer->normalizeBody($body), true);

        self::assertSame('размышления', $decoded['choices'][0]['message']['reasoning_content']);
        self::assertSame('Ответ: 4', $decoded['choices'][0]['message']['content']);
    }

    public function testNonStreamMovesReasoningEvenWhenContentIsEmpty(): void
    {
        $body = $this->completionBody(self::OPEN . 'только мысли' . self::CLOSE);

        $decoded = json_decode($this->normalizer->normalizeBody($body), true);

        self::assertSame('только мысли', $decoded['choices'][0]['message']['reasoning_content']);
        self::assertSame('', $decoded['choices'][0]['message']['content']);
    }

    public function testNonStreamLeavesPlainContentByteForByte(): void
    {
        $body = $this->completionBody('Просто ответ без тегов');

        self::assertSame($body, $this->normalizer->normalizeBody($body));
    }

    public function testNonStreamKeepsProviderReasoningUntouched(): void
    {
        $body = json_encode([
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Ответ',
                    'reasoning_content' => 'Уже отдельно',
                ],
            ]],
        ], \JSON_UNESCAPED_UNICODE);

        self::assertSame($body, $this->normalizer->normalizeBody($body));
    }

    public function testNonStreamWithoutClosingTagIsLeftAlone(): void
    {
        $body = $this->completionBody(self::OPEN . 'оборванные мысли');

        self::assertSame($body, $this->normalizer->normalizeBody($body));
    }

    public function testStreamMovesThinkBlockAndContentAcrossChunks(): void
    {
        $out = $this->normalizer->feedStream($this->event(self::OPEN . 'Ду'))
            . $this->normalizer->feedStream($this->event('маю'))
            . $this->normalizer->feedStream($this->event(self::CLOSE . "\n\nОтвет"))
            . $this->normalizer->feedStream("data: [DONE]\n\n")
            . $this->normalizer->flushStream();

        [$reasoning, $content] = $this->collect($out);

        self::assertSame('Думаю', $reasoning);
        self::assertSame('Ответ', $content);
        self::assertStringNotContainsString('think', $content);
    }

    public function testStreamHandlesTagsSplitBetweenChunks(): void
    {
        $out = $this->normalizer->feedStream($this->event('<thi'))
            . $this->normalizer->feedStream($this->event('nk>секрет</thi'))
            . $this->normalizer->feedStream($this->event('nk>ответ'))
            . $this->normalizer->feedStream("data: [DONE]\n\n")
            . $this->normalizer->flushStream();

        [$reasoning, $content] = $this->collect($out);

        self::assertSame('секрет', $reasoning);
        self::assertSame('ответ', $content);
    }

    public function testStreamKeepsProviderReasoningContentUntouched(): void
    {
        $reasoningEvent = $this->event('', ['reasoning_content' => 'Мысли провайдера']);
        $contentEvent = $this->event('Ответ');

        $out = $this->normalizer->feedStream($reasoningEvent . $contentEvent)
            . $this->normalizer->flushStream();

        self::assertStringContainsString($reasoningEvent, $out);
        self::assertStringContainsString($contentEvent, $out);
    }

    public function testStreamPassesCommentsAndDoneThrough(): void
    {
        $out = $this->normalizer->feedStream(": keep-alive\n\n")
            . $this->normalizer->feedStream("data: [DONE]\n\n")
            . $this->normalizer->flushStream();

        self::assertSame(": keep-alive\n\ndata: [DONE]\n\n", $out);
    }

    public function testStreamFlushesPendingPartialTagAtEnd(): void
    {
        $out = $this->normalizer->feedStream($this->event(self::OPEN . 'обрыв</thi'))
            . $this->normalizer->flushStream();

        [$reasoning, $content] = $this->collect($out);

        self::assertSame('обрыв</thi', $reasoning);
        self::assertSame('', $content);
    }

    private function completionBody(string $content): string
    {
        return json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'choices' => [[
                'index' => 0,
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => $content],
            ]],
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $extraDelta
     */
    private function event(string $content, array $extraDelta = []): string
    {
        $delta = ['role' => 'assistant', 'content' => $content] + $extraDelta;

        return 'data: ' . json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion.chunk',
            'model' => 'test-model',
            'choices' => [[
                'index' => 0,
                'delta' => $delta,
                'finish_reason' => null,
            ]],
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n\n";
    }

    /**
     * @return array{0: string, 1: string} [reasoning, content]
     */
    private function collect(string $sse): array
    {
        $reasoning = '';
        $content = '';

        foreach (preg_split('/\n\n/', trim($sse)) ?: [] as $block) {
            if (!str_starts_with($block, 'data: ')) {
                continue;
            }

            $data = substr($block, 6);
            if ($data === '[DONE]') {
                continue;
            }

            $chunk = json_decode($data, true);
            $delta = $chunk['choices'][0]['delta'] ?? [];
            $reasoning .= $delta['reasoning_content'] ?? '';
            $content .= $delta['content'] ?? '';
        }

        return [$reasoning, $content];
    }
}
