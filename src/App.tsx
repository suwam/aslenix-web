import { BrowserRouter, Route, Routes } from "react-router-dom";
import { Suspense, lazy, useEffect, useState } from "react";
import Index from "./pages/Index.tsx";

const NotFound = lazy(() => import("./pages/NotFound.tsx"));
const AdminRoutes = lazy(() => import("./pages/admin/AdminRoutes"));
const ToastHosts = lazy(() => import("@/components/ToastHosts").then((module) => ({ default: module.ToastHosts })));

const RouteFallback = () => (
  <div className="min-h-screen bg-background flex items-center justify-center">
    <div className="w-10 h-10 rounded-full border-2 border-accent/30 border-t-accent animate-spin" />
  </div>
);

const DeferredToastHosts = () => {
  const [ready, setReady] = useState(false);

  useEffect(() => {
    const scheduleIdle = window.requestIdleCallback ?? ((callback: IdleRequestCallback) => window.setTimeout(callback, 1200));
    const cancelIdle = window.cancelIdleCallback ?? window.clearTimeout;
    const id = scheduleIdle(() => setReady(true));
    return () => cancelIdle(id as never);
  }, []);

  return ready ? (
    <Suspense fallback={null}>
      <ToastHosts />
    </Suspense>
  ) : null;
};

const App = () => (
  <>
    <BrowserRouter>
      <Suspense fallback={<RouteFallback />}>
        <Routes>
          <Route path="/" element={<Index />} />
          <Route path="/admin/*" element={<AdminRoutes />} />
          <Route path="*" element={<NotFound />} />
        </Routes>
      </Suspense>
    </BrowserRouter>
    <DeferredToastHosts />
  </>
);

export default App;
