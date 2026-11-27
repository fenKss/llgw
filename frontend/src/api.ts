import type {
  ApiKey,
  Metrics,
  ModelConfig,
  Provider,
  ReasoningMode,
  RequestLogPage,
  UpstreamModel,
} from './types';

export interface ProviderInput {
  name: string;
  base_url: string;
  priority: number;
  is_active: boolean;
  reasoning_mode?: ReasoningMode | null;
  reasoning_params?: Record<string, unknown> | null;
}

export interface CustomProviderInput {
  name: string;
  base_url: string;
  priority: number;
  is_active: boolean;
  key: string;
  reasoning_mode?: ReasoningMode | null;
  reasoning_params?: Record<string, unknown> | null;
}

export interface ChatCompletionInput {
  model: string;
  messages: Array<{ role: string; content: string }>;
  stream?: boolean;
}

export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
    public fields: Record<string, string> = {},
  ) {
    super(message);
  }
}

async function request<T>(path: string, options: RequestInit & { json?: unknown } = {}): Promise<T> {
  const { json, headers, ...rest } = options;

  const response = await fetch(path, {
    ...rest,
    headers: {
      Accept: 'application/json',
      ...(json !== undefined ? { 'Content-Type': 'application/json' } : {}),
      ...headers,
    },
    body: json !== undefined ? JSON.stringify(json) : rest.body,
  });

  if (response.status === 204) {
    return undefined as T;
  }

  const text = await response.text();
  let payload: unknown = null;
  if (text !== '') {
    try {
      payload = JSON.parse(text);
    } catch {
      payload = { error: { message: text } };
    }
  }

  if (!response.ok) {
    const data = payload as { error?: { message?: string }; errors?: Record<string, string> } | null;
    throw new ApiError(
      data?.error?.message ?? `HTTP ${response.status}`,
      response.status,
      data?.errors ?? {},
    );
  }

  return payload as T;
}

function logsQuery(params: { limit?: number; onlyErrors?: boolean }): string {
  const query = new URLSearchParams();
  if (params.limit) {
    query.set('limit', String(params.limit));
  }
  if (params.onlyErrors) {
    query.set('only_errors', '1');
  }

  return query.toString() === '' ? '' : `?${query.toString()}`;
}

