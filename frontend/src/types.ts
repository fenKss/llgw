export type KeyStatus = 'green' | 'yellow' | 'red';

/** Как провайдер просит выключать reasoning. */
export type ReasoningMode = 'openai' | 'openrouter' | 'qwen' | 'glm' | 'custom';

export interface ApiKey {
  id: string;
  provider_id: string;
  provider_name: string;
  key_preview: string;
  key_hash: string;
  last_used_at: string | null;
  rate_limit_remaining: number;
  rate_limit_reset: string | null;
  is_exhausted: boolean;
  is_available: boolean;
  status: KeyStatus;
  created_at: string;
}

export interface ModelConfig {
  id: string;
  provider_id: string;
  model_name: string;
  priority: number;
  supports_streaming: boolean;
}

export interface Provider {
  id: string;
  name: string;
  base_url: string;
  priority: number;
  is_active: boolean;
  is_available: boolean;
  unavailable_until: string | null;
  reasoning_mode: ReasoningMode | null;
  reasoning_params: Record<string, unknown> | null;
  created_at: string;
  keys_count: number;
  available_keys: number;
  models_count: number;
  keys?: ApiKey[];
  models?: ModelConfig[];
  model_priority_min?: number | null;
}

export interface UpstreamModel {
  id: string;
  owned_by: string | null;
}

/** Одно обращение прокси к провайдеру (chat/completions или служебный /models). */
export interface RequestLog {
  id: string;
  provider_id: string;
  provider_name: string | null;
  key_preview: string | null;
  action: string;
  model: string | null;
  status_code: number | null;
  duration_ms: number;
  is_stream: boolean;
  is_error: boolean;
  error: string | null;
  response_body: string | null;
  created_at: string;
}

export interface RequestLogPage {
  data: RequestLog[];
  total: number;
  retention_days: number;
}
export interface ModelInfo {
  id: string;
  object: string;
  supports_streaming: boolean;
  providers: Array<{
    id: string;
    name: string;
    provider_priority: number;
    model_priority: number;
    supports_streaming: boolean;
    keys_available: number;
  }>;
}

export interface ProviderStat {
  id: string;
  name: string;
  priority: number;
  is_active: boolean;
  is_available: boolean;
  unavailable_until: string | null;
  models_count: number;
  keys_count: number;
  available_keys: number;
  status: KeyStatus;
}

export interface Metrics {
  providers: { total: number; active: number };
  models: ModelInfo[];
  keys: {
    total: number;
    available: number;
    exhausted: number;
    status: Record<KeyStatus, number>;
  };
  provider_stats: ProviderStat[];
  keys_detail: ApiKey[];
  time: string;
}
