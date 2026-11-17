<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Приводит «мысли» модели к OpenAI-совместимому виду.
 *
 * Часть провайдеров (например, MiniMax за шлюзом new-api) кладёт рассуждения
 * прямо в content, оборачивая их в  thinking...</think>. Клиенты, которые ждут
 * отдельное поле reasoning_content, показывают такие мысли как обычный текст.
 *
 * Нормализатор вынимает ведущий блок  thinking...</think> из content и кладёт
 * его в reasoning_content — и для обычных JSON-ответов, и для SSE-потока.
 * Если тегов нет или провайдер уже отдаёт reasoning_content, тело не трогаем.
 */
final class ReasoningNormalizer
{
    // Собираем теги из частей: так их не «съедает» ни один редактор/санитайзер.
    private const OPEN = '<' . 'think' . '>';
    private const CLOSE = '<' . '/' . 'think' . '>';

    private const JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;

    /** Буфер неполного SSE-события. */
    private string $buffer = '';

    /**
     * Состояние разбора content по индексу choice.
     *
     * start     — начало сообщения, ждём  thinking (можно после пробелов);
     * reasoning — внутри  thinking;
     * after     — сразу после </think>, выбрасываем ведущие пробелы;
     * done      — обычный текст, больше тегов не ищем.
     *
     * @var array<int, array{state: 'start'|'reasoning'|'after'|'done', pending: string}>
     */
    private array $states = [];

    /** @var array<int, array<string, mixed>> последний чанк choice — для flush */
    private array $lastChunks = [];

    public function resetStream(): void
    {
        $this->buffer = '';
        $this->states = [];
        $this->lastChunks = [];
    }

    /**
     * Нормализует обычный (не потоковый) JSON-ответ.
     * Возвращает исходную строку, если менять нечего.
     */
    public function normalizeBody(string $body): string
    {
        $payload = json_decode($body, true);
        if (!is_array($payload) || !isset($payload['choices']) || !is_array($payload['choices'])) {
            return $body;
        }

        $changed = false;

        foreach ($payload['choices'] as &$choice) {
            if (!is_array($choice)) {
                continue;
            }

            $message = $choice['message'] ?? null;
            if (!is_array($message) || !is_string($message['content'] ?? null)) {
                continue;
            }

            // Провайдер уже отдал reasoning отдельно — не мешаем.
            if (($message['reasoning_content'] ?? '') !== '') {
                continue;
            }

            $split = $this->splitLeadingThink($message['content']);
            if ($split === null) {
                continue;
            }

            [$reasoning, $content] = $split;
            $choice['message']['reasoning_content'] = $reasoning;
            $choice['message']['content'] = $content;
            $changed = true;
        }
        unset($choice);

        if (!$changed) {
            return $body;
        }

        $encoded = json_encode($payload, self::JSON_FLAGS);

        return $encoded === false ? $body : $encoded;
    }

    /**
     * Принимает произвольный кусок SSE-потока, возвращает нормализованные
     * полные события (недополученное событие остаётся во внутреннем буфере).
     */
    public function feedStream(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $this->buffer .= $raw;
        $out = '';

        while (($event = $this->extractEvent()) !== null) {
            $out .= $this->normalizeEvent($event);
        }

        return $out;
    }

    /**
     * Завершает поток: отдаёт остаток буфера и «хвост» незакрытого think-блока.
     */
    public function flushStream(): string
    {
        $out = '';

        if ($this->buffer !== '') {
            $out .= $this->normalizeEvent($this->buffer);
            $this->buffer = '';
        }

        $out .= $this->flushPending();

        return $out;
    }

    /**
     * @return array{0: string, 1: string}|null [reasoning, content]
     */
    private function splitLeadingThink(string $content): ?array
    {
        $trimmed = ltrim($content);
        if (!str_starts_with($trimmed, self::OPEN)) {
            return null;
        }

        $end = strpos($trimmed, self::CLOSE, strlen(self::OPEN));
        if ($end === false) {
            return null;
        }

        $reasoning = substr($trimmed, strlen(self::OPEN), $end - strlen(self::OPEN));
        $rest = ltrim(substr($trimmed, $end + strlen(self::CLOSE)));

        return [$reasoning, $rest];
    }

    private function extractEvent(): ?string
    {
        $lf = strpos($this->buffer, "\n\n");
        $crlf = strpos($this->buffer, "\r\n\r\n");

        if ($crlf !== false && ($lf === false || $crlf < $lf)) {
            $event = substr($this->buffer, 0, $crlf + 4);
            $this->buffer = substr($this->buffer, $crlf + 4);

            return $event;
        }

        if ($lf === false) {
            return null;
        }

        $event = substr($this->buffer, 0, $lf + 2);
        $this->buffer = substr($this->buffer, $lf + 2);

        return $event;
    }

    private function normalizeEvent(string $event): string
    {
        $trimmed = trim($event);

        // Комментарии-keepalive и прочие не-data события не трогаем.
        if ($trimmed === '' || !str_starts_with($trimmed, 'data:')) {
            return $event;
        }

        $dataLines = [];
        foreach (preg_split('/\r?\n/', $trimmed) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, ':')) {
                continue;
            }

            if (!str_starts_with($line, 'data:')) {
                // event:/id: и т.п. — формат не наш, отдаём как есть.
                return $event;
            }

