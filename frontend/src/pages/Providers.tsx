import { useCallback, useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import Modal from '../components/Modal';
import ReasoningFields from '../components/ReasoningFields';
import { parseReasoningParams } from '../reasoning';
import type { Provider, ReasoningMode } from '../types';
import { formatDate } from '../utils';

const EMPTY_FORM = { name: '', base_url: '', priority: 100, is_active: true };

export default function Providers() {
  const [providers, setProviders] = useState<Provider[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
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
        throw new Error('Для режима «Свои параметры» заполните JSON-объект');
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
      setNotice(`Провайдер «${form.name}» создан`);
      await load();
    } catch (exception) {
      setFormError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (provider: Provider) => {
    if (!window.confirm(`Удалить провайдера «${provider.name}» вместе с ключами и моделями?`)) {
      return;
    }

    try {
      await api.deleteProvider(provider.id);
      setNotice(`Провайдер «${provider.name}» удалён`);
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
            Чем меньше приоритет, тем выше провайдер в очереди выбора. Ключи и модели настраиваются внутри.
          </p>
        </div>
        <button className="btn btn-primary" type="button" onClick={openCreate}>
          + Добавить провайдера
        </button>
      </header>

      {error && <div className="alert alert-error">{error}</div>}
      {notice && <div className="alert alert-success">{notice}</div>}

      <section className="card">
        {providers.length === 0 ? (
          <p className="empty">Пока пусто. Добавьте первого провайдера.</p>
        ) : (
          <table className="table">
            <thead>
              <tr>
                <th>Название</th>
                <th>Base URL</th>
                <th>Приоритет</th>
                <th>Модели</th>
                <th>Ключи</th>
                <th>Активен</th>
                <th>Создан</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {providers.map((provider) => (
                <tr key={provider.id}>
                  <td>
                    <Link to={`/providers/${provider.id}`}>{provider.name}</Link>
                    {!provider.is_available && (
                      <span
                        className="badge badge-red badge-inline"
                        title={`Недоступен до ${formatDate(provider.unavailable_until)}`}
                      >
                        недоступен
                      </span>
                    )}
                    {provider.reasoning_mode && (
                      <span className="badge badge-muted" title="Reasoning отключается настройкой провайдера">
                        reasoning: {provider.reasoning_mode}
                      </span>
                    )}
                  </td>
                  <td>
                    <code className="truncate">{provider.base_url}</code>
                  </td>
                  <td>{provider.priority}</td>
                  <td>{provider.models_count}</td>
                  <td>
                    {provider.available_keys} / {provider.keys_count}
                  </td>
                  <td>{provider.is_active ? 'да' : 'нет'}</td>
                  <td>{formatDate(provider.created_at)}</td>
                  <td className="actions">
                    <Link className="btn btn-ghost btn-sm" to={`/providers/${provider.id}`}>
                      Настроить
                    </Link>
                    <button className="btn btn-danger btn-sm" type="button" onClick={() => void remove(provider)}>
                      Удалить
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>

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
              <small className="muted">
                Корень API (<code>https://api.openai.com</code>), база с версией
                (<code>https://api.z.ai/api/paas/v4</code>) или готовый endpoint
                (<code>.../chat/completions</code>).
              </small>
            </label>
            <label className="field">
              <span>Глобальный приоритет</span>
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
              <span>Сразу включить в пул</span>
            </label>

            <ReasoningFields
              mode={reasoningMode}
              paramsText={reasoningParamsText}
              onModeChange={setReasoningMode}
              onParamsChange={setReasoningParamsText}
            />

            {formError && <div className="alert alert-error">{formError}</div>}

            <div className="form-actions">
              <button className="btn" type="button" onClick={() => setModalOpen(false)}>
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