export const api = {
  listProviders: () => request<{ data: Provider[]; total: number }>('/admin/providers'),

  getProvider: (id: string) => request<Provider>(`/admin/providers/${id}`),

  createProvider: (payload: ProviderInput) =>
    request<Provider>('/admin/providers', { method: 'POST', json: payload }),

  updateProvider: (id: string, payload: Partial<ProviderInput>) =>
    request<Provider>(`/admin/providers/${id}`, { method: 'PATCH', json: payload }),

  deleteProvider: (id: string) =>
    request<void>(`/admin/providers/${id}`, { method: 'DELETE' }),

  resetProviderAvailability: (id: string) =>
    request<Provider>(`/admin/providers/${id}/availability`, { method: 'POST' }),

  addModel: (providerId: string, payload: { model_name: string; priority: number; supports_streaming: boolean }) =>
    request<ModelConfig>(`/admin/providers/${providerId}/models`, { method: 'POST', json: payload }),

  listUpstreamModels: (providerId: string) =>
    request<{ data: UpstreamModel[]; total: number }>(
      `/admin/providers/${providerId}/upstream-models`,
    ),

  updateModel: (
    providerId: string,
    modelId: string,
    payload: Partial<{ model_name: string; priority: number; supports_streaming: boolean }>,
  ) => request<ModelConfig>(`/admin/providers/${providerId}/models/${modelId}`, { method: 'PATCH', json: payload }),

  deleteModel: (providerId: string, modelId: string) =>
    request<void>(`/admin/providers/${providerId}/models/${modelId}`, { method: 'DELETE' }),

  addKey: (providerId: string, key: string) =>
    request<ApiKey>(`/admin/providers/${providerId}/keys`, { method: 'POST', json: { key } }),

  deleteKey: (providerId: string, keyId: string) =>
    request<void>(`/admin/providers/${providerId}/keys/${keyId}`, { method: 'DELETE' }),

  exhaustKey: (providerId: string, keyId: string, seconds = 60) =>
    request<ApiKey>(`/admin/providers/${providerId}/keys/${keyId}/exhaust`, {
      method: 'POST',
      json: { seconds },
    }),

  resetKey: (providerId: string, keyId: string) =>
    request<ApiKey>(`/admin/providers/${providerId}/keys/${keyId}/reset`, { method: 'POST' }),

  listLogs: (providerId: string, params: { limit?: number; onlyErrors?: boolean } = {}) => {
    const suffix = logsQuery(params);

    return request<RequestLogPage>(`/admin/providers/${providerId}/logs${suffix}`);
  },

  listAllLogs: (params: { limit?: number; onlyErrors?: boolean } = {}) => {
    const suffix = logsQuery(params);

    return request<RequestLogPage>(`/admin/logs${suffix}`);
  },

  clearLogs: (providerId: string) =>
    request<void>(`/admin/providers/${providerId}/logs`, { method: 'DELETE' }),

  metrics: () => request<Metrics>('/admin/metrics'),

  /**
   * Прямой чат с выбранным провайдером (playground).
   * Возвращает сырой Response: при stream=true тело — SSE-поток.
   */
  chatWithProvider: async (
    providerId: string,
    payload: ChatCompletionInput,
    signal?: AbortSignal,
  ): Promise<Response> => {
    const response = await fetch(`/admin/providers/${providerId}/chat/completions`, {
      method: 'POST',
      headers: {
        Accept: payload.stream ? 'text/event-stream' : 'application/json',
        'Content-Type': 'application/json',
      },
      body: JSON.stringify(payload),
      signal,
    });

    if (!response.ok) {
      const text = await response.text();
      let message = `HTTP ${response.status}`;
      if (text !== '') {
        try {
          const data = JSON.parse(text) as { error?: { message?: string } };
          if (typeof data?.error?.message === 'string' && data.error.message !== '') {
            message = data.error.message;
          }
        } catch {
          message = text;
        }
      }

      throw new ApiError(message, response.status);
    }

    return response;
  },

  /**
   * Подтянуть модели по base_url + key без привязки к провайдеру.
   */
  listCustomModels: (payload: {
    base_url: string;
    key: string;
  }): Promise<{ data: UpstreamModel[]; total: number }> =>
    request('/admin/custom/models', { method: 'POST', json: payload }),

  /**
   * Чат с кастомным провайдером (base_url + key).
   */
  chatWithCustom: async (
    payload: ChatCompletionInput & { base_url: string; key: string },
    signal?: AbortSignal,
  ): Promise<Response> => {
    const response = await fetch('/admin/custom/chat/completions', {
      method: 'POST',
      headers: {
        Accept: payload.stream ? 'text/event-stream' : 'application/json',
        'Content-Type': 'application/json',
      },
      body: JSON.stringify(payload),
      signal,
    });

    if (!response.ok) {
      const text = await response.text();
      let message = `HTTP ${response.status}`;
      if (text !== '') {
        try {
          const data = JSON.parse(text) as { error?: { message?: string } };
          if (typeof data?.error?.message === 'string' && data.error.message !== '') {
            message = data.error.message;
          }
        } catch {
          message = text;
        }
      }

      throw new ApiError(message, response.status);
    }

    return response;
  },

  /**
   * Зарегистрировать кастомного провайдера с ключом.
   */
  registerCustomProvider: async (payload: CustomProviderInput) => {
    const { key, ...providerData } = payload;
    const provider = await request<Provider>('/admin/providers', {
      method: 'POST',
      json: providerData,
    });
    await request<ApiKey>(`/admin/providers/${provider.id}/keys`, {
      method: 'POST',
      json: { key },
    });
    return provider;
  },
};