            $dataLines[] = ltrim(substr($line, 5));
        }

        if (count($dataLines) !== 1) {
            return $event;
        }

        $data = $dataLines[0];

        if ($data === '[DONE]') {
            return $this->flushPending() . $event;
        }

        $chunk = json_decode($data, true);
        if (!is_array($chunk)) {
            return $event;
        }

        $chunks = $this->splitChunk($chunk);
        if ($chunks === null) {
            return $event;
        }

        $out = '';
        foreach ($chunks as $normalized) {
            $encoded = json_encode($normalized, self::JSON_FLAGS);
            if ($encoded === false) {
                return $event;
            }
            $out .= 'data: ' . $encoded . "\n\n";
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $chunk
     *
     * @return list<array<string, mixed>>|null null — чанк менять не нужно
     */
    private function splitChunk(array $chunk): ?array
    {
        $choices = $chunk['choices'] ?? null;
        if (!is_array($choices) || count($choices) !== 1 || !is_array($choices[0])) {
            return null;
        }

        $choice = $choices[0];
        $delta = $choice['delta'] ?? null;
        if (!is_array($delta) || !is_string($delta['content'] ?? null) || $delta['content'] === '') {
            return null;
        }

        $index = is_int($choice['index'] ?? null) ? $choice['index'] : 0;
        $this->lastChunks[$index] = $chunk;

        $segments = $this->processContent($index, $delta['content']);
        if ($segments === []) {
            // Весь content ушёл в pending (например, «<thi» на границе чанка).
            $empty = $chunk;
            $emptyDelta = $delta;
            unset($emptyDelta['content']);
            $empty['choices'][0]['delta'] = $emptyDelta;
            $empty['choices'][0]['finish_reason'] = null;

            return [$empty];
        }

        $result = [];
        $last = count($segments) - 1;

        foreach ($segments as $position => [$field, $text]) {
            $part = $chunk;
            $partDelta = $delta;
            unset($partDelta['content'], $partDelta['reasoning_content']);
            $partDelta[$field] = $text;
            $part['choices'][0]['delta'] = $partDelta;

            // finish_reason имеет смысл только на последнем куске.
            if ($position !== $last) {
                $part['choices'][0]['finish_reason'] = null;
            }

            $result[] = $part;
        }

        // Один сегмент с тем же текстом — ничего не изменилось.
        if (count($segments) === 1
            && $segments[0][0] === 'content'
            && $segments[0][1] === $delta['content']
        ) {
            return null;
        }

        return $result;
    }

    /**
     * @return list<array{0: 'content'|'reasoning_content', 1: string}>
     */
    private function processContent(int $index, string $text): array
    {
        $state = $this->states[$index] ?? ['state' => 'start', 'pending' => ''];
        $text = $state['pending'] . $text;
        $state['pending'] = '';
        $segments = [];

        while ($text !== '') {
            if ($state['state'] === 'done') {
                $segments[] = ['content', $text];
                break;
            }

            if ($state['state'] === 'start') {
                $wsLen = strspn($text, " \t\r\n");
                $ws = substr($text, 0, $wsLen);
                $rest = substr($text, $wsLen);

                if ($rest === '') {
                    $state['pending'] = $ws;
                    break;
                }

                if (str_starts_with($rest, self::OPEN)) {
                    $state['state'] = 'reasoning';
                    $text = substr($rest, strlen(self::OPEN));
                    continue;
                }

                if (strlen($rest) < strlen(self::OPEN) && str_starts_with(self::OPEN, $rest)) {
                    $state['pending'] = $ws . $rest;
                    break;
                }

                $segments[] = ['content', $ws . $rest];
                $state['state'] = 'done';
                break;
            }

            if ($state['state'] === 'after') {
                $rest = ltrim($text, " \t\r\n");
                if ($rest === '') {
                    $state['pending'] = '';
                    break;
                }

                $segments[] = ['content', $rest];
                $state['state'] = 'done';
                break;
            }

            // reasoning
            $pos = strpos($text, self::CLOSE);
            if ($pos !== false) {
                $part = substr($text, 0, $pos);
                if ($part !== '') {
                    $segments[] = ['reasoning_content', $part];
                }
                $state['state'] = 'after';
                $text = substr($text, $pos + strlen(self::CLOSE));
                continue;
            }

            $hold = $this->partialSuffix($text, self::CLOSE);
            $part = substr($text, 0, strlen($text) - strlen($hold));
            if ($part !== '') {
                $segments[] = ['reasoning_content', $part];
            }
            $state['pending'] = $hold;
            break;
        }

        $this->states[$index] = $state;

        return $segments;
    }

    /**
     * Самый длинный суффикс $text, который является началом $tag.
     * Нужен, чтобы не потерять тег, разорванный между чанками.
     */
    private function partialSuffix(string $text, string $tag): string
    {
        $max = min(strlen($text), strlen($tag) - 1);

        for ($length = $max; $length > 0; $length--) {
            if (substr($text, -$length) === substr($tag, 0, $length)) {
                return substr($text, -$length);
            }
        }

        return '';
    }

    /**
     * Отдаёт незакрытый «хвост» think-блока (обрыв потока до </think>).
     */
    private function flushPending(): string
    {
        $out = '';

        foreach ($this->states as $index => $state) {
            $pending = $state['pending'];
            if ($pending === '') {
                continue;
            }

            $field = $state['state'] === 'reasoning' ? 'reasoning_content' : 'content';
            $chunk = $this->lastChunks[$index] ?? [
                'object' => 'chat.completion.chunk',
                'choices' => [['index' => $index, 'delta' => [], 'finish_reason' => null]],
            ];

            $delta = $chunk['choices'][0]['delta'] ?? [];
            unset($delta['content'], $delta['reasoning_content']);
            $delta[$field] = $pending;
            $chunk['choices'][0]['delta'] = $delta;
            $chunk['choices'][0]['finish_reason'] = null;

            $encoded = json_encode($chunk, self::JSON_FLAGS);
            if ($encoded !== false) {
                $out .= 'data: ' . $encoded . "\n\n";
            }

            $this->states[$index]['pending'] = '';
        }

        return $out;
    }
}
