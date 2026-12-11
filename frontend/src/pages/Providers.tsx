import { useCallback, useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import EmptyState from '../components/EmptyState';
import Icon from '../components/Icon';
import Modal from '../components/Modal';
import ReasoningFields from '../components/ReasoningFields';
import { useConfirm } from '../components/ConfirmDialog';
import { useToast } from '../components/Toast';
import { parseReasoningParams } from '../reasoning';
import type { Provider, ReasoningMode } from '../types';
import { formatRelative, plural } from '../utils';

const EMPTY_FORM = { name: '', base_url: '', priority: 100, is_active: true };

export default function Providers() {
  const notify = useToast().notify;
  const confirm = useConfirm();

  const [providers, setProviders] = useState<Provider[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [form, setForm] = useState(EMPTY_FORM);
  const [reasoningMode, setReasoningMode] = useState<ReasoningMode | null>(null);
  const [reasoningParamsText, setReasoningParamsText] = useState('');
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      const response = await api.listProviders();
      setProviders(response.data);
      setError(null);
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const openCreate = () => {
    setForm(EMPTY_FORM);
    setReasoningMode(null);
    setReasoningParamsText('');
    setFormError(null);
    setModalOpen(true);
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setSaving(true);
    setFormError(null);

    let reasoningParams: Record<string, unknown> | null = null;
    try {
      reasoningParams = parseReasoningParams(reasoningParamsText);

      if (reasoningMode === 'custom' && reasoningParams === null) {
        throw new Error('В режиме «Свои параметры» нужен JSON-объект');
      }
    } catch (exception) {
      setFormError(exception instanceof Error ? exception.message : String(exception));
      setSaving(false);

      return;
    }

    try {
      await api.createProvider({
        ...form,
        reasoning_mode: reasoningMode,
        reasoning_params: reasoningMode === 'custom' ? reasoningParams : null,
      });
      setModalOpen(false);
      notify(`Провайдер «${form.name}» добавлен`);
      await load();
    } catch (exception) {
      setFormError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (provider: Provider) => {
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
      await load();
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));
    }
  };

  return (
    <div className="page">
      <header className="page-head">
        <div>
          <h1>Провайдеры</h1>
          <p className="muted">
            Приоритет задаёт порядок выбора: чем меньше число, тем раньше провайдер.
          </p>
        </div>
        <button className="btn btn-primary" type="button" onClick={openCreate}>
          <Icon name="plus" size={15} />
          Добавить провайдера
        </button>
      </header>

      {error && (
        <div className="alert alert-error">
          <Icon name="alert" size={15} />
          <span>{error}</span>
        </div>
      )}

      <section className="card">
        {providers.length === 0 ? (
          <EmptyState
            icon="server"
            title="Провайдеров пока нет"
            description="Добавьте первого провайдера — ключи и модели настраиваются внутри."
            action={
              <button className="btn btn-primary btn-sm" type="button" onClick={openCreate}>
                <Icon name="plus" size={14} />
                Добавить провайдера
              </button>
            }
          />
        ) : (
          <table className="table table-providers">
            <thead>
              <tr>
                <th>Провайдер</th>
                <th>Base URL</th>
                <th>Приоритет</th>
                <th>Модели</th>
                <th>Ключи</th>
                <th>Статус</th>
                <th>Создан</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {providers.map((provider) => (
                <tr key={provider.id}>
                  <td>
                    <div className="provider-name">
                      <Link to={`/providers/${provider.id}`}>{provider.name}</Link>
                      {provider.reasoning_mode && (
                        <span className="chip" title="Reasoning настраивается на уровне провайдера">
                          reasoning: {provider.reasoning_mode}
                        </span>
                      )}
                      {!provider.is_available && (
                        <span className="chip chip-red" title="Провайдер временно исключён из пула">
                          недоступен
                        </span>
                      )}
                    </div>
                  </td>
                  <td>
                    <code className="truncate">{provider.base_url}</code>
                  </td>
                  <td>
                    <span className="chip chip-accent">priority {provider.priority}</span>
                  </td>
                  <td className="num">{provider.models_count}</td>
                  <td className="num">
                    {provider.available_keys} / {provider.keys_count}
                  </td>
                  <td>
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
                  </td>
                  <td className="muted nowrap" title={provider.created_at}>
                    {formatRelative(provider.created_at)}
                  </td>
                  <td>
                    <div className="actions">
                      <Link
                        className="btn-icon"
                        to={`/providers/${provider.id}`}
                        title="Открыть настройки"
                        aria-label="Открыть настройки"
                      >
                        <Icon name="settings" size={15} />
                      </Link>
                      <button
                        className="btn-icon btn-icon-danger"
                        type="button"
                        title="Удалить провайдера"
                        aria-label="Удалить провайдера"
                        onClick={() => void remove(provider)}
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

      <p className="muted small">
        Всего: {providers.length} {plural(providers.length, ['провайдер', 'провайдера', 'провайдеров'])}.
      </p>

      {modalOpen && (
        <Modal title="Новый провайдер" onClose={() => setModalOpen(false)}>
          <form className="form" onSubmit={(event) => void submit(event)}>
            <label className="field">
              <span>Название</span>
              <input
                value={form.name}
                onChange={(event) => setForm({ ...form, name: event.target.value })}
                placeholder="OpenAI"
                required
                maxLength={100}
              />
            </label>
            <label className="field">
              <span>Base URL</span>
              <input
                value={form.base_url}
                onChange={(event) => setForm({ ...form, base_url: event.target.value })}
                placeholder="https://api.openai.com"
                required
              />
              <small className="field-hint">
                Корень API, база с версией или полный адрес{' '}
                <code>.../chat/completions</code>.
              </small>
            </label>
            <label className="field">
              <span>Приоритет</span>
              <input
                type="number"
                min={0}
                value={form.priority}
                onChange={(event) => setForm({ ...form, priority: Number(event.target.value) })}
              />
            </label>
            <label className="checkbox">
              <input
                type="checkbox"
                checked={form.is_active}
                onChange={(event) => setForm({ ...form, is_active: event.target.checked })}
              />
              <span>Активен</span>
            </label>

            <ReasoningFields
              mode={reasoningMode}
              paramsText={reasoningParamsText}
              onModeChange={setReasoningMode}
              onParamsChange={setReasoningParamsText}
            />

            {formError && (
              <div className="alert alert-error">
                <Icon name="alert" size={15} />
                <span>{formError}</span>
              </div>
            )}

            <div className="form-actions">
              <button className="btn btn-ghost" type="button" onClick={() => setModalOpen(false)}>
                Отмена
              </button>
              <button className="btn btn-primary" type="submit" disabled={saving}>
                {saving ? 'Сохранение…' : 'Создать'}
              </button>
            </div>
          </form>
        </Modal>
      )}
    </div>
  );
}
