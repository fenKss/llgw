import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import LogsPanel from '../components/LogsPanel';
import StatusBadge from '../components/StatusBadge';
import type { Metrics } from '../types';
import { formatDate, remainingLabel, timeLeft } from '../utils';

export default function Dashboard() {
  const [metrics, setMetrics] = useState<Metrics | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      setMetrics(await api.metrics());
      setError(null);
    } catch (exception) {
      setError(exception instanceof Error ? exception.message : String(exception));
    }
  }, []);

  useEffect(() => {
    void load();
    const timer = window.setInterval(() => void load(), 10_000);

    return () => window.clearInterval(timer);
  }, [load]);

  return (
    <div className="page">
      <header className="page-head">
        <div>
          <h1>Dashboard</h1>
          <p className="muted">
            Состояние пула провайдеров и лимитов. Обновление каждые 10 секунд.
          </p>
        </div>
        <button className="btn" type="button" onClick={() => void load()}>
          Обновить
        </button>
      </header>

      {error && <div className="alert alert-error">{error}</div>}

      {metrics && (
        <>
          <section className="stat-grid">
            <article className="card stat">
              <span className="stat-label">Провайдеры</span>
              <strong className="stat-value">
                {metrics.providers.active}
                <span className="muted"> / {metrics.providers.total}</span>
              </strong>
              <span className="muted small">активных / всего</span>
            </article>
            <article className="card stat">
              <span className="stat-label">Модели</span>
              <strong className="stat-value">{metrics.models.length}</strong>
              <span className="muted small">доступно через auto</span>
            </article>
            <article className="card stat">
              <span className="stat-label">Ключи</span>
              <strong className="stat-value">
                {metrics.keys.available}
                <span className="muted"> / {metrics.keys.total}</span>
              </strong>
              <span className="muted small">доступно / всего</span>
            </article>
            <article className="card stat">
              <span className="stat-label">Исчерпано</span>
              <strong className="stat-value danger">{metrics.keys.exhausted}</strong>
              <span className="muted small">ключей помечено exhausted</span>
            </article>
          </section>

          <section className="grid-2">
            <div className="card">
              <div className="card-head">
                <h2>Провайдеры</h2>
                <Link className="btn btn-ghost" to="/providers">
                  Управление
                </Link>
              </div>
              {metrics.provider_stats.length === 0 ? (
                <p className="empty">
                  Провайдеров пока нет. <Link to="/providers">Добавьте первого</Link>.
                </p>
              ) : (
                <table className="table">
                  <thead>
                    <tr>
                      <th>Провайдер</th>
                      <th>Приоритет</th>
                      <th>Модели</th>
                      <th>Ключи</th>
                      <th>Статус</th>
                    </tr>
                  </thead>
                  <tbody>
                    {metrics.provider_stats.map((provider) => (
                      <tr key={provider.id}>
                        <td>
                          <Link to={`/providers/${provider.id}`}>{provider.name}</Link>
                          {!provider.is_active && <span className="tag">off</span>}
                          {!provider.is_available && (
                            <span
                              className="badge badge-red badge-inline"
                              title={`Недоступен до ${formatDate(provider.unavailable_until)}`}
                            >
                              502 cooldown
                            </span>
                          )}
                        </td>
                        <td>{provider.priority}</td>
                        <td>{provider.models_count}</td>
                        <td>
                          {provider.available_keys} / {provider.keys_count}
                        </td>
                        <td>
                          <StatusBadge status={provider.status} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </div>

            <div className="card">
              <div className="card-head">
                <h2>Модели</h2>
                <span className="muted small">агрегация /v1/models</span>
              </div>
              {metrics.models.length === 0 ? (
                <p className="empty">Модели ещё не настроены.</p>
              ) : (
                <table className="table">
                  <thead>
                    <tr>
                      <th>Модель</th>
                      <th>Провайдеры</th>
                      <th>Stream</th>
                    </tr>
                  </thead>
                  <tbody>
                    {metrics.models.map((model) => (
                      <tr key={model.id}>
                        <td>
                          <code>{model.id}</code>
                        </td>
                        <td>{model.providers.map((provider) => provider.name).join(', ')}</td>
                        <td>{model.supports_streaming ? '✓' : '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </div>
          </section>

          <section className="card">
            <div className="card-head">
              <h2>Ключи и rate limit</h2>
              <div className="legend">
                <span className="legend-item">
                  <span className="dot dot-green" /> доступен
                </span>
                <span className="legend-item">
                  <span className="dot dot-yellow" /> лимит на исходе
                </span>
                <span className="legend-item">
                  <span className="dot dot-red" /> exhausted
                </span>
              </div>
            </div>
            {metrics.keys_detail.length === 0 ? (
              <p className="empty">Ключей пока нет.</p>
            ) : (
              <table className="table">
                <thead>
                  <tr>
                    <th>Ключ</th>
                    <th>Провайдер</th>
                    <th>Остаток</th>
                    <th>Сброс через</th>
                    <th>Последнее использование</th>
                    <th>Статус</th>
                  </tr>
                </thead>
                <tbody>
                  {metrics.keys_detail.map((key) => (
                    <tr key={key.id}>
                      <td>
                        <code>{key.key_preview}</code>
                      </td>
                      <td>
                        <Link to={`/providers/${key.provider_id}`}>{key.provider_name}</Link>
                      </td>
                      <td>{remainingLabel(key.rate_limit_remaining)}</td>
                      <td title={formatDate(key.rate_limit_reset)}>{timeLeft(key.rate_limit_reset)}</td>
                      <td>{formatDate(key.last_used_at)}</td>
                      <td>
                        <StatusBadge status={key.status} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>

          <LogsPanel title="Последние запросы" defaultLimit={25} autoRefreshMs={10_000} />
        </>
      )}
    </div>
  );
}
