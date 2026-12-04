import { useEffect, useRef, useState } from "react";

const TABLE_EVENT = "aslenix:table-updated";

export function notifyTableUpdated(table: string) {
  if (typeof window !== "undefined") {
    window.dispatchEvent(new CustomEvent(TABLE_EVENT, { detail: { table } }));
  }
}

export function useTableData<T>(
  fetcher: () => Promise<T>,
  tables: string[],
  deps: unknown[] = [],
  refreshMs = 60_000,
) {
  const [data, setData] = useState<T | null>(null);
  const tableKey = JSON.stringify(tables);
  const fetcherRef = useRef(fetcher);
  fetcherRef.current = fetcher;

  useEffect(() => {
    const watchedTables = JSON.parse(tableKey) as string[];
    let mounted = true;
    let loading = false;

    const load = async () => {
      if (loading) return;
      loading = true;
      try {
        const result = await fetcherRef.current();
        if (mounted) setData(result);
      } catch {
        // Keep the last successful result during a temporary connection failure.
      } finally {
        loading = false;
      }
    };

    const refreshVisible = () => {
      if (document.visibilityState === "visible") void load();
    };
    const onTableEvent = (event: Event) => {
      const table = (event as CustomEvent<{ table?: string }>).detail?.table;
      if (!table || watchedTables.includes(table)) void load();
    };

    void load();
    const timer = window.setInterval(refreshVisible, refreshMs);
    window.addEventListener(TABLE_EVENT, onTableEvent);
    window.addEventListener("focus", refreshVisible);
    document.addEventListener("visibilitychange", refreshVisible);

    return () => {
      mounted = false;
      window.clearInterval(timer);
      window.removeEventListener(TABLE_EVENT, onTableEvent);
      window.removeEventListener("focus", refreshVisible);
      document.removeEventListener("visibilitychange", refreshVisible);
    };
  }, [tableKey, refreshMs, ...deps]);

  return data;
}
