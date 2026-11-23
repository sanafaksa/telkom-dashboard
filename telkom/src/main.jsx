import React, { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import App from './App.jsx';
import { ThemeProvider } from './context/ThemeContext';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MotionConfig } from 'framer-motion';
import './index.css';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 60_000,
      refetchOnWindowFocus: false,
      retry: (count, err) => (err?.status ?? 500) >= 500 && count < 2, // 401/404/422 tidak di-retry
    },
  },
})

createRoot(document.getElementById('root')).render(
  <StrictMode>
    {/* Animasi selalu aktif: reducedMotion="never" mengabaikan preferensi OS/browser di seluruh app. */}
    <MotionConfig reducedMotion="never">
    <QueryClientProvider client={queryClient}>
      <ThemeProvider>
        <BrowserRouter>
          <App />
        </BrowserRouter>
      </ThemeProvider>
    </QueryClientProvider>
    </MotionConfig>
  </StrictMode>
);
