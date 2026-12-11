import { useCallback, useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api } from '../api';
import EmptyState from '../components/EmptyState';
import Icon from '../components/Icon';
import LogsPanel from '../components/LogsPanel';
import Modal from '../components/Modal';
import ReasoningFields from '../components/ReasoningFields';
import StatusBadge from '../components/StatusBadge';
import { useConfirm } from '../components/ConfirmDialog';
import { useToast } from '../components/Toast';
import { parseReasoningParams } from '../reasoning';
import type { ApiKey, ModelConfig, Provider, ReasoningMode, UpstreamModel } from '../types';
import { formatDate, formatRelative, plural, remainingLabel, timeLeft } from '../utils';

const EMPTY_MODEL = { model_name: '', priority: 100, supports_streaming: false };

function minutesLabel(minutes: number): string {
  if (minutes >= 1440 && minutes % 1440 === 0) {
    return `${minutes / 1440} дн.`;
  }
  if (minutes >= 60 && minutes % 60 === 0) {
    return `${minutes / 60} ч.`;
  }

  return `${minutes} мин.`;
}

export default function ProviderDetail() {
  const { id = '' } = useParams();
  const navigate = useNavigate();
  const notify = useToast().notify;
  const confirm = useConfirm();

  const [provider, setProvider] = useState<Provider | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const [form, setForm] = useState({
    name: '',
    base_url: '',
    priority: 100,
    is_active: true,
    reasoning_mode: null as ReasoningMode | null,
    reasoning_params_text: '',
  });

  const [modelModal, setModelModal] = useState(false);
  const [modelForm, setModelForm] = useState(EMPTY_MODEL);
  const [editingModel, setEditingModel] = useState<ModelConfig | null>(null);

  const [keyModal, setKeyModal] = useState(false);
  const [keyValue, setKeyValue] = useState('');

  const [keyTimeModal, setKeyTimeModal] = useState<ApiKey | null>(null);
  const [keyTimeMinutes, setKeyTimeMinutes] = useState(60);

  const [modelsPickerOpen, setModelsPickerOpen] = useState(false);
  const [upstreamModels, setUpstreamModels] = useState<UpstreamModel[]>([]);
  const [upstreamLoading, setUpstreamLoading] = useState(false);
  const [upstreamError, setUpstreamError] = useState<string | null>(null);
  const [upstreamSearch, setUpstreamSearch] = useState('');
  const [selectedModels, setSelectedModels] = useState<Set<string>>(new Set());
  const [upstreamPriority, setUpstreamPriority] = useState(100);
  const [upstreamStreaming, setUpstreamStreaming] = useState(true);

  const load = useCallback(async () => {
    try {
      const data = await api.getProvider(id);
      setProvider(data);
      setForm({
        name: data.name,
        base_url: data.base_url,
        priority: data.priority,
        is_active: data.is_active,
        reasoning_mode: data.reasoning_mode,
        reasoning_params_text: data.reasoning_params
          ? JSON.stringify(data.reasoning_params, null, 2)
          : '',
      });
      setError(null);
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));
    }
  }, [id]);

  useEffect(() => {
    void load();
  }, [load]);

  const run = async (action: () => Promise<unknown>, success?: string): Promise<boolean> => {
    setSaving(true);
    setError(null);

    try {
      await action();
      await load();
      if (success) {
        notify(success);
      }

      return true;
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));

      return false;
    } finally {
      setSaving(false);
    }
  };

  if (!provider) {
    return (
      <div className="page">
        <Link className="back-link" to="/providers">
          <Icon name="arrow-left" size={14} />
          К списку провайдеров
        </Link>
        {error ? (
          <div className="alert alert-error">
            <Icon name="alert" size={15} />
            <span>{error}</span>
          </div>
        ) : (
          <p className="muted">Загрузка…</p>
        )}
      </div>
    );
  }

  const configuredModels = new Set((provider.models ?? []).map((model) => model.model_name));

  const loadUpstreamModels = async () => {
    setUpstreamLoading(true);
    setUpstreamError(null);

    try {
      const response = await api.listUpstreamModels(provider.id);
      setUpstreamModels(response.data);
    } catch (exception) {
      setUpstreamError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setUpstreamLoading(false);
    }
  };

  const openModelsPicker = () => {
    setModelsPickerOpen(true);
    setSelectedModels(new Set());
    setUpstreamSearch('');
    setUpstreamPriority(100);
    setUpstreamStreaming(true);
    setUpstreamModels([]);
    void loadUpstreamModels();
  };

  const toggleUpstreamModel = (modelId: string) => {
    setSelectedModels((current) => {
      const next = new Set(current);
      if (next.has(modelId)) {
        next.delete(modelId);
      } else {
        next.add(modelId);
      }

      return next;
    });
  };

  const submitUpstreamModels = async () => {
    const modelsToAdd = upstreamModels.filter(
      (model) => selectedModels.has(model.id) && !configuredModels.has(model.id),
    );
    if (modelsToAdd.length === 0) {
      return;
    }

    setSaving(true);
    setError(null);

    try {
      for (const model of modelsToAdd) {
        await api.addModel(provider.id, {
          model_name: model.id,
          priority: upstreamPriority,
          supports_streaming: upstreamStreaming,
        });
      }

      await load();
      notify(
        `Добавлено ${modelsToAdd.length} ${plural(modelsToAdd.length, [
          'модель',
          'модели',
          'моделей',
        ])}`,
      );
      setModelsPickerOpen(false);
    } catch (exception) {
      await load();
      setError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setSaving(false);
    }
  };

  const normalizedSearch = upstreamSearch.trim().toLowerCase();
  const filteredUpstreamModels = upstreamModels.filter((model) =>
    model.id.toLowerCase().includes(normalizedSearch),
  );
  const selectableUpstreamModels = filteredUpstreamModels.filter(
    (model) => !configuredModels.has(model.id),
  );
  const allVisibleSelected =
    selectableUpstreamModels.length > 0 &&
    selectableUpstreamModels.every((model) => selectedModels.has(model.id));

  const toggleAllVisibleUpstream = () => {
    setSelectedModels((current) => {
      const next = new Set(current);
      if (allVisibleSelected) {
        selectableUpstreamModels.forEach((model) => next.delete(model.id));
      } else {
        selectableUpstreamModels.forEach((model) => next.add(model.id));
      }

      return next;
    });
  };

  const saveProvider = (event: FormEvent) => {
    event.preventDefault();

    let reasoningParams: Record<string, unknown> | null = null;
    try {
      reasoningParams = parseReasoningParams(form.reasoning_params_text);

      if (form.reasoning_mode === 'custom' && reasoningParams === null) {
        throw new Error('Для режима «Свои параметры» заполните JSON-объект');
      }
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));

      return;
    }

    void run(
      () =>
        api.updateProvider(provider.id, {
          name: form.name,
          base_url: form.base_url,
          priority: form.priority,
          is_active: form.is_active,
          reasoning_mode: form.reasoning_mode,
          reasoning_params: reasoningParams,
        }),
      'Изменения сохранены',
    );
  };

  const removeProvider = async () => {
    if (!provider) {
      return;
    }

    const ok = await confirm({
      title: `Удалить провайдера «${provider.name}»?`,
      message: 'Вместе с ним удалятся его ключи и модели.',
      confirmLabel: 'Удалить',
      tone: 'danger',
    });
    if (!ok) {
      return;
    }

    try {
      await api.deleteProvider(provider.id);
      notify(`Провайдер «${provider.name}» удалён`);
      navigate('/providers');
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));
    }
  };

  const submitModel = async (event: FormEvent) => {
    event.preventDefault();
    const payload = {
      model_name: modelForm.model_name.trim(),
      priority: modelForm.priority,
      supports_streaming: modelForm.supports_streaming,
    };

    const ok = editingModel
      ? await run(
          () => api.updateModel(provider.id, editingModel.id, payload),
          `Модель «${payload.model_name}» обновлена`,
        )
      : await run(() => api.addModel(provider.id, payload), `Модель «${payload.model_name}» добавлена`);

    if (ok) {
      setModelModal(false);
      setEditingModel(null);
    }
  };

  const submitKey = async (event: FormEvent) => {
    event.preventDefault();
    const ok = await run(() => api.addKey(provider.id, keyValue.trim()), 'Ключ добавлен');

    if (ok) {
      setKeyModal(false);
      setKeyValue('');
    }
  };

  const openKeyTimeModal = (key: ApiKey) => {
    const resetAt = key.rate_limit_reset ? new Date(key.rate_limit_reset).getTime() : 0;
    const minutesLeft = resetAt > Date.now() ? Math.ceil((resetAt - Date.now()) / 60_000) : 60;

    setKeyTimeMinutes(Math.max(1, minutesLeft));
    setKeyTimeModal(key);
  };

  const submitKeyTime = async (event: FormEvent) => {
    event.preventDefault();
    if (!keyTimeModal) {
      return;
    }

    const minutes = Math.max(1, Math.round(keyTimeMinutes));
    const ok = await run(
      () => api.exhaustKey(provider.id, keyTimeModal.id, minutes * 60),
      `Ключ исключён на ${minutesLabel(minutes)}`,
    );

    if (ok) {
      setKeyTimeModal(null);
    }
  };

  const openModelModal = (model?: ModelConfig) => {
    if (model) {
      setEditingModel(model);
      setModelForm({
        model_name: model.model_name,
        priority: model.priority,
        supports_streaming: model.supports_streaming,
      });
    } else {
      setEditingModel(null);
      setModelForm(EMPTY_MODEL);
    }
    setModelModal(true);
  };

  return (
    <div className="page">
      <Link className="back-link" to="/providers">
        <Icon name="arrow-left" size={14} />
        К списку провайдеров
      </Link>

      <header className="page-head">
        <div>
          <h1>
            {provider.name}
            {provider.is_active ? (
              <span className="badge badge-green">
                <span className="dot" />
                Активен
              </span>
            ) : (
              <span className="badge badge-muted">
                <span className="dot" />
                Выключен
              </span>
            )}
            {!provider.is_available && (
              <span className="badge badge-red" title={formatDate(provider.unavailable_until)}>
                недоступен до {formatDate(provider.unavailable_until)}
              </span>
            )}
          </h1>
          <div className="chip-list">
            <code>{provider.base_url}</code>
            <span className="chip chip-accent">priority {provider.priority}</span>
            {provider.reasoning_mode && (
              <span className="chip">reasoning: {provider.reasoning_mode}</span>
            )}
          </div>
        </div>
        <div className="page-head-actions">
          {!provider.is_available && (
            <button
              className="btn"
              type="button"
              disabled={saving}
              onClick={() =>
                void run(() => api.resetProviderAvailability(provider.id), 'Провайдер снова доступен')
              }
            >
              Вернуть в работу
            </button>
          )}
          <button className="btn" type="button" onClick={() => void load()}>
            <Icon name="refresh" size={15} />
            Обновить
          </button>
          <button
            className="btn btn-danger"
            type="button"
            onClick={() => void removeProvider()}
          >
            <Icon name="trash" size={15} />
            Удалить
          </button>
        </div>
      </header>

      {error && (
        <div className="alert alert-error">
          <Icon name="alert" size={15} />
          <span>{error}</span>
        </div>
      )}

      <section className="card">
        <div className="card-head">
          <h2>Настройки</h2>
        </div>
        <form className="form" onSubmit={saveProvider}>
          <div className="form-row">
            <label className="field">
              <span>Название</span>
              <input
                value={form.name}
                onChange={(event) => setForm({ ...form, name: event.target.value })}
                required
                maxLength={100}
              />
            </label>
            <label className="field grow">
              <span>Base URL</span>
              <input
                value={form.base_url}
                onChange={(event) => setForm({ ...form, base_url: event.target.value })}
                required
              />
              <small className="field-hint">
                Корень API, база с версией или полный адрес{' '}
                <code>.../chat/completions</code>.
              </small>
            </label>
            <label className="field field-sm">
              <span>Приоритет</span>
              <input
                type="number"
                min={0}
                value={form.priority}
                onChange={(event) => setForm({ ...form, priority: Number(event.target.value) })}
              />
            </label>
            <label className="checkbox field-sm">
              <input
                type="checkbox"
                checked={form.is_active}
                onChange={(event) => setForm({ ...form, is_active: event.target.checked })}
              />
              <span>Активен</span>
            </label>
          </div>

          <ReasoningFields
            mode={form.reasoning_mode}
            paramsText={form.reasoning_params_text}
            onModeChange={(mode) => setForm({ ...form, reasoning_mode: mode })}
            onParamsChange={(text) => setForm({ ...form, reasoning_params_text: text })}
          />

          <div className="form-actions">
            <button className="btn btn-primary" type="submit" disabled={saving}>
              Сохранить
            </button>
          </div>
        </form>
      </section>

      <section className="card">
        <div className="card-head">
          <div>
            <h2>Модели</h2>
            <p className="muted small">Меньше число — выше приоритет модели.</p>
          </div>
          <div className="row">
            <button
              className="btn btn-sm"
              type="button"
              onClick={openModelsPicker}
              disabled={saving || provider.keys_count === 0}
              title={
                provider.keys_count === 0
                  ? 'Сначала добавьте API-ключ провайдера'
                  : 'Запросить список моделей у провайдера'
              }
            >
              <Icon name="refresh" size={14} />
              Загрузить список
            </button>
            <button className="btn btn-primary btn-sm" type="button" onClick={() => openModelModal()}>
              <Icon name="plus" size={14} />
              Модель
            </button>
          </div>
        </div>

        {!provider.models || provider.models.length === 0 ? (
          <EmptyState
            icon="layers"
            title="Моделей нет"
            description="Провайдер не участвует в выборе, пока нет хотя бы одной модели. Добавьте вручную или загрузите список у провайдера."
          />
        ) : (
          <table className="table">
            <thead>
              <tr>
                <th>Модель</th>
                <th>Приоритет</th>
                <th>Streaming</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {provider.models.map((model) => (
                <tr key={model.id}>
                  <td>
                    <code>{model.model_name}</code>
                  </td>
                  <td>
                    <span className="chip chip-accent">priority {model.priority}</span>
                  </td>
                  <td>
                    {model.supports_streaming ? (
                      <span className="badge badge-green">
                        <span className="dot" />
                        SSE
                      </span>
                    ) : (
                      <span className="muted">—</span>
                    )}
                  </td>
                  <td>
                    <div className="actions">
                      <button
                        className="btn-icon"
                        type="button"
                        title="Изменить модель"
                        aria-label="Изменить модель"
                        onClick={() => openModelModal(model)}
                      >
                        <Icon name="edit" size={15} />
                      </button>
                      <button
                        className="btn-icon btn-icon-danger"
                        type="button"
                        title="Удалить модель"
                        aria-label="Удалить модель"
                        onClick={async () => {
                          const ok = await confirm({
                            title: `Удалить модель «${model.model_name}»?`,
                            confirmLabel: 'Удалить',
                            tone: 'danger',
                          });
                          if (ok) {
                            void run(
                              () => api.deleteModel(provider.id, model.id),
                              `Модель «${model.model_name}» удалена`,
                            );
                          }
                        }}
                      >
                        <Icon name="trash" size={15} />
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>

      <section className="card">
        <div className="card-head">
          <div>
            <h2>API-ключи</h2>
            <p className="muted small">
              Ключ хранится в зашифрованном виде. В интерфейсе видна только маска.
            </p>
          </div>
          <button className="btn btn-primary btn-sm" type="button" onClick={() => setKeyModal(true)}>
            <Icon name="plus" size={14} />
            Ключ
          </button>
        </div>

        {!provider.keys || provider.keys.length === 0 ? (
          <EmptyState
            icon="key"
            title="Ключей нет"
            description="Без ключа провайдер не используется."
          />
        ) : (
          <table className="table table-keys">
            <thead>
              <tr>
                <th>Ключ</th>
                <th>Статус</th>
                <th>Остаток</th>
                <th>Сброс через</th>
                <th>Последний запрос</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {provider.keys.map((key: ApiKey) => (
                <tr key={key.id}>
                  <td>
                    <code>{key.key_preview}</code>
                  </td>
                  <td>
                    <StatusBadge status={key.status} />
                  </td>
                  <td className="num">{remainingLabel(key.rate_limit_remaining)}</td>
                  <td title={formatDate(key.rate_limit_reset)}>{timeLeft(key.rate_limit_reset)}</td>
                  <td className="muted" title={formatDate(key.last_used_at)}>
                    {formatRelative(key.last_used_at)}
                  </td>
                  <td>
                    <div className="actions">
                      <button
                        className="btn-icon"
                        type="button"
                        disabled={saving}
                        title="Exhaust ключа на время"
                        aria-label="Exhaust ключа на время"
                        onClick={() => openKeyTimeModal(key)}
                      >
                        <Icon name="bolt" size={15} />
                      </button>
                      <button
                        className="btn-icon"
                        type="button"
                        disabled={saving}
                        title="Сбросить rate limit"
                        aria-label="Сбросить rate limit"
                        onClick={() =>
                          void run(() => api.resetKey(provider.id, key.id), 'Rate limit сброшен')
                        }
                      >
                        <Icon name="refresh" size={15} />
                      </button>
                      <button
                        className="btn-icon btn-icon-danger"
                        type="button"
                        title="Удалить ключ"
                        aria-label="Удалить ключ"
                        onClick={async () => {
                          const ok = await confirm({
                            title: 'Удалить ключ?',
                            message: `Ключ ${key.key_preview} сразу перестанет использоваться.`,
                            confirmLabel: 'Удалить',
                            tone: 'danger',
                          });
                          if (ok) {
                            void run(() => api.deleteKey(provider.id, key.id), 'Ключ удалён');
                          }
                        }}
                      >
                        <Icon name="trash" size={15} />
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>

      <LogsPanel providerId={id} />

      {modelsPickerOpen && (
        <Modal title="Модели провайдера" onClose={() => setModelsPickerOpen(false)} wide>
          <div className="form">
            {upstreamLoading && <p className="muted">Загрузка моделей…</p>}

            {upstreamError && <div className="alert alert-error">{upstreamError}</div>}

            {!upstreamLoading && !upstreamError && upstreamModels.length > 0 && (
              <>
                <label className="field">
                  <span>Поиск</span>
                  <input
                    value={upstreamSearch}
                    onChange={(event) => setUpstreamSearch(event.target.value)}
                    placeholder="Например, glm или qwen"
                    autoFocus
                  />
                </label>

                <div className="model-toolbar">
                  <label className="checkbox">
                    <input
                      type="checkbox"
                      checked={allVisibleSelected}
                      onChange={toggleAllVisibleUpstream}
                      disabled={selectableUpstreamModels.length === 0}
                    />
                    <span>Выбрать все ({selectableUpstreamModels.length})</span>
                  </label>
                  <span className="muted small">
                    В пуле: {configuredModels.size} · выбрано: {selectedModels.size}
                  </span>
                </div>

                <div className="model-picker">
                  {filteredUpstreamModels.length === 0 ? (
                    <div className="model-picker-empty">Ничего не найдено.</div>
                  ) : (
                    filteredUpstreamModels.map((model) => {
                      const configured = configuredModels.has(model.id);

                      return (
                        <label
                          key={model.id}
                          className={`model-option${configured ? ' is-added' : ''}`}
                        >
                          <input
                            type="checkbox"
                            checked={configured || selectedModels.has(model.id)}
                            disabled={configured}
                            onChange={() => toggleUpstreamModel(model.id)}
                          />
                          <code title={model.id}>{model.id}</code>
                          {configured && <span className="badge badge-green">в пуле</span>}
                        </label>
                      );
                    })
                  )}
                </div>

                <div className="form-row">
                  <label className="field field-sm">
                    <span>Приоритет моделей</span>
                    <input
                      type="number"
                      min={0}
                      value={upstreamPriority}
                      onChange={(event) => setUpstreamPriority(Number(event.target.value))}
                    />
                  </label>
                  <label className="checkbox">
                    <input
                      type="checkbox"
                      checked={upstreamStreaming}
                      onChange={(event) => setUpstreamStreaming(event.target.checked)}
                    />
                    <span>Поддерживают streaming (SSE)</span>
                  </label>
                </div>
              </>
            )}

            {!upstreamLoading && !upstreamError && upstreamModels.length === 0 && (
              <p className="empty">Провайдер не вернул список моделей.</p>
            )}

            <div className="form-actions">
              <button className="btn" type="button" onClick={() => setModelsPickerOpen(false)}>
                Закрыть
              </button>
              <button
                className="btn"
                type="button"
                onClick={() => void loadUpstreamModels()}
                disabled={upstreamLoading}
              >
                Обновить список
              </button>
              <button
                className="btn btn-primary"
                type="button"
                onClick={() => void submitUpstreamModels()}
                disabled={saving || selectedModels.size === 0}
              >
                {saving ? 'Добавление…' : `Добавить (${selectedModels.size})`}
              </button>
            </div>
          </div>
        </Modal>
      )}

      {modelModal && (
        <Modal
          title={editingModel ? 'Модель' : 'Новая модель'}
          onClose={() => {
            setModelModal(false);
            setEditingModel(null);
          }}
        >
          <form className="form" onSubmit={submitModel}>
            <label className="field">
              <span>Модель</span>
              <input
                value={modelForm.model_name}
                onChange={(event) => setModelForm({ ...modelForm, model_name: event.target.value })}
                placeholder="gpt-4o"
                required
                maxLength={100}
              />
            </label>
            <label className="field">
              <span>Приоритет модели</span>
              <input
                type="number"
                min={0}
                value={modelForm.priority}
                onChange={(event) => setModelForm({ ...modelForm, priority: Number(event.target.value) })}
              />
            </label>
            <label className="checkbox">
              <input
                type="checkbox"
                checked={modelForm.supports_streaming}
                onChange={(event) =>
                  setModelForm({ ...modelForm, supports_streaming: event.target.checked })
                }
              />
              <span>Поддерживает streaming (SSE)</span>
            </label>

            <div className="form-actions">
              <button
                className="btn"
                type="button"
                onClick={() => {
                  setModelModal(false);
                  setEditingModel(null);
                }}
              >
                Отмена
              </button>
              <button className="btn btn-primary" type="submit" disabled={saving}>
                {editingModel ? 'Сохранить' : 'Добавить'}
              </button>
            </div>
          </form>
        </Modal>
      )}

      {keyModal && (
        <Modal title="Новый API-ключ" onClose={() => setKeyModal(false)}>
          <form className="form" onSubmit={submitKey}>
            <label className="field">
              <span>Ключ провайдера</span>
              <input
                value={keyValue}
                onChange={(event) => setKeyValue(event.target.value)}
                placeholder="sk-..."
                required
                autoComplete="off"
              />
              <small className="field-hint">Ключ хранится в зашифрованном виде.</small>
            </label>

            <div className="form-actions">
              <button className="btn" type="button" onClick={() => setKeyModal(false)}>
                Отмена
              </button>
              <button className="btn btn-primary" type="submit" disabled={saving || keyValue.trim() === ''}>
                Добавить
              </button>
            </div>
          </form>
        </Modal>
      )}

      {keyTimeModal && (
        <Modal title="Exhaust ключа на время" onClose={() => setKeyTimeModal(null)}>
          <form className="form" onSubmit={(event) => void submitKeyTime(event)}>
            <p className="muted">
              Ключ <code>{keyTimeModal.key_preview}</code> будет помечен как exhausted и вернётся в
              работу автоматически.
            </p>

            <label className="field">
              <span>Недоступен в течение, мин</span>
              <input
                type="number"
                min={1}
                step={1}
                value={keyTimeMinutes}
                onChange={(event) => setKeyTimeMinutes(Number(event.target.value))}
                required
                autoFocus
              />
              <small className="field-hint">
                Снова станет доступен{' '}
                {formatDate(
                  new Date(Date.now() + Math.max(1, keyTimeMinutes) * 60_000).toISOString(),
                )}
                .
              </small>
            </label>

            <div className="row">
              {[5, 30, 60, 240, 1440].map((minutes) => (
                <button
                  key={minutes}
                  className="btn btn-sm"
                  type="button"
                  onClick={() => setKeyTimeMinutes(minutes)}
                >
                  {minutesLabel(minutes)}
                </button>
              ))}
            </div>

            <div className="form-actions">
              <button className="btn" type="button" onClick={() => setKeyTimeModal(null)}>
                Отмена
              </button>
              <button
                className="btn btn-primary"
                type="submit"
                disabled={saving || !Number.isFinite(keyTimeMinutes) || keyTimeMinutes < 1}
              >
                Применить
              </button>
            </div>
          </form>
        </Modal>
      )}
    </div>
  );
}
