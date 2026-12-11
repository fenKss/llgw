import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import { createChatId, useChat } from '../chat/ChatContext';
import type { ChatMessage } from '../chat/ChatContext';
import type { Provider, UpstreamModel } from '../types';
import EmptyState from '../components/EmptyState';
import Icon from '../components/Icon';
import MessageContent from '../components/MessageContent';
import Modal from '../components/Modal';
import { useConfirm } from '../components/ConfirmDialog';
import { useToast } from '../components/Toast';
import { plural } from '../utils';

function messageTime(value: number): string {
  return new Date(value).toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' });
}

function contentToString(value: unknown): string {
  if (typeof value === 'string') {
    return value;
  }

  if (Array.isArray(value)) {
    return value
      .map((part) => {
        if (typeof part === 'string') {
          return part;
        }
        if (part !== null && typeof part === 'object') {
          const text = (part as { text?: unknown }).text;

          return typeof text === 'string' ? text : '';
        }

        return '';
      })
      .join('');
  }

  return '';
}

interface ChatChoice {
  text?: unknown;
  message?: { content?: unknown; reasoning_content?: unknown };
  delta?: { content?: unknown; reasoning_content?: unknown };
}

interface ChatPayload {
  error?: { message?: unknown };
  choices?: ChatChoice[];
}

function parsePayload(payload: unknown): ChatPayload {
  if (payload === null || typeof payload !== 'object') {
    throw new Error('Провайдер вернул некорректный ответ');
  }

  return payload as ChatPayload;
}

function errorMessage(payload: ChatPayload): string | null {
  const message = payload.error?.message;

  return typeof message === 'string' && message !== '' ? message : null;
}

function extractMessageContent(payload: unknown): string {
  const data = parsePayload(payload);
  const error = errorMessage(data);
  if (error !== null) {
    throw new Error(error);
  }

  const choice = data.choices?.[0];

  return (
    contentToString(choice?.message?.content) ||
    contentToString(choice?.message?.reasoning_content) ||
    contentToString(choice?.text)
  );
}

function extractStreamDelta(payload: unknown): string {
  const data = parsePayload(payload);
  const error = errorMessage(data);
  if (error !== null) {
    throw new Error(error);
  }

  const choice = data.choices?.[0];

  return (
    contentToString(choice?.delta?.content) ||
    contentToString(choice?.delta?.reasoning_content)
  );
}

async function readSseStream(
  response: Response,
  onDelta: (text: string) => void,
): Promise<void> {
  if (!response.body) {
    throw new Error('Браузер не поддерживает потоковый ответ');
  }

  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let buffer = '';

  const handleEvent = (raw: string) => {
    const dataLines = raw
      .split('\n')
      .filter((line) => line.startsWith('data:'))
      .map((line) => line.slice(5).trim());

    for (const data of dataLines) {
      if (data === '' || data === '[DONE]') {
        continue;
      }

      let payload: unknown;
      try {
        payload = JSON.parse(data);
      } catch {
        continue;
      }

      const delta = extractStreamDelta(payload);
      if (delta !== '') {
        onDelta(delta);
      }
    }
  };

  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) {
        break;
      }

      buffer += decoder.decode(value, { stream: true });
      buffer = buffer.replace(/\r\n/g, '\n');

      let boundary = buffer.indexOf('\n\n');
      while (boundary !== -1) {
        const raw = buffer.slice(0, boundary);
        buffer = buffer.slice(boundary + 2);
        handleEvent(raw);
        boundary = buffer.indexOf('\n\n');
      }
    }

    buffer += decoder.decode();
    if (buffer.trim() !== '') {
      handleEvent(buffer);
    }
  } finally {
    reader.releaseLock();
  }
}

