import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import Icon from './Icon';

interface ConfirmOptions {
  title: string;
  message?: ReactNode;
  confirmLabel?: string;
  cancelLabel?: string;
  tone?: 'default' | 'danger';
}

interface ConfirmContextValue {
  confirm: (options: ConfirmOptions) => Promise<boolean>;
}

const ConfirmContext = createContext<ConfirmContextValue | null>(null);

export function ConfirmProvider({ children }: { children: ReactNode }) {
  const [options, setOptions] = useState<ConfirmOptions | null>(null);
  const resolver = useRef<((value: boolean) => void) | null>(null);

  const settle = useCallback((value: boolean) => {
    resolver.current?.(value);
    resolver.current = null;
    setOptions(null);
  }, []);

  const confirm = useCallback((next: ConfirmOptions) => {
    if (resolver.current) {
      resolver.current(false);
    }

    setOptions(next);

    return new Promise<boolean>((resolve) => {
      resolver.current = resolve;
    });
  }, []);

  useEffect(() => {
    if (!options) {
      return;
    }

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        settle(false);
      }
    };

    window.addEventListener('keydown', onKeyDown);

    return () => window.removeEventListener('keydown', onKeyDown);
  }, [options, settle]);

  const value = useMemo(() => ({ confirm }), [confirm]);

  return (
    <ConfirmContext.Provider value={value}>
      {children}
      {options && (
        <div className="modal-overlay" onClick={() => settle(false)} role="presentation">
          <div
            className="modal modal-confirm"
            role="dialog"
            aria-modal="true"
            aria-labelledby="confirm-title"
            onClick={(event) => event.stopPropagation()}
          >
            <div className={`confirm-icon confirm-icon-${options.tone ?? 'default'}`}>
              <Icon name={options.tone === 'danger' ? 'alert' : 'spark'} size={20} />
            </div>
            <div className="confirm-body">
              <h2 id="confirm-title">{options.title}</h2>
              {options.message && <div className="confirm-message">{options.message}</div>}
            </div>
            <div className="confirm-actions">
              <button className="btn btn-ghost" type="button" onClick={() => settle(false)}>
                {options.cancelLabel ?? 'Отмена'}
              </button>
              <button
                className={`btn ${options.tone === 'danger' ? 'btn-danger' : 'btn-primary'}`}
                type="button"
                autoFocus
                onClick={() => settle(true)}
              >
                {options.confirmLabel ?? 'Подтвердить'}
              </button>
            </div>
          </div>
        </div>
      )}
    </ConfirmContext.Provider>
  );
}

export function useConfirm(): ConfirmContextValue['confirm'] {
  const value = useContext(ConfirmContext);
  if (value === null) {
    throw new Error('useConfirm must be used inside ConfirmProvider');
  }

  return value.confirm;
}
