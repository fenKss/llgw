import { createContext, useCallback, useContext, useMemo, useState } from 'react';
import type { ReactNode } from 'react';

export type ChatRole = 'user' | 'assistant' | 'system';

export interface ChatMessage {
  id: string;
  role: ChatRole;
  content: string;
  createdAt: number;
  error?: boolean;
}

export interface ChatSession {
  id: string;
  title: string;
  providerId: string;
  model: string;
  stream: boolean;
  messages: ChatMessage[];
  createdAt: number;
  /** Для кастомного провайдера, добавленного вручную */
  customProvider?: {
    baseUrl: string;
    key: string;
  } | null;
}

export const DEFAULT_CHAT_TITLE = 'Новый чат';

function newId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
}

function newSession(): ChatSession {
  return {
    id: newId(),
    title: DEFAULT_CHAT_TITLE,
    providerId: '',
    model: '',
    stream: true,
    messages: [],
    createdAt: Date.now(),
    customProvider: null,
  };
}

interface ChatState {
  sessions: ChatSession[];
  activeId: string | null;
}

interface ChatContextValue {
  sessions: ChatSession[];
  activeId: string | null;
  activeSession: ChatSession | null;
  createSession: () => string;
  selectSession: (id: string) => void;
  deleteSession: (id: string) => void;
  resetSession: (id: string) => void;
  updateSession: (
    id: string,
    patch: Partial<
      Pick<ChatSession, 'providerId' | 'model' | 'stream' | 'customProvider'>
    >,
  ) => void;
  addMessage: (sessionId: string, message: ChatMessage) => void;
  updateMessage: (
    sessionId: string,
    messageId: string,
    patch: Partial<ChatMessage> | ((message: ChatMessage) => Partial<ChatMessage>),
  ) => void;
}

const ChatContext = createContext<ChatContextValue | null>(null);

export function ChatProvider({ children }: { children: ReactNode }) {
  const [state, setState] = useState<ChatState>(() => {
    const session = newSession();

    return { sessions: [session], activeId: session.id };
  });

  const createSession = useCallback(() => {
    const session = newSession();
    setState((current) => ({
      sessions: [...current.sessions, session],
      activeId: session.id,
    }));

    return session.id;
  }, []);

  const selectSession = useCallback((id: string) => {
    setState((current) => ({ ...current, activeId: id }));
  }, []);

  const deleteSession = useCallback((id: string) => {
    setState((current) => {
      const sessions = current.sessions.filter((session) => session.id !== id);
      const activeId = current.activeId === id ? (sessions[0]?.id ?? null) : current.activeId;

      return { sessions, activeId };
    });
  }, []);

  const resetSession = useCallback((id: string) => {
    setState((current) => ({
      ...current,
      sessions: current.sessions.map((session) =>
        session.id === id
          ? { ...session, title: DEFAULT_CHAT_TITLE, messages: [] }
          : session,
      ),
    }));
  }, []);

  const updateSession = useCallback(
    (
      id: string,
      patch: Partial<
        Pick<
          ChatSession,
          'providerId' | 'model' | 'stream' | 'customProvider'
        >
      >,
    ) => {
      setState((current) => ({
        ...current,
        sessions: current.sessions.map((session) =>
          session.id === id ? { ...session, ...patch } : session,
        ),
      }));
    },
    [],
  );

  const addMessage = useCallback((sessionId: string, message: ChatMessage) => {
    setState((current) => ({
      ...current,
      sessions: current.sessions.map((session) => {
        if (session.id !== sessionId) {
          return session;
        }

        const title =
          session.title === DEFAULT_CHAT_TITLE && message.role === 'user'
            ? message.content.trim().slice(0, 60) || DEFAULT_CHAT_TITLE
            : session.title;

        return { ...session, title, messages: [...session.messages, message] };
      }),
    }));
  }, []);

  const updateMessage = useCallback(
    (
      sessionId: string,
      messageId: string,
      patch: Partial<ChatMessage> | ((message: ChatMessage) => Partial<ChatMessage>),
    ) => {
      setState((current) => ({
        ...current,
        sessions: current.sessions.map((session) => {
          if (session.id !== sessionId) {
            return session;
          }

          return {
            ...session,
            messages: session.messages.map((message) => {
              if (message.id !== messageId) {
                return message;
              }

              const next = typeof patch === 'function' ? patch(message) : patch;

              return { ...message, ...next };
            }),
          };
        }),
      }));
    },
    [],
  );

  const activeSession = state.sessions.find((session) => session.id === state.activeId) ?? null;

  const value = useMemo<ChatContextValue>(
    () => ({
      sessions: state.sessions,
      activeId: state.activeId,
      activeSession,
      createSession,
      selectSession,
      deleteSession,
      resetSession,
      updateSession,
      addMessage,
      updateMessage,
    }),
    [
      state.sessions,
      state.activeId,
      activeSession,
      createSession,
      selectSession,
      deleteSession,
      resetSession,
      updateSession,
      addMessage,
      updateMessage,
    ],
  );

  return <ChatContext.Provider value={value}>{children}</ChatContext.Provider>;
}

export function useChat(): ChatContextValue {
  const value = useContext(ChatContext);
  if (value === null) {
    throw new Error('useChat must be used inside ChatProvider');
  }

  return value;
}

/** id сообщения/чата для оптимистичных обновлений в UI. */
export function createChatId(): string {
  return newId();
}
