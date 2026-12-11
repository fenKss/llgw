import { Navigate, Route, Routes } from 'react-router-dom';
import { ChatProvider } from './chat/ChatContext';
import { ConfirmProvider } from './components/ConfirmDialog';
import Layout from './components/Layout';
import { ToastProvider } from './components/Toast';
import Chats from './pages/Chats';
import Dashboard from './pages/Dashboard';
import Providers from './pages/Providers';
import ProviderDetail from './pages/ProviderDetail';

export default function App() {
  return (
    <ToastProvider>
      <ConfirmProvider>
        <ChatProvider>
          <Layout>
            <Routes>
              <Route path="/" element={<Dashboard />} />
              <Route path="/chats" element={<Chats />} />
              <Route path="/providers" element={<Providers />} />
              <Route path="/providers/:id" element={<ProviderDetail />} />
              <Route path="*" element={<Navigate to="/" replace />} />
            </Routes>
          </Layout>
        </ChatProvider>
      </ConfirmProvider>
    </ToastProvider>
  );
}
