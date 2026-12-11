import { NavLink } from 'react-router-dom';
import type { ReactNode } from 'react';
import Icon from './Icon';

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
          <div className="nav-label">Меню</div>
          <NavLink
            to="/"
            end
            className={({ isActive }) => (isActive ? 'nav-link active' : 'nav-link')}
          >
            <Icon name="dashboard" className="nav-icon" />
            Dashboard
          </NavLink>
          <NavLink
            to="/chats"
            className={({ isActive }) => (isActive ? 'nav-link active' : 'nav-link')}
          >
            <Icon name="chat" className="nav-icon" />
            Чаты
          </NavLink>
          <NavLink
            to="/providers"
            className={({ isActive }) => (isActive ? 'nav-link active' : 'nav-link')}
          >
            <Icon name="provider" className="nav-icon" />
            Провайдеры
          </NavLink>
        </nav>

        <div className="sidebar-footer">
          <div className="sidebar-footer-head">
            <Icon name="bolt" size={13} />
            <span>OpenAI-compatible API</span>
          </div>
          <code>/v1/chat/completions</code>
          <code>/v1/models</code>
        </div>
      </aside>

      <main className="main">{children}</main>
    </div>
  );
}
