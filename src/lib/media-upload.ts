import type { Database } from "@/integrations/supabase/types";

export const IMAGE_FILES = ".jpg,.jpeg,.png,.webp,.gif,.avif";
export const VIDEO_FILES = ".mp4,.webm,.mov";
export type MediaKind = "image" | "video";
export type MediaItem = Database["public"]["Tables"]["media_library"]["Row"];
export const MEDIA_UPLOAD_LIMITS = {
  image: { bytes: 10 * 1024 * 1024, label: "10 MB" },
  video: { bytes: 1024 ** 3, label: "1 GB" },
} as const;

async function mediaRequest<T>(
  action: string,
  parameters: Record<string, string>,
  body: Blob | Record<string, string | number>,
  retry = false,
): Promise<T> {
  const query = new URLSearchParams({ media: action, ...parameters });
  const isChunk = body instanceof Blob;
  const send = () => fetch(`/aslenix-api/index.php?${query}`, {
    method: "POST",
    credentials: "same-origin",
    cache: "no-store",
    headers: {
      Accept: "application/json",
      "Content-Type": isChunk ? "application/octet-stream" : "application/json",
      "X-Aslenix-Request": "1",
    },
    body: isChunk ? body : JSON.stringify(body),
  });
  const networkFailure = () => new Error("Could not reach Nest Nepal. Try again.");
  let response: Response;
  try {
    response = await send();
  } catch {
    if (!retry) throw networkFailure();
    response = await send().catch(() => { throw networkFailure(); });
  }
  if (response.status === 204) return undefined as T;
  const data = await response.json().catch(() => null);
  if (!response.ok || !data) {
    const fallback = response.status === 413 ? "Nest Nepal rejected this upload size." : "The media request failed.";
    throw new Error(typeof data?.message === "string" ? data.message : fallback);
  }
  return data as T;
}

export async function uploadMedia(
  file: File,
  kind: MediaKind,
  onProgress?: (percent: number) => void,
): Promise<MediaItem> {
  const limit = MEDIA_UPLOAD_LIMITS[kind];
  if (file.size < 1 || file.size > limit.bytes) {
    throw new Error(`Choose a nonempty ${kind} up to ${limit.label}.`);
  }
  const { id, chunkBytes } = await mediaRequest<{ id: string; chunkBytes: number }>(
    "start", {}, { name: file.name, size: file.size, kind },
  );
  if (!id || !Number.isInteger(chunkBytes) || chunkBytes < 1) {
    throw new Error("The upload could not start. Reload the admin page and try again.");
  }
  for (let offset = 0; offset < file.size; offset += chunkBytes) {
    const end = Math.min(file.size, offset + chunkBytes);
    const result = await mediaRequest<{ offset: number }>(
      "chunk", { id, offset: String(offset) }, file.slice(offset, end), true,
    );
    if (result.offset !== end) throw new Error("Nest Nepal did not receive the full upload.");
    onProgress?.(Math.floor(end / file.size * 100));
  }
  return mediaRequest<MediaItem>("finish", { id }, {}, true);
}

export const deleteMedia = (id: string) => mediaRequest<void>("delete", { id }, {});
