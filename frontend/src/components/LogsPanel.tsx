import { Fragment, useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import type { RequestLog } from '../types';
import { formatDate, msLabel, plural } from '../utils';
import { useConfirm } from './ConfirmDialog';
import EmptyState from './EmptyState';
import Icon from './Icon';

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

interface LogsPanelProps {
  /** Если задан — показываем лог одного провайдера, иначе общий лог всех провайдеров. */
  providerId?: string;
  defaultLimit?: number;
  /** Автообновление лога, мс. */
  autoRefreshMs?: number;
  title?: string;
}

/**
 * Таблица последних обращений через прокси. Один и тот же вид в карточке
 * провайдера и на главном Dashboard.
 */
export default function LogsPanel({
  providerId,
  defaultLimit = 50,
  autoRefreshMs,
  title = 'Журнал запросов',
}: LogsPanelProps) {
  const confirm = useConfirm();

  const [logs, setLogs] = useState<RequestLog[]>([]);
  const [logsTotal, setLogsTotal] = useState(0);
  const [logsLoading, setLogsLoading] = useState(false);
  const [logsError, setLogsError] = useState<string | null>(null);
  const [onlyErrors, setOnlyErrors] = useState(false);
  const [logLimit, setLogLimit] = useState(defaultLimit);
  const [retentionDays, setRetentionDays] = useState<number | null>(null);
  const [expandedLog, setExpandedLog] = useState<string | null>(null);
  const [clearing, setClearing] = useState(false);

  const loadLogs = useCallback(async () => {
    setLogsLoading(true);
    setLogsError(null);

    try {
      const page = providerId
        ? await api.listLogs(providerId, { limit: logLimit, onlyErrors })
        : await api.listAllLogs({ limit: logLimit, onlyErrors });
      setLogs(page.data);
      setLogsTotal(page.total);
      setRetentionDays(page.retention_days);
    } catch (exception) {
      setLogsError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setLogsLoading(false);
    }
  }, [providerId, logLimit, onlyErrors]);

  useEffect(() => {
    void loadLogs();
  }, [loadLogs]);

  useEffect(() => {
    if (!autoRefreshMs) {
      return;
    }

    const timer = window.setInterval(() => void loadLogs(), autoRefreshMs);

    return () => window.clearInterval(timer);
  }, [autoRefreshMs, loadLogs]);

  const clearLogs = async () => {
    if (!providerId) {
      return;
    }

    const ok = await confirm({
      title: 'Очистить журнал провайдера?',
      message: 'Записи о запросах будут удалены без возможности восстановления.',
      confirmLabel: 'Очистить',
      tone: 'danger',
    });
    if (!ok) {
      return;
    }

    setClearing(true);
    setLogsError(null);

    try {
      await api.clearLogs(providerId);
      setExpandedLog(null);
      await loadLogs();
    } catch (exception) {
      setLogsError(exception instanceof Error ? exception.message : String(exception));
    } finally {
      setClearing(false);
    }
  };

  const columns = providerId ? 7 : 8;

  return (
    <section className="card">
      <div className="card-head">
        <div>
          <h2>{title}</h2>
          <p className="muted small">
            Тело ответа сохраняется только при ошибке.
            {retentionDays !== null ? ` Хранение — ${retentionDays} дн.` : ''}
          </p>
        </div>
        <div className="row log-filters">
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
            <Icon name="refresh" size={14} />
            Обновить
          </button>
          {providerId && (
            <button
              className="btn btn-danger btn-sm"
              type="button"
              onClick={() => void clearLogs()}
              disabled={clearing || logsLoading}
            >
              <Icon name="trash" size={14} />
              Очистить
            </button>
          )}
        </div>
      </div>

      {logsError && (
        <div className="alert alert-error">
          <Icon name="alert" size={15} />
          <span>{logsError}</span>
        </div>
      )}

      {logs.length === 0 ? (
        logsLoading ? (
          <EmptyState icon="clock" title="Загрузка…" />
        ) : (
          <EmptyState
            icon={onlyErrors ? 'shield' : 'inbox'}
            title={onlyErrors ? 'Ошибок нет' : 'Запросов пока нет'}
            description={
              onlyErrors
                ? providerId
                  ? 'Все запросы к провайдеру прошли успешно.'
                  : 'Все запросы прошли успешно.'
                : providerId
                  ? 'К этому провайдеру ещё не обращались.'
                  : 'Через прокси ещё не проходило запросов.'
            }
          />
        )
      ) : (
        <table className="table">
          <thead>
            <tr>
              <th>Время</th>
              {!providerId && <th>Провайдер</th>}
              <th>Статус</th>
              <th>Модель</th>
              <th>Ключ</th>
              <th>Длительность</th>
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
                    {!providerId && (
                      <td>
                        {log.provider_id ? (
                          <Link to={`/providers/${log.provider_id}`}>{log.provider_name ?? '—'}</Link>
                        ) : (
                          <span className="muted">—</span>
                        )}
                      </td>
                    )}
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
                    <td className="muted num">{msLabel(log.duration_ms)}</td>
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
                      <td colSpan={columns}>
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
          Показано {logs.length} из {logsTotal}{' '}
          {onlyErrors ? plural(logsTotal, ['ошибки', 'ошибок', 'ошибок']) : plural(logsTotal, ['записи', 'записей', 'записей'])}
        </p>
      )}
    </section>
  );
}
