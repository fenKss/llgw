import type { ReasoningMode } from './types';

export interface ReasoningPreset {
  value: ReasoningMode;
  label: string;
  /** Что уйдёт в апстрим; null — параметры задаются вручную. */
  payload: Record<string, unknown> | null;
}

export const REASONING_PRESETS: ReasoningPreset[] = [
  { value: 'openai', label: 'OpenAI / совместимые', payload: { reasoning_effort: 'none' } },
  { value: 'openrouter', label: 'OpenRouter', payload: { reasoning: { enabled: false } } },
  { value: 'qwen', label: 'Qwen / DashScope', payload: { enable_thinking: false } },
  { value: 'glm', label: 'Z.AI GLM', payload: { thinking: { type: 'disabled' } } },
  { value: 'custom', label: 'Свои параметры (JSON)', payload: null },
];

export function reasoningPayload(mode: ReasoningMode | null): Record<string, unknown> | null {
  if (mode === null) {
    return null;
  }

  return REASONING_PRESETS.find((preset) => preset.value === mode)?.payload ?? null;
}

export function reasoningPreview(mode: ReasoningMode | null): string {
  if (mode === null) {
    return 'payload не меняется';
  }

  const payload = reasoningPayload(mode);

  return payload === null ? 'параметры из JSON ниже' : JSON.stringify(payload);
}

/** Разбирает textarea с произвольными параметрами; пустое поле — null. */
export function parseReasoningParams(text: string): Record<string, unknown> | null {
  const trimmed = text.trim();
  if (trimmed === '') {
    return null;
  }

  let parsed: unknown;
  try {
    parsed = JSON.parse(trimmed);
  } catch {
    throw new Error('reasoning_params: некорректный JSON');
  }

  if (parsed === null) {
    return null;
  }

  if (typeof parsed !== 'object' || Array.isArray(parsed)) {
    throw new Error('reasoning_params должен быть JSON-объектом');
  }

  return parsed as Record<string, unknown>;
}
