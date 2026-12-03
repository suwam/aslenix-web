import { useEffect, useMemo, useRef, useState } from "react";
import { supabase } from "@/integrations/supabase/client";

const TABLE_EVENT = "aslenix:table-updated";

/** Notify same-tab listeners when an admin page modifies a table. */
export function notifyTableUpdated(table: string) {
  if (typeof window === "undefined") return;
  window.dispatchEvent(new CustomEvent(TABLE_EVENT, { detail: { table } }));
}

export function useSupabaseRealtime<T>(fetcher: () => Promise<T>, tables: string[], deps: unknown[] = []) {
  const [data, setData] = useState<T | null>(null);
  const channelId = useRef(Math.random().toString(36).slice(2));
  const tablesKey = useMemo(() => JSON.stringify(tables), [tables]);
  const fetcherRef = useRef(fetcher);
  fetcherRef.current = fetcher;

  useEffect(() => {
    let mounted = true;

    const load = async () => {
      try {
        const result = await fetcherRef.current();
        if (!mounted) return;
        setData(result);
      } catch {
        // Keep existing data on transient network errors
      }
    };

    load();

    if (tables.length === 0) {
      return () => {
        mounted = false;
      };
    }

    const channel = supabase.channel(`realtime-${tables.join("-")}-${channelId.current}`);
    tables.forEach((table) => {
      channel.on("postgres_changes", { event: "*", schema: "public", table }, () => {
        load();
      });
    });
    channel.subscribe();

    const onTableEvent = (event: Event) => {
      const custom = event as CustomEvent<{ table?: string }>;
      if (!custom.detail?.table || tables.includes(custom.detail.table)) {
        load();
      }
    };

    const onFocus = () => {
      load();
    };

    const onVisibilityChange = () => {
      if (document.visibilityState === "visible") {
        load();
      }
    };

    window.addEventListener(TABLE_EVENT, onTableEvent);
    window.addEventListener("focus", onFocus);
    document.addEventListener("visibilitychange", onVisibilityChange);

    return () => {
      mounted = false;
      window.removeEventListener(TABLE_EVENT, onTableEvent);
      window.removeEventListener("focus", onFocus);
      document.removeEventListener("visibilitychange", onVisibilityChange);
      supabase.removeChannel(channel);
    };
  }, [tablesKey, ...deps]);

  return data;
}
