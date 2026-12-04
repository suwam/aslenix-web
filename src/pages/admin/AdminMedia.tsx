import { useEffect, useRef, useState } from "react";
import { AdminShell } from "@/components/admin/AdminShell";
import { supabase } from "@/integrations/supabase/client";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Upload, Trash2, Copy, Film } from "lucide-react";
import { toast } from "sonner";
import { logActivity } from "@/lib/activity";
import { compressImage } from "@/lib/image";
import { isVideoSource } from "@/lib/video";
import { deleteMedia, IMAGE_FILES, MEDIA_UPLOAD_LIMITS, VIDEO_FILES, uploadMedia, type MediaItem } from "@/lib/media-upload";
import { cn } from "@/lib/utils";

const isVideo = (mimeType: string | null, name: string) =>
  mimeType?.startsWith("video/") || isVideoSource(name);

const AdminMedia = () => {
  const [items, setItems] = useState<MediaItem[]>([]);
  const [selected, setSelected] = useState<Set<string>>(() => new Set());
  const [uploadLabel, setUploadLabel] = useState("");
  const [deleting, setDeleting] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);
  const busy = Boolean(uploadLabel) || deleting;
  const allSelected = items.length > 0 && selected.size === items.length;

  const load = async () => {
    const pageSize = 1000;
    const media = new Map<string, MediaItem>();
    for (let offset = 0; ; offset += pageSize) {
      const { data, error } = await supabase.from("media_library").select("*")
        .order("created_at", { ascending: false }).order("id").range(offset, offset + pageSize - 1);
      if (error) {
        toast.error(error.message);
        return;
      }
      const page = data ?? [];
      page.forEach((item) => media.set(item.id, item));
      if (page.length < pageSize) break;
    }
    setItems([...media.values()]);
    setSelected((previous) => new Set([...previous].filter((id) => media.has(id))));
  };
  useEffect(() => { void load(); }, []);

  const upload = async (files: FileList) => {
    let saved = 0;
    for (const original of Array.from(files)) {
      setUploadLabel("Preparing…");
      try {
        const kind = isVideo(original.type, original.name) ? "video" : "image";
        const file = kind === "image" && original.size <= MEDIA_UPLOAD_LIMITS.image.bytes
          ? await compressImage(original).catch(() => original)
          : original;
        await uploadMedia(file, kind, (percent) => setUploadLabel(percent === 100 ? "Saving…" : `Uploading ${percent}%`));
        saved++;
      } catch (error) {
        toast.error(error instanceof Error ? error.message : `Could not upload ${original.name}`);
      }
    }
    if (saved > 0) {
      toast.success(saved === 1 ? "File uploaded" : `${saved} files uploaded`);
      await load();
    }
    setUploadLabel("");
  };

  const selectItem = (id: string, checked: boolean) => {
    setSelected((previous) => {
      const next = new Set(previous);
      if (checked) next.add(id);
      else next.delete(id);
      return next;
    });
  };

  const remove = async (files: MediaItem[]) => {
    if (!files.length || busy) return;
    const single = files.length === 1 ? files[0] : null;
    const local = single?.storage_path.startsWith("nestnepal/");
    const prompt = single
      ? (local ? "Delete this file?" : "Remove this link from the media library?")
      : `Remove ${files.length} selected items from the media library? Linked local files will be kept.`;
    if (!window.confirm(prompt)) return;

    setDeleting(true);
    const removed = new Set<string>();
    let firstError = "";
    for (const file of files) {
      try {
        await deleteMedia(file.id);
        removed.add(file.id);
        void logActivity("Deleted media", "media", file.id);
      } catch (error) {
        firstError ||= error instanceof Error ? error.message : "Could not remove this media.";
      }
    }
    setDeleting(false);
    if (removed.size > 0) {
      setItems((previous) => previous.filter((item) => !removed.has(item.id)));
      setSelected((previous) => new Set([...previous].filter((id) => !removed.has(id))));
      toast.success(single ? (local ? "File deleted" : "Link removed") : `${removed.size} items removed`);
    }
    if (firstError) toast.error(single ? firstError : `${files.length - removed.size} items kept. ${firstError}`);
  };

  return (
    <AdminShell title="Media Library" actions={
      <>
        <Button variant="hero" size="sm" disabled={busy} onClick={() => fileRef.current?.click()}>
          <Upload className="w-3.5 h-3.5" /> {uploadLabel || "Upload"}
        </Button>
        <input ref={fileRef} type="file" hidden multiple disabled={busy} accept={`${IMAGE_FILES},${VIDEO_FILES}`}
          onChange={(e) => { if (e.target.files) void upload(e.target.files); e.target.value = ""; }} />
      </>
    }>
      {items.length === 0 ? (
        <div className="gradient-border glass rounded-2xl p-12 text-center text-muted-foreground">
          No media yet. Upload images and videos to reuse across the site.
        </div>
      ) : (
        <>
          <div className="mb-4 flex min-h-9 flex-wrap items-center gap-x-4 gap-y-2">
            <label className="inline-flex cursor-pointer items-center gap-2 text-sm font-medium">
              <input type="checkbox" checked={allSelected} disabled={busy}
                ref={(input) => { if (input) input.indeterminate = selected.size > 0 && !allSelected; }}
                onChange={(event) => setSelected(event.target.checked ? new Set(items.map((item) => item.id)) : new Set())}
                className="h-4 w-4 accent-primary" />
              Select all
            </label>
            <span className="text-sm text-muted-foreground" role="status">{selected.size > 0 ? `${selected.size} selected` : ""}</span>
            {selected.size > 0 && (
              <Button variant="destructive" size="sm" disabled={busy}
                onClick={() => void remove(items.filter((item) => selected.has(item.id)))}>
                <Trash2 className="h-3.5 w-3.5" aria-hidden="true" />
                {deleting ? "Deleting…" : "Delete selected"}
              </Button>
            )}
          </div>
          <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3">
            {items.map((media) => (
              <div key={media.id} className={cn("group relative aspect-square overflow-hidden rounded-xl border border-foreground/5", selected.has(media.id) && "ring-2 ring-primary")}>
                {isVideo(media.mime_type, media.public_url)
                  ? <div className="flex h-full items-center justify-center text-muted-foreground"><Film className="w-8 h-8" aria-label={media.file_name} /></div>
                  : <img src={media.public_url} alt={media.file_name} loading="lazy" decoding="async" className="w-full h-full object-cover" />}
                <Checkbox checked={selected.has(media.id)} disabled={busy} aria-label={`Select ${media.file_name}`}
                  onCheckedChange={(value) => selectItem(media.id, value === true)}
                  className="absolute left-2 top-2 z-10 h-6 w-6 border-foreground/50 bg-background" />
                <div className="absolute inset-0 bg-background/80 opacity-0 group-hover:opacity-100 group-focus-within:opacity-100 transition-opacity flex flex-col items-center justify-center gap-1 p-2">
                  <div className="text-[10px] text-center truncate w-full">{media.file_name}</div>
                  <div className="flex gap-1">
                    <Button size="icon" variant="ghost" className="h-7 w-7" aria-label="Copy media URL" onClick={() => {
                      navigator.clipboard.writeText(media.public_url).then(() => toast.success("URL copied"), () => toast.error("Could not copy URL"));
                    }}>
                      <Copy className="w-3 h-3" />
                    </Button>
                    <Button size="icon" variant="ghost" className="h-7 w-7" aria-label="Remove media" disabled={busy} onClick={() => void remove([media])}>
                      <Trash2 className="w-3 h-3 text-destructive" />
                    </Button>
                  </div>
                </div>
              </div>
            ))}
          </div>
        </>
      )}
    </AdminShell>
  );
};
export default AdminMedia;
