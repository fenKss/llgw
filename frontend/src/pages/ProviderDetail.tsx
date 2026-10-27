import { Fragment, useCallback, useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api } from '../api';
import Modal from '../components/Modal';
import StatusBadge from '../components/StatusBadge';
import type { ApiKey, ModelConfig, Provider, RequestLog, UpstreamModel } from '../types';
import { formatDate, remainingLabel, timeLeft } from '../utils';

const EMPTY_MODEL = { model_name: '', priority: 100, supports_streaming: false };
const LOG_LIMITS = [25, 50, 100, 200];

/** Цвет статуса: 2xx — ок, 4xx — предупреждение, 5xx/нет ответа — ошибка. */
function statusTone(code: number | null): 'green' | 'yellow' | 'red' {
  if (code === null) {
    return 'red';
  }
  if (code >= 200 && code < 300) {
    return 'green';
  }

  return code >= 500 ? 'red' : 'yellow';
}

function prettyPayload(value: string): string {
  try {
    return JSON.stringify(JSON.parse(value), null, 2);
  } catch {
    return value;
  }
}

export default function ProviderDetail() {
  const { id = '' } = useParams();
  const navigate = useNavigate();

  const [provider, setProvider] = useState<Provider | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const [form, setForm] = useState({ name: '', base_url: '', priority: 100, is_active: true });

  const [modelModal, setModelModal] = useState(false);
  const [modelForm, setModelForm] = useState(EMPTY_MODEL);
  const [editingModel, setEditingModel] = useState<ModelConfig | null>(null);

  const [keyModal, setKeyModal] = useState(false);
  const [keyValue, setKeyValue] = useState('');

  const [modelsPickerOpen, setModelsPickerOpen] = useState(false);
  const [upstreamModels, setUpstreamModels] = useState<UpstreamModel[]>([]);
  const [upstreamLoading, setUpstreamLoading] = useState(false);
  const [upstreamError, setUpstreamError] = useState<string | null>(null);
  const [upstreamSearch, setUpstreamSearch] = useState('');
  const [selectedModels, setSelectedModels] = useState<Set<string>>(new Set());
  const [upstreamPriority, setUpstreamPriority] = useState(100);
  const [upstreamStreaming, setUpstreamStreaming] = useState(true);

  const [logs, setLogs] = useState<RequestLog[]>([]);
  const [logsTotal, setLogsTotal] = useState(0);
  const [logsLoading, setLogsLoading] = useState(false);
  const [logsError, setLogsError] = useState<string | null>(null);
  const [onlyErrors, setOnlyErrors] = useState(false);
  const [logLimit, setLogLimit] = useState(50);
  const [retentionDays, setRetentionDays] = useState<number | null>(null);
  const [expandedLog, setExpandedLog] = useState<string | null>(null);

  const loadLogs = useCallback(async () => {
    setLogsLoading(true);
    setLogsError(null);

    try {
      const page = await api.listLogs(id, { limit: logLimit, onlyErrors });
      setLogs(page.data);
      setLogsTotal(page.total);
      setRetentionDays(page.retention_days);
    } catch (exception) {
      setLogsError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setLogsLoading(false);
    }
  }, [id, logLimit, onlyErrors]);

  const load = useCallback(async () => {
    try {
      const data = await api.getProvider(id);
      setProvider(data);
      setForm({
        name: data.name,
        base_url: data.base_url,
        priority: data.priority,
        is_active: data.is_active,
      });
      setError(null);
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));
    }
  }, [id]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    void loadLogs();
  }, [loadLogs]);

  const run = async (action: () => Promise<unknown>, success?: string): Promise<boolean> => {
    setSaving(true);
    setError(null);
    setNotice(null);

    try {
      await action();
      await load();
      if (success) {
        setNotice(success);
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
          ← К списку провайдеров
        </Link>
        {error ? <div className="alert alert-error">{error}</div> : <p className="muted">Загрузка…</p>}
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
    setNotice(null);

    try {
      for (const model of modelsToAdd) {
        await api.addModel(provider.id, {
          model_name: model.id,
          priority: upstreamPriority,
          supports_streaming: upstreamStreaming,
        });
      }

      await load();
      setNotice(`В пул добавлено моделей: ${modelsToAdd.length}`);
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
    void run(() => api.updateProvider(provider.id, form), 'Настройки провайдера сохранены');
  };

  const removeProvider = () => {
    if (!window.confirm(`Удалить провайдера «${provider.name}» и все его ключи?`)) {
      return;
    }

    void run(async () => {
      await api.deleteProvider(provider.id);
      navigate('/providers');
    });
  };

  const clearLogs = () => {
    if (!window.confirm('Удалить все записи лога запросов этого провайдера?')) {
      return;
    }

    void run(async () => {
      await api.clearLogs(provider.id);
      setExpandedLog(null);
      await loadLogs();
    }, 'Лог запросов очищен');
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
        ← К списку провайдеров
      </Link>

      <header className="page-head">
        <div>
          <h1>
            {provider.name}
            {!provider.is_active && <span className="tag">выключен</span>}
          </h1>
          <p className="muted">
            <code>{provider.base_url}</code> · приоритет {provider.priority}
          </p>
        </div>
        <div className="row">
          <button
            className="btn"
            type="button"
            onClick={() => {
              void load();
              void loadLogs();
            }}
          >
            Обновить
          </button>          <button className="btn btn-danger" type="button" onClick={removeProvider}>
            Удалить
          </button>
        </div>
      </header>

      {error && <div className="alert alert-error">{error}</div>}
      {notice && <div className="alert alert-success">{notice}</div>}

      <section className="card">
        <div className="card-head">
          <h2>Настройки</h2>
        </div>
        <form className="form form-row" onSubmit={saveProvider}>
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
            <small className="muted">
              Можно корень API, базу с версией или полный URL .../chat/completions.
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
          <button className="btn btn-primary" type="submit" disabled={saving}>
            Сохранить
          </button>
        </form>
      </section>

      <section className="card">
        <div className="card-head">
          <div>
            <h2>Модели</h2>
            <p className="muted small">
              Приоритет модели — второй критерий выбора после приоритета провайдера.
            </p>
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
              Загрузить из провайдера
            </button>
            <button className="btn btn-primary btn-sm" type="button" onClick={() => openModelModal()}>
              + Модель
            </button>
          </div>
        </div>

        {!provider.models || provider.models.length === 0 ? (
          <p className="empty">
            Модели не добавлены — провайдер не будет участвовать в роутинге. Добавьте модель вручную
            или загрузите список из провайдера.
          </p>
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
                  <td>{model.priority}</td>
                  <td>{model.supports_streaming ? '✓' : '—'}</td>
                  <td className="actions">
                    <button className="btn btn-ghost btn-sm" type="button" onClick={() => openModelModal(model)}>
                      Изменить
                    </button>
                    <button
                      className="btn btn-danger btn-sm"
                      type="button"
                      onClick={() => {
                        if (window.confirm(`Удалить модель «${model.model_name}»?`)) {
                          void run(
                            () => api.deleteModel(provider.id, model.id),
                            `Модель «${model.model_name}» удалена`,
                          );
                        }
                      }}
                    >
                      Удалить
                    </button>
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
              Ключ хранится в зашифрованном виде, в интерфейсе показывается только маска.
            </p>
          </div>
          <button className="btn btn-primary btn-sm" type="button" onClick={() => setKeyModal(true)}>
            + Ключ
          </button>
        </div>

        {!provider.keys || provider.keys.length === 0 ? (
          <p className="empty">Ключей нет — провайдер не будет использоваться.</p>
        ) : (
          <table className="table">
            <thead>
              <tr>
                <th>Ключ</th>
                <th>Статус</th>
                <th>Остаток</th>
                <th>Сброс</th>
                <th>Использован</th>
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
                  <td>{remainingLabel(key.rate_limit_remaining)}</td>
                  <td title={formatDate(key.rate_limit_reset)}>{timeLeft(key.rate_limit_reset)}</td>
                  <td>{formatDate(key.last_used_at)}</td>
                  <td className="actions">
                    <button
                      className="btn btn-ghost btn-sm"
                      type="button"
                      disabled={saving}
                      onClick={() => void run(() => api.exhaustKey(provider.id, key.id), 'Ключ помечен exhausted')}
                    >
                      Exhaust
                    </button>
                    <button
                      className="btn btn-ghost btn-sm"
                      type="button"
                      disabled={saving}
                      onClick={() => void run(() => api.resetKey(provider.id, key.id), 'Лимит ключа сброшен')}
                    >
                      Reset
                    </button>
                    <button
                      className="btn btn-danger btn-sm"
                      type="button"
                      onClick={() => {
                        if (window.confirm('Удалить ключ?')) {
                          void run(() => api.deleteKey(provider.id, key.id), 'Ключ удалён');
                        }
                      }}
                    >
                      Удалить
                    </button>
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
            <h2>Логи запросов</h2>
            <p className="muted small">
              Статус и модель пишутся всегда, тело ответа — только при ошибке.
              {retentionDays !== null ? ` Храним ${retentionDays} дн.` : ''}
            </p>
          </div>
          <div className="row">
            <label className="checkbox">
              <input
                type="checkbox"
                checked={onlyErrors}
                onChange={(event) => setOnlyErrors(event.target.checked)}
              />
              <span>Только ошибки</span>
            </label>
            <label className="field field-sm">
              <span>Записей</span>
              <select value={logLimit} onChange={(event) => setLogLimit(Number(event.target.value))}>
                {LOG_LIMITS.map((value) => (
                  <option key={value} value={value}>
                    {value}
                  </option>
                ))}
              </select>
            </label>
            <button className="btn btn-sm" type="button" onClick={() => void loadLogs()} disabled={logsLoading}>
              Обновить
            </button>
            <button
              className="btn btn-danger btn-sm"
              type="button"
              onClick={clearLogs}
              disabled={saving || logsLoading}
            >
              Очистить
            </button>
          </div>
        </div>

        {logsError && <div className="alert alert-error">{logsError}</div>}

        {logs.length === 0 ? (
          <p className="empty">
            {logsLoading
              ? 'Загружаю лог…'
              : onlyErrors
                ? 'Ошибок нет — все запросы к провайдеру прошли успешно.'
                : 'Обращений к провайдеру пока не было.'}
          </p>
        ) : (
          <table className="table">
            <thead>
              <tr>
                <th>Время</th>
                <th>Статус</th>
                <th>Модель</th>
                <th>Ключ</th>
                <th>Длит.</th>
                <th>Запрос</th>
                <th>Детали</th>
              </tr>
            </thead>
            <tbody>
              {logs.map((log) => {
                const hasDetails = log.is_error && (log.error !== null || log.response_body !== null);
                const expanded = expandedLog === log.id;

                return (
                  <Fragment key={log.id}>
                    <tr>
                      <td className="muted">{formatDate(log.created_at)}</td>
                      <td>
                        <span className={`badge badge-${statusTone(log.status_code)}`}>
                          {log.status_code === null ? 'нет ответа' : log.status_code}
                        </span>
                      </td>
                      <td>
                        <code>{log.model ?? '—'}</code>
                      </td>
                      <td>
                        <code>{log.key_preview ?? '—'}</code>
                      </td>
                      <td className="muted">{log.duration_ms} мс</td>
                      <td className="muted">
                        {log.action === 'models.list' ? 'список моделей' : 'chat'}
                        {log.is_stream ? ' · SSE' : ''}
                      </td>
                      <td>
                        {hasDetails ? (
                          <button
                            className="btn btn-ghost btn-sm"
                            type="button"
                            onClick={() => setExpandedLog(expanded ? null : log.id)}
                          >
                            {expanded ? 'Скрыть' : 'Показать'}
                          </button>
                        ) : (
                          <span className="muted">—</span>
                        )}
                      </td>
                    </tr>
                    {expanded && (
                      <tr className="log-detail">
                        <td colSpan={7}>
                          {log.error && (
                            <>
                              <div className="log-detail-title">Ошибка</div>
                              <pre>{log.error}</pre>
                            </>
                          )}
                          {log.response_body && (
                            <>
                              <div className="log-detail-title">Тело ответа</div>
                              <pre>{prettyPayload(log.response_body)}</pre>
                            </>
                          )}
                        </td>
                      </tr>
                    )}
                  </Fragment>
                );
              })}
            </tbody>
          </table>
        )}

        {logs.length > 0 && (
          <p className="muted small log-summary">
            Показано {logs.length} из {logsTotal}
            {onlyErrors ? ' ошибок' : ' записей'}
          </p>
        )}
      </section>

      {modelsPickerOpen && (
        <Modal title="Модели провайдера" onClose={() => setModelsPickerOpen(false)} wide>
          <div className="form">
            {upstreamLoading && <p className="muted">Запрашиваю список моделей у провайдера…</p>}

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
                    Уже в пуле: {configuredModels.size} · выбрано: {selectedModels.size}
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
              <p className="empty">Провайдер не вернул ни одной модели.</p>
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
                {saving ? 'Добавляю…' : `Добавить выбранные (${selectedModels.size})`}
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
              <span>Название модели</span>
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
              <small className="muted">
                Сохраняется SHA-256 хеш и шифротекст (ключ шифруется APP_SECRET).
              </small>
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
    </div>
  );
}
