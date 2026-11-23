import { NavLink } from 'react-router-dom';
import type { ReactNode } from 'react';

export default function Layout({ children }: { children: ReactNode }) {
  return (
    <div className="app">
      <aside className="sidebar">
        <div className="brand">
          <span className="brand-mark">LL</span>
          <div>
            <div className="brand-title">LLGW</div>
            <div className="brand-sub">Gateway Console</div>
          </div>
        </div>

        <nav className="nav">
          <NavLink to="/" end className={({ isActive }) => (isActive ? 'nav-link active' : 'nav-link')}>
            <span className="nav-icon">◉</span> Dashboard
          </NavLink>
          <NavLink
            to="/chats"
            className={({ isActive }) => (isActive ? 'nav-link active' : 'nav-link')}
          >
            <span className="nav-icon">✎</span> Чаты
          </NavLink>
          <NavLink
            to="/providers"
            className={({ isActive }) => (isActive ? 'nav-link active' : 'nav-link')}
          >
            <span className="nav-icon">▤</span> Провайдеры
          </NavLink>
        </nav>

        <div className="sidebar-footer">
          <div className="muted small">OpenAI-compatible API</div>
          <code>/v1/chat/completions</code>
          <code>/v1/models</code>
        </div>
      </aside>

      <main className="main">{children}</main>
    </div>
  );
}
