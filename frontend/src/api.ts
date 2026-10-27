import type {
  ApiKey,
  Metrics,
  ModelConfig,
  Provider,
  RequestLogPage,
  UpstreamModel,
} from './types';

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

export const api = {
  listProviders: () => request<{ data: Provider[]; total: number }>('/admin/providers'),

  getProvider: (id: string) => request<Provider>(`/admin/providers/${id}`),

  createProvider: (payload: { name: string; base_url: string; priority: number; is_active: boolean }) =>
    request<Provider>('/admin/providers', { method: 'POST', json: payload }),

  updateProvider: (
    id: string,
    payload: Partial<{ name: string; base_url: string; priority: number; is_active: boolean }>,
  ) => request<Provider>(`/admin/providers/${id}`, { method: 'PATCH', json: payload }),

  deleteProvider: (id: string) =>
    request<void>(`/admin/providers/${id}`, { method: 'DELETE' }),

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
    const query = new URLSearchParams();
    if (params.limit) {
      query.set('limit', String(params.limit));
    }
    if (params.onlyErrors) {
      query.set('only_errors', '1');
    }

    const suffix = query.toString() === '' ? '' : `?${query.toString()}`;

    return request<RequestLogPage>(`/admin/providers/${providerId}/logs${suffix}`);
  },

  clearLogs: (providerId: string) =>
    request<void>(`/admin/providers/${providerId}/logs`, { method: 'DELETE' }),

  metrics: () => request<Metrics>('/admin/metrics'),
};