export default function Chats() {
  const {
    sessions,
    activeId,
    activeSession,
    createSession,
    selectSession,
    deleteSession,
    resetSession,
    updateSession,
    addMessage,
    updateMessage,
  } = useChat();

  const notify = useToast().notify;
  const confirm = useConfirm();

  const [providers, setProviders] = useState<Provider[]>([]);
  const [providersError, setProvidersError] = useState<string | null>(null);

  const [models, setModels] = useState<UpstreamModel[]>([]);
  const [modelsLoading, setModelsLoading] = useState(false);
  const [modelsError, setModelsError] = useState<string | null>(null);
  const [modelFilter, setModelFilter] = useState('');

  const [input, setInput] = useState('');
  const [sendingIds, setSendingIds] = useState<string[]>([]);
  const [addError, setAddError] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);

  // Custom provider mode (test before register)
  const [customForm, setCustomForm] = useState({
    base_url: '',
    key: '',
  });
  const [customError, setCustomError] = useState<string | null>(null);
  const [customLoading, setCustomLoading] = useState(false);

  // Register custom provider modal
  const [registerOpen, setRegisterOpen] = useState(false);
  const [registerForm, setRegisterForm] = useState({
    name: '',
    priority: 100,
  });
  const [registerError, setRegisterError] = useState<string | null>(null);
  const [registerSaving, setRegisterSaving] = useState(false);

  const modelsCache = useRef<Map<string, UpstreamModel[]>>(new Map());
  const modelsRequest = useRef(0);
  const inFlight = useRef<Set<string>>(new Set());
  const abortControllers = useRef<Map<string, AbortController>>(new Map());
  const messagesRef = useRef<HTMLDivElement | null>(null);

  const providerId = activeSession?.providerId ?? '';
  const provider = providers.find((item) => item.id === providerId) ?? null;
  const isSending = activeSession !== null && sendingIds.includes(activeSession.id);

  const configuredModels = useMemo(
    () => new Set((provider?.models ?? []).map((model) => model.model_name)),
    [provider],
  );

  const loadProviders = useCallback(async () => {
    try {
      const response = await api.listProviders();
      setProviders(response.data);
      setProvidersError(null);
    } catch (exception) {
      setProvidersError(exception instanceof Error ? exception.message : String(exception));
    }
  }, []);

  const loadModels = useCallback(async (id: string, force = false) => {
    const requestId = ++modelsRequest.current;

    if (id === '') {
      setModels([]);
      setModelsError(null);
      setModelsLoading(false);

      return;
    }

    // Custom provider mode - use cached models or load from custom endpoint
    if (id === '__custom__') {
      const cached = modelsCache.current.get('__custom__');
      if (cached && !force) {
        setModels(cached);
        setModelsError(null);
        setModelsLoading(false);
        return;
      }

      if (!activeSession?.customProvider?.baseUrl || !activeSession?.customProvider?.key) {
        setModels([]);
        setModelsLoading(false);
        return;
      }

      setModelsLoading(true);
      setModelsError(null);

      try {
        const response = await api.listCustomModels({
          base_url: activeSession.customProvider.baseUrl,
          key: activeSession.customProvider.key,
        });
        if (requestId !== modelsRequest.current) {
          return;
        }

        modelsCache.current.set('__custom__', response.data);
        setModels(response.data);
      } catch (exception) {
        if (requestId !== modelsRequest.current) {
          return;
        }

        setModels([]);
        setModelsError(exception instanceof Error ? exception.message : String(exception));
      } finally {
        if (requestId === modelsRequest.current) {
          setModelsLoading(false);
        }
      }
      return;
    }

    const cached = modelsCache.current.get(id);
    if (cached && !force) {
      setModels(cached);
      setModelsError(null);
      setModelsLoading(false);

      return;
    }

    setModelsLoading(true);
    setModelsError(null);

    try {
      const response = await api.listUpstreamModels(id);
      if (requestId !== modelsRequest.current) {
        return;
      }

      modelsCache.current.set(id, response.data);
      setModels(response.data);
    } catch (exception) {
      if (requestId !== modelsRequest.current) {
        return;
      }

      setModels([]);
      setModelsError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      if (requestId === modelsRequest.current) {
        setModelsLoading(false);
      }
    }
  }, []);

  useEffect(() => {
    void loadProviders();
  }, [loadProviders]);

  useEffect(() => {
    setModelFilter('');
    setAddError(null);
    void loadModels(providerId);
  }, [providerId, loadModels]);

  useEffect(() => {
    setInput('');
    setAddError(null);
  }, [activeId]);

  useEffect(() => {
    const element = messagesRef.current;
    if (element) {
      element.scrollTop = element.scrollHeight;
    }
  }, [activeSession?.messages]);

  useEffect(
    () => () => {
      abortControllers.current.forEach((controller) => controller.abort());
      abortControllers.current.clear();
      inFlight.current.clear();
    },
    [],
  );

  const setSending = (id: string, value: boolean) => {
    setSendingIds((current) =>
      value
        ? current.includes(id)
          ? current
          : [...current, id]
        : current.filter((item) => item !== id),
    );
  };

  const changeProvider = (nextProviderId: string) => {
    if (!activeSession) {
      return;
    }

    if (nextProviderId === '__custom__') {
      setCustomForm({ base_url: '', key: '' });
      setModels([]);
      setCustomError(null);
      updateSession(activeSession.id, {
        providerId: '__custom__',
        model: '',
        customProvider: { baseUrl: '', key: '' },
      });
      return;
    }

    updateSession(activeSession.id, {
      providerId: nextProviderId,
      model: '',
      customProvider: null,
    });
  };

  const changeModel = (model: string) => {
    if (!activeSession) {
      return;
    }

    updateSession(activeSession.id, { model });
    setAddError(null);
  };

  const toggleStream = (stream: boolean) => {
    if (!activeSession) {
      return;
    }

    updateSession(activeSession.id, { stream });
  };

  const addToPool = async () => {
    if (!activeSession || providerId === '' || activeSession.model === '') {
      return;
    }

    const modelName = activeSession.model;
    setAdding(true);
    setAddError(null);

    try {
      await api.addModel(providerId, {
        model_name: modelName,
        priority: 100,
        supports_streaming: true,
      });
      await loadProviders();
      notify(`Модель «${modelName}» добавлена`);
    } catch (exception) {
      setAddError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setAdding(false);
    }
  };

  const loadCustomModels = async () => {
    if (!activeSession || !customForm.base_url.trim() || !customForm.key.trim()) {
      setCustomError('Заполните Base URL и ключ');
      return;
    }

    setCustomLoading(true);
    setCustomError(null);
    setModels([]);

    try {
      const response = await api.listCustomModels({
        base_url: customForm.base_url.trim(),
        key: customForm.key.trim(),
      });
      setModels(response.data);
      modelsCache.current.set('__custom__', response.data);
      updateSession(activeSession.id, {
        customProvider: {
          baseUrl: customForm.base_url.trim(),
          key: customForm.key.trim(),
        },
      });
      notify(
        `Загружено ${response.data.length} ${plural(response.data.length, [
          'модель',
          'модели',
          'моделей',
        ])}`,
      );
    } catch (exception) {
      setCustomError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setCustomLoading(false);
    }
  };

  const openRegisterModal = () => {
    if (!activeSession?.customProvider) return;
    setRegisterForm({
      name: '',
      priority: 100,
    });
    setRegisterError(null);
    setRegisterOpen(true);
  };

  const closeRegisterModal = () => {
    setRegisterOpen(false);
  };

  const submitRegister = async (event: FormEvent) => {
    event.preventDefault();
    if (!activeSession?.customProvider) return;

    setRegisterSaving(true);
    setRegisterError(null);

    try {
      const provider = await api.registerCustomProvider({
        name: registerForm.name,
        base_url: activeSession.customProvider.baseUrl,
        priority: registerForm.priority,
        is_active: true,
        key: activeSession.customProvider.key,
      });

      setRegisterOpen(false);
      await loadProviders();
      updateSession(activeSession.id, {
        providerId: provider.id,
        model: '',
        customProvider: null,
      });
      notify(`Провайдер «${provider.name}» создан, ключ привязан`);
    } catch (exception) {
      setRegisterError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setRegisterSaving(false);
    }
  };

  const send = async () => {
    if (!activeSession || providerId === '' || activeSession.model === '' || input.trim() === '') {
      return;
    }

    const session = activeSession;
    if (inFlight.current.has(session.id)) {
      return;
    }

    const text = input.trim();
    const userMessage: ChatMessage = {
      id: createChatId(),
      role: 'user',
      content: text,
      createdAt: Date.now(),
    };
    const assistantId = createChatId();

    const history = [...session.messages, userMessage]
      .filter((message) => !message.error && message.content.trim() !== '')
      .map((message) => ({ role: message.role, content: message.content }));

    addMessage(session.id, userMessage);
    addMessage(session.id, { id: assistantId, role: 'assistant', content: '', createdAt: Date.now() });
    setInput('');
    setAddError(null);

    inFlight.current.add(session.id);
    setSending(session.id, true);

    const controller = new AbortController();
    abortControllers.current.set(session.id, controller);

    try {
      const custom = session.customProvider;
      let response: Response;

      if (custom) {
        response = await api.chatWithCustom(
          {
            model: session.model,
            messages: history,
            stream: session.stream,
            base_url: custom.baseUrl,
            key: custom.key,
          },
          controller.signal,
        );
      } else {
        response = await api.chatWithProvider(
          providerId,
          {
            model: session.model,
            messages: history,
            stream: session.stream,
          },
          controller.signal,
        );
      }

      const contentType = response.headers.get('content-type') ?? '';

      if (contentType.includes('text/event-stream')) {
        await readSseStream(response, (delta) => {
          updateMessage(session.id, assistantId, (message) => ({
            content: message.content + delta,
          }));
        });

        updateMessage(session.id, assistantId, (message) => ({
          content: message.content === '' ? 'Провайдер вернул пустой ответ' : message.content,
          error: message.content === '',
        }));
      } else {
        const payload = (await response.json()) as unknown;
        const content = extractMessageContent(payload);

        updateMessage(session.id, assistantId, {
          content: content === '' ? 'Провайдер вернул пустой ответ' : content,
          error: content === '',
        });
      }
    } catch (exception) {
      const aborted = exception instanceof DOMException && exception.name === 'AbortError';

      if (aborted) {
        updateMessage(session.id, assistantId, (message) => ({
          content:
            message.content === ''
              ? 'Остановлено'
              : `${message.content}\n\nОстановлено`,
        }));
      } else {
        const message = exception instanceof Error ? exception.message : String(exception);
        updateMessage(session.id, assistantId, (current) => ({
          content:
            current.content === ''
              ? message
              : `${current.content}\n\nОшибка: ${message}`,
          error: true,
        }));
      }
    } finally {
      abortControllers.current.delete(session.id);
      inFlight.current.delete(session.id);
      setSending(session.id, false);
    }
  };

  const stop = () => {
    if (!activeSession) {
      return;
    }

    abortControllers.current.get(activeSession.id)?.abort();
  };

  const resetActive = async () => {
    if (!activeSession) {
      return;
    }

    if (activeSession.messages.length > 0) {
      const ok = await confirm({
        title: 'Очистить историю этого чата?',
        message: 'Сообщения будут удалены без возможности восстановления.',
        confirmLabel: 'Очистить',
        tone: 'danger',
      });
      if (!ok) {
        return;
      }
    }

    abortControllers.current.get(activeSession.id)?.abort();
    resetSession(activeSession.id);
    setAddError(null);
  };

  const removeSession = async (id: string) => {
    const session = sessions.find((item) => item.id === id);
    if (session && session.messages.length > 0) {
      const ok = await confirm({
        title: 'Удалить этот чат?',
        message: 'История сообщений будет удалена.',
        confirmLabel: 'Удалить',
        tone: 'danger',
      });
      if (!ok) {
        return;
      }
    }

    abortControllers.current.get(id)?.abort();
    abortControllers.current.delete(id);
    inFlight.current.delete(id);
    setSending(id, false);
    deleteSession(id);
  };

  const normalizedFilter = modelFilter.trim().toLowerCase();
  const filteredModels = normalizedFilter === ''
    ? models
    : models.filter((model) => model.id.toLowerCase().includes(normalizedFilter));

  const modelOptions = useMemo(() => {
    const options = filteredModels.map((model) => model.id);
    const selected = activeSession?.model ?? '';
    if (selected !== '' && !options.includes(selected)) {
      options.unshift(selected);
    }

    return options;
  }, [filteredModels, activeSession?.model]);

  const selectedInPool =
    activeSession !== null && activeSession.model !== '' && configuredModels.has(activeSession.model);

  const canSend =
    activeSession !== null &&
    providerId !== '' &&
    activeSession.model !== '' &&
    input.trim() !== '' &&
    !isSending;

  const submit = (event: FormEvent) => {
    event.preventDefault();
    void send();
  };

  const copyMessage = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text);
      notify('Скопировано');
    } catch {
      notify('Не удалось скопировать', 'error');
    }
  };

  return (
    <div className="page">
      <header className="page-head">
        <div>
          <h1>Чаты</h1>
          <p className="muted">Playground для проверки моделей. История не сохраняется.</p>
        </div>
        <div className="row">
          <button className="btn" type="button" onClick={() => createSession()}>
            <Icon name="plus" size={15} />
            Новый чат
          </button>
          <button
            className="btn"
            type="button"
            onClick={() => void resetActive()}
            disabled={!activeSession}
          >
            <Icon name="refresh" size={15} />
            Очистить чат
          </button>
        </div>
      </header>

      {providersError && (
        <div className="alert alert-error">
          <Icon name="alert" size={15} />
          <span>{providersError}</span>
        </div>
      )}

      <section className="chat-layout">
        <aside className="card chat-list">
          <div className="card-head">
            <h2>Чаты</h2>
            <span className="muted small">{sessions.length}</span>
          </div>

          {sessions.length === 0 ? (
            <EmptyState icon="chat" title="Чатов пока нет" description="Создайте новый чат." />
          ) : (
            <div className="chat-list-items">
              {sessions.map((session) => {
                const sessionProvider = providers.find(
                  (item) => item.id === session.providerId,
                );

                return (
                  <div
                    key={session.id}
                    className={`chat-list-item${session.id === activeId ? ' active' : ''}`}
                  >
                    <button
                      className="chat-list-main"
                      type="button"
                      onClick={() => selectSession(session.id)}
                    >
                      <span className="chat-list-title">{session.title}</span>
                      <span className="muted small chat-list-sub">
                        {sessionProvider
                          ? `${sessionProvider.name} · ${session.model || 'модель не выбрана'}`
                          : 'провайдер не выбран'}
                      </span>
                    </button>
                    <button
                      className="btn-icon"
                      type="button"
                      title="Удалить чат"
                      aria-label="Удалить чат"
                      onClick={() => void removeSession(session.id)}
                    >
                      <Icon name="x" size={14} />
                    </button>
                  </div>
                );
              })}
            </div>
          )}
        </aside>

        <div className="card chat-main">
          {!activeSession ? (
            <EmptyState
              icon="chat"
              title="Выберите чат"
              description="Или создайте новый, чтобы начать диалог."
              action={
                <button className="btn btn-primary" type="button" onClick={() => createSession()}>
                  <Icon name="plus" size={15} />
                  Новый чат
                </button>
              }
            />
          ) : (
            <>
              <div className="chat-controls">
                <label className="field">
                  <span>Провайдер</span>
                  <select
                    value={activeSession.providerId}
                    onChange={(event) => changeProvider(event.target.value)}
                  >
                    <option value="">Выберите провайдера</option>
                    <option value="__custom__">Custom (base_url и ключ)</option>
                    {providers.map((item) => (
                      <option key={item.id} value={item.id}>
                        {item.name}
                        {item.is_active ? '' : ' (выключен)'} · ключей:{' '}
                        {item.available_keys}/{item.keys_count}
                      </option>
                    ))}
                  </select>
                </label>

                {providerId === '__custom__' && (
                  <>
                    <div className="field grow">
                      <span>Base URL</span>
                      <input
                        value={customForm.base_url}
                        onChange={(event) => setCustomForm({ ...customForm, base_url: event.target.value })}
                        placeholder="https://api.example.com/v1"
                      />
                    </div>
                    <div className="field grow">
                      <span>API-ключ</span>
                      <input
                        type="password"
                        value={customForm.key}
                        onChange={(event) => setCustomForm({ ...customForm, key: event.target.value })}
                        placeholder="sk-..."
                      />
                    </div>
                    <div className="field chat-field-action">
                      <span>&nbsp;</span>
                      <button
                        className="btn btn-primary"
                        type="button"
                        onClick={loadCustomModels}
                        disabled={customLoading || !customForm.base_url.trim() || !customForm.key.trim()}
                      >
                        {customLoading ? 'Загрузка…' : 'Загрузить модели'}
                      </button>
                    </div>
                    {activeSession?.customProvider?.baseUrl && (
                      <div className="field chat-field-action">
                        <span>&nbsp;</span>
                        <button
                          className="btn"
                          type="button"
                          onClick={openRegisterModal}
                        >
                          Сохранить как провайдера
                        </button>
                      </div>
                    )}
                    {customError && (
                      <div className="field grow alert alert-error" style={{ minWidth: '100%' }}>
                        {customError}
                      </div>
                    )}
                  </>
                )}

                <label className="field grow">
                  <span>Поиск модели</span>
                  <input
                    value={modelFilter}
                    onChange={(event) => setModelFilter(event.target.value)}
                    placeholder="Например, qwen или gpt"
                    disabled={providerId === '' || modelsLoading}
                  />
                </label>

                <label className="field grow">
                  <span>
                    Модель{' '}
                    {models.length > 0 && (
                      <span className="muted">
                        ({filteredModels.length} из {models.length})
                      </span>
                    )}
                  </span>
                  <select
                    value={activeSession.model}
                    onChange={(event) => changeModel(event.target.value)}
                    disabled={providerId === '' || modelsLoading || modelOptions.length === 0}
                  >
                    <option value="">
                      {modelsLoading ? 'Загрузка…' : 'Выберите модель'}
                    </option>
                    {modelOptions.map((modelId) => (
                      <option key={modelId} value={modelId}>
                        {modelId}
                      </option>
                    ))}
                  </select>
                </label>

                <div className="field chat-field-action">
                  <span>&nbsp;</span>
                  <button
                    className="btn"
                    type="button"
                    onClick={() => void loadModels(providerId, true)}
                    disabled={providerId === '' || modelsLoading}
                  >
                    Обновить список
                  </button>
                </div>

                <div className="field chat-field-action">
                  <span>&nbsp;</span>
                  <button
                    className="btn"
                    type="button"
                    onClick={() => void addToPool()}
                    disabled={
                      activeSession.model === '' || selectedInPool || adding || providerId === ''
                    }
                    title={
                      selectedInPool
                        ? 'Модель уже добавлена в пул провайдера'
                        : 'Добавить выбранную модель в пул провайдера'
                    }
                  >
                    {selectedInPool ? 'Уже в пуле' : adding ? 'Добавление…' : 'Добавить в пул'}
                  </button>
                </div>

                <label className="checkbox chat-stream">
                  <input
                    type="checkbox"
                    checked={activeSession.stream}
                    onChange={(event) => toggleStream(event.target.checked)}
                  />
                  <span>Стриминг</span>
                </label>
              </div>

              {providers.length === 0 && !providersError && (
                <p className="muted small">
                  Провайдеров нет. <Link to="/providers">Добавьте первого</Link>, чтобы
                  начать чат.
                </p>
              )}

              {providerId !== '' && modelsLoading && (
                <p className="muted small">Загрузка моделей…</p>
              )}

              {modelsError && <div className="alert alert-error">{modelsError}</div>}
              {addError && <div className="alert alert-error">{addError}</div>}

              {providerId !== '' &&
                !modelsLoading &&
                !modelsError &&
                models.length === 0 && (
                  <p className="muted small">Провайдер не вернул список моделей.</p>
                )}

              {providerId === '' && (
                <p className="muted small">
                  Выберите провайдера — модели загрузятся автоматически.
                </p>
              )}

              <div className="chat-messages" ref={messagesRef}>
                {activeSession.messages.length === 0 ? (
                  <EmptyState
                    icon="chat"
                    title="Начните диалог"
                    description="Выберите модель и напишите сообщение."
                  />
                ) : (
                  activeSession.messages.map((message) => (
                    <div
                      key={message.id}
                      className={`chat-message chat-message-${message.role}${
                        message.error ? ' is-error' : ''
                      }`}
                    >
                      {message.role !== 'system' && (
                        <span className={`avatar${message.role === 'user' ? ' avatar-user' : ''}`}>
                          {message.role === 'user' ? 'Вы' : 'AI'}
                        </span>
                      )}
                      <div className="chat-message-body">
                        <div className="chat-message-meta">
                          <span>
                            {message.role === 'user'
                              ? 'Вы'
                              : message.role === 'assistant'
                                ? 'Ассистент'
                                : 'Система'}
                          </span>
                          <span>{messageTime(message.createdAt)}</span>
                          {message.content !== '' && (
                            <button
                              className="copy-btn"
                              type="button"
                              title="Скопировать"
                              aria-label="Скопировать сообщение"
                              onClick={() => void copyMessage(message.content)}
                            >
                              <Icon name="copy" size={12} />
                            </button>
                          )}
                        </div>
                        <div className="chat-bubble">
                          {message.content === '' ? (
                            <span className="chat-typing" aria-label="Формирует ответ">
                              <span />
                              <span />
                              <span />
                            </span>
                          ) : (
                            <MessageContent content={message.content} />
                          )}
                        </div>
                      </div>
                    </div>
                  ))
                )}
              </div>

              <form className="chat-composer" onSubmit={submit}>
                <textarea
                  value={input}
                  onChange={(event) => setInput(event.target.value)}
                  placeholder="Напишите сообщение…"
                  rows={3}
                  onKeyDown={(event) => {
                    if (event.key === 'Enter' && !event.shiftKey) {
                      event.preventDefault();
                      void send();
                    }
                  }}
                />
                <div className="chat-composer-actions">
                  <div className="chat-composer-hint">
                    <span>{activeSession.model !== '' ? activeSession.model : 'Модель не выбрана'}</span>
                    <span>
                      <span className="kbd">Enter</span> отправить
                    </span>
                    <span>
                      <span className="kbd">Shift+Enter</span> новая строка
                    </span>
                  </div>
                  <div className="row">
                    {isSending && (
                      <button className="btn btn-danger" type="button" onClick={stop}>
                        <Icon name="stop" size={14} />
                        Стоп
                      </button>
                    )}
                    <button className="btn btn-primary" type="submit" disabled={!canSend}>
                      <Icon name="send" size={14} />
                      {isSending ? 'Отправка…' : 'Отправить'}
                    </button>
                  </div>
                </div>
              </form>
            </>
          )}
        </div>
      </section>

      {registerOpen && (
        <Modal title="Сохранить как провайдера" onClose={closeRegisterModal}>
          <form className="form" onSubmit={submitRegister}>
            <label className="field">
              <span>Название</span>
              <input
                value={registerForm.name}
                onChange={(event) =>
                  setRegisterForm({ ...registerForm, name: event.target.value })
                }
                placeholder="Мой провайдер"
                required
                maxLength={100}
              />
            </label>
            <label className="field">
              <span>Base URL</span>
              <input
                value={activeSession?.customProvider?.baseUrl ?? ''}
                readOnly
              />
              <small className="field-hint">Из текущей сессии.</small>
            </label>
            <label className="field">
              <span>Приоритет</span>
              <input
                type="number"
                min={0}
                value={registerForm.priority}
                onChange={(event) =>
                  setRegisterForm({ ...registerForm, priority: Number(event.target.value) })
                }
              />
            </label>

            {registerError && (
              <div className="alert alert-error">
                <Icon name="alert" size={15} />
                <span>{registerError}</span>
              </div>
            )}

            <div className="form-actions">
              <button className="btn" type="button" onClick={closeRegisterModal}>
                Отмена
              </button>
              <button className="btn btn-primary" type="submit" disabled={registerSaving}>
                {registerSaving ? 'Сохранение…' : 'Создать провайдера'}
              </button>
            </div>
          </form>
        </Modal>
      )}
    </div>
  );
}
