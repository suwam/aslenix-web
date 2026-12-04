export function createDataFetch(cloudUrl: string): typeof fetch {
  const cloudOrigin = new URL(cloudUrl).origin;

  return async (input, init) => {
    const request = input instanceof Request ? input : null;
    const url = new URL(request?.url ?? String(input), window.location.origin);
    const prefix = "/rest/v1/";
    if (url.origin !== cloudOrigin || !url.pathname.startsWith(prefix)) {
      return fetch(input, init);
    }

    const api = new URL("/aslenix-api/index.php", window.location.origin);
    api.search = url.search;
    api.searchParams.set("resource", url.pathname.slice(prefix.length));
    const headers = new Headers(init?.headers ?? request?.headers);
    headers.delete("apikey");
    headers.delete("authorization");
    const method = (init?.method ?? request?.method ?? "GET").toUpperCase();
    const writing = method !== "GET" && method !== "HEAD";
    if (writing) headers.set("X-Aslenix-Request", "1");
    const body = init?.body ?? (request && writing ? await request.clone().text() : undefined);
    return fetch(api, {
      ...init,
      method,
      body,
      headers,
      signal: init?.signal ?? request?.signal,
      credentials: "same-origin",
      cache: "no-store",
    });
  };
}
