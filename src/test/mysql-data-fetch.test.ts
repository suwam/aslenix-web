import { afterEach, describe, expect, it, vi } from "vitest";
import { createDataFetch } from "@/integrations/supabase/dataFetch";

const cloud = "https://app-test.supabase.co";
const key = "sb_publishable_test_only";

describe("MySQL data requests", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("sends contact form writes to the local MySQL API", async () => {
    const send = vi.fn(async () => new Response(null, { status: 204 }));
    vi.stubGlobal("fetch", send);
    const body = JSON.stringify({ name: "Local test", email: "test@example.com", message: "Hello" });
    await createDataFetch(cloud)(cloud + "/rest/v1/leads", {
      method: "POST", body, headers: { apikey: key, authorization: "Bearer " + key },
    });
    const [url, init] = send.mock.calls[0] as unknown as [URL, RequestInit];
    expect(url.pathname).toBe("/aslenix-api/index.php");
    expect(url.searchParams.get("resource")).toBe("leads");
    expect(init.body).toBe(body);
    expect(new Headers(init.headers).has("apikey")).toBe(false);
    expect(new Headers(init.headers).has("authorization")).toBe(false);
    expect(new Headers(init.headers).get("X-Aslenix-Request")).toBe("1");
  });

  it("preserves the selected fields and count with a same-origin cookie", async () => {
    const send = vi.fn(async () => new Response("[]"));
    vi.stubGlobal("fetch", send);
    await createDataFetch(cloud)(cloud + "/rest/v1/leads?select=id,name&limit=5", {
      headers: { authorization: "Bearer signed.test.token", prefer: "count=exact" },
    });
    const [url, init] = send.mock.calls[0] as unknown as [URL, RequestInit];
    expect(url.searchParams.get("select")).toBe("id,name");
    expect(url.searchParams.get("limit")).toBe("5");
    const headers = new Headers(init.headers);
    expect(headers.has("authorization")).toBe(false);
    expect(init.credentials).toBe("same-origin");
    expect(headers.get("prefer")).toBe("count=exact");
  });

  it("leaves independent Storage and Functions requests directed to their own service", async () => {
    const send = vi.fn(async () => new Response("{}"));
    vi.stubGlobal("fetch", send);
    const request = createDataFetch(cloud);
    for (const path of ["/functions/v1/ai-content", "/storage/v1/object/media/file.jpg"]) {
      await request(cloud + path);
      expect(send).toHaveBeenLastCalledWith(cloud + path, undefined);
    }
  });
});
