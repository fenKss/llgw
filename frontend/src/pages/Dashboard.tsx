import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import EmptyState from '../components/EmptyState';
import Icon from '../components/Icon';
import LogsPanel from '../components/LogsPanel';
import StatusBadge from '../components/StatusBadge';
import type { Metrics } from '../types';
import { formatDate, formatRelative, plural, remainingLabel, timeLeft } from '../utils';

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
          <p className="muted">Обновляется каждые 10 секунд.</p>
        </div>
        <button className="btn" type="button" onClick={() => void load()}>
          <Icon name="refresh" size={15} />
          Обновить
        </button>
      </header>

      {error && (
        <div className="alert alert-error">
          <Icon name="alert" size={15} />
          <span>{error}</span>
        </div>
      )}

      {metrics && (
        <>
          <section className="stat-grid">
            <article className="card stat">
              <div className="stat-top">
                <span className="stat-label">Провайдеры</span>
                <span className="stat-icon">
                  <Icon name="server" size={15} />
                </span>
              </div>
              <strong className="stat-value">
                {metrics.providers.active}
                <span className="muted"> / {metrics.providers.total}</span>
              </strong>
              <span className="stat-sub">активных / всего</span>
            </article>
            <article className="card stat">
              <div className="stat-top">
                <span className="stat-label">Модели</span>
                <span className="stat-icon">
                  <Icon name="layers" size={15} />
                </span>
              </div>
              <strong className="stat-value">{metrics.models.length}</strong>
              <span className="stat-sub">доступно для model: auto</span>
            </article>
            <article className="card stat">
              <div className="stat-top">
                <span className="stat-label">Ключи</span>
                <span className="stat-icon stat-icon-green">
                  <Icon name="key" size={15} />
                </span>
              </div>
              <strong className="stat-value">
                {metrics.keys.available}
                <span className="muted"> / {metrics.keys.total}</span>
              </strong>
              <span className="stat-sub">доступно / всего</span>
            </article>
            <article className="card stat">
              <div className="stat-top">
                <span className="stat-label">Exhausted</span>
                <span className="stat-icon stat-icon-red">
                  <Icon name="alert" size={15} />
                </span>
              </div>
              <strong className="stat-value danger">{metrics.keys.exhausted}</strong>
              <span className="stat-sub">ключей исчерпали лимит</span>
            </article>
          </section>

          <section className="grid-2">
            <div className="card">
              <div className="card-head">
                <div>
                  <h2>Провайдеры</h2>
                  <p className="muted small">Порядок выбора задаёт приоритет.</p>
                </div>
                <Link className="btn btn-ghost btn-sm" to="/providers">
                  Все провайдеры
                  <Icon name="chevron-right" size={14} />
                </Link>
              </div>
              {metrics.provider_stats.length === 0 ? (
                <EmptyState
                  icon="server"
                  title="Провайдеров пока нет"
                  description="Добавьте провайдера, чтобы gateway начал обслуживать запросы."
                  action={
                    <Link className="btn btn-primary btn-sm" to="/providers">
                      <Icon name="plus" size={14} />
                      Добавить провайдера
                    </Link>
                  }
                />
              ) : (
                <div className="provider-list">
                  {metrics.provider_stats.map((provider) => (
                    <div className="provider-row" key={provider.id}>
                      <div className="provider-main">
                        <div className="provider-name">
                          <Link to={`/providers/${provider.id}`}>{provider.name}</Link>
                          {!provider.is_active && <span className="chip">выключен</span>}
                          {!provider.is_available && (
                            <span
                              className="chip chip-red"
                              title={`Недоступен до ${formatDate(provider.unavailable_until)}`}
                            >
                              недоступен
                            </span>
                          )}
                        </div>
                        <div className="provider-sub">
                          <span className="chip chip-accent">priority {provider.priority}</span>
                          <span>
                            {provider.models_count}{' '}
                            {plural(provider.models_count, ['модель', 'модели', 'моделей'])}
                          </span>
                          <span>·</span>
                          <span className="nowrap">
                            ключей: {provider.available_keys}/{provider.keys_count}
                          </span>
                        </div>
                      </div>
                      <div className="provider-side">
                        <StatusBadge status={provider.status} />
                        <Link className="btn btn-ghost btn-sm" to={`/providers/${provider.id}`}>
                          Открыть
                        </Link>
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </div>

            <div className="card">
              <div className="card-head">
                <div>
                  <h2>Модели</h2>
                  <p className="muted small">Источник: /v1/models</p>
                </div>
              </div>
              {metrics.models.length === 0 ? (
                <EmptyState
                  icon="layers"
                  title="Моделей пока нет"
                  description="Добавьте модели в настройках провайдера — они появятся здесь."
                />
              ) : (
                <div className="model-list">
                  {metrics.models.map((model) => (
                    <div className="model-row" key={model.id}>
                      <code title={model.id}>{model.id}</code>
                      <span className="model-providers">
                        {model.providers.map((provider) => provider.name).join(', ')}
                      </span>
                      {model.supports_streaming && (
                        <span className="chip chip-accent" title="Поддерживает стриминг">
                          SSE
                        </span>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </div>
          </section>

          <section className="card">
            <div className="card-head">
              <div>
                <h2>Ключи и rate limit</h2>
                <p className="muted small">Состояние лимитов по всем ключам пула.</p>
              </div>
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
              <EmptyState
                icon="key"
                title="Ключей пока нет"
                description="Добавьте API-ключ в настройках провайдера."
              />
            ) : (
              <table className="table table-keys">
                <thead>
                  <tr>
                    <th>Ключ</th>
                    <th>Провайдер</th>
                    <th>Остаток</th>
                    <th>Сброс</th>
                    <th>Последний запрос</th>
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
                      <td className="num">{remainingLabel(key.rate_limit_remaining)}</td>
                      <td title={formatDate(key.rate_limit_reset)}>{timeLeft(key.rate_limit_reset)}</td>
                      <td className="muted" title={formatDate(key.last_used_at)}>
                        {formatRelative(key.last_used_at)}
                      </td>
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
