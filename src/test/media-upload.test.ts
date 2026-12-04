import { afterEach, describe, expect, it, vi } from "vitest";
import { MEDIA_UPLOAD_LIMITS, uploadMedia } from "@/lib/media-upload";

describe("Nest Nepal media upload", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("uses the signed-in origin, retries a lost chunk response and returns the published media URL", async () => {
    let retried = false;
    const received: number[] = [];
    const media = { public_url: "https://aslenix.tech/aslenix-api/media.php?file=fixture.mp4" };
    const progress = vi.fn();
    const fetchMock = vi.fn(async (path: string, init: RequestInit) => {
      expect(path.startsWith("/aslenix-api/index.php?")).toBe(true);
      expect(init.credentials).toBe("same-origin");
      expect(new Headers(init.headers).get("X-Aslenix-Request")).toBe("1");
      const query = new URL(path, "https://aslenix.tech").searchParams;
      if (query.get("media") === "start") {
        expect(JSON.parse(String(init.body))).toEqual({ name: "clip.mp4", size: 5, kind: "video" });
        return Response.json({ id: "fixture", chunkBytes: 2 });
      }
      if (query.get("media") === "finish") return Response.json(media);
      expect(new Headers(init.headers).get("Content-Type")).toBe("application/octet-stream");
      const offset = Number(query.get("offset"));
      if (offset === 2 && !retried) {
        retried = true;
        throw new TypeError("Connection lost");
      }
      received.push(offset);
      return Response.json({ offset: offset + (init.body as Blob).size });
    });
    vi.stubGlobal("fetch", fetchMock);
    const result = await uploadMedia(new File(["12345"], "clip.mp4", { type: "video/mp4" }), "video", progress);
    expect(result).toEqual(media);
    expect(received).toEqual([0, 2, 4]);
    expect(progress.mock.calls).toEqual([[40], [80], [100]]);
    expect(fetchMock).toHaveBeenCalledTimes(6);
  });

  it("sends a 1 GB video in bounded chunks and rejects a larger file", async () => {
    const size = 1024 ** 3;
    const chunkBytes = 1024 ** 2;
    expect(MEDIA_UPLOAD_LIMITS.video.bytes).toBe(size);
    const file = new File([], "large.mp4", { type: "video/mp4" });
    Object.defineProperty(file, "size", { value: size, configurable: true });
    const slice = vi.spyOn(file, "slice").mockImplementation((start, end) =>
      Object.defineProperty(new Blob(), "size", { value: end! - start! }),
    );
    const fetchMock = vi.fn(async (path: string, init: RequestInit) => {
      const query = new URL(path, "https://aslenix.tech").searchParams;
      if (query.get("media") === "start") {
        expect(JSON.parse(String(init.body)).size).toBe(size);
        return Response.json({ id: "fixture", chunkBytes });
      }
      if (query.get("media") === "finish") return Response.json({ id: "fixture" });
      return Response.json({ offset: Number(query.get("offset")) + (init.body as Blob).size });
    });
    vi.stubGlobal("fetch", fetchMock);
    await expect(uploadMedia(file, "video")).resolves.toMatchObject({ id: "fixture" });
    expect(slice).toHaveBeenCalledTimes(1024);
    expect(slice).toHaveBeenLastCalledWith(size - chunkBytes, size);

    Object.defineProperty(file, "size", { value: size + 1 });
    fetchMock.mockClear();
    await expect(uploadMedia(file, "video")).rejects.toThrow("up to 1 GB");
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
