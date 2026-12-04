import type { PropsWithChildren, ReactNode } from "react";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import AdminMedia from "@/pages/admin/AdminMedia";

const mocks = vi.hoisted(() => ({ remove: vi.fn(), error: vi.fn() }));
const files = [{
  id: "one", file_name: "Unused.jpg", public_url: "/unused.jpg", mime_type: "image/jpeg", storage_path: "nestnepal/one.jpg",
}, {
  id: "two", file_name: "Homepage.jpg", public_url: "/homepage.jpg", mime_type: "image/jpeg", storage_path: "nestnepal/two.jpg",
}];

vi.mock("@/components/admin/AdminShell", () => ({
  AdminShell: ({ actions, children }: PropsWithChildren<{ actions: ReactNode }>) => <>{actions}{children}</>,
}));
vi.mock("@/integrations/supabase/client", () => ({
  supabase: {
    from: () => ({ select: () => ({ order: () => ({ order: () => ({ range: async () => ({ data: files }) }) }) }) }),
  },
}));
vi.mock("@/lib/activity", () => ({ logActivity: async () => undefined }));
vi.mock("@/lib/media-upload", async (importOriginal) => ({
  ...await importOriginal<typeof import("@/lib/media-upload")>(),
  deleteMedia: mocks.remove,
}));
vi.mock("sonner", () => ({ toast: { success: vi.fn(), error: mocks.error } }));

afterEach(() => vi.restoreAllMocks());

it("selects one or all items, confirms removal, and keeps a file that is still linked", async () => {
  const confirm = vi.spyOn(window, "confirm").mockReturnValueOnce(false).mockReturnValue(true);
  mocks.remove.mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error("This file is linked from site content."));
  render(<AdminMedia />);
  const selectAll = await screen.findByRole("checkbox", { name: "Select all" });
  const firstFile = screen.getByRole("checkbox", { name: "Select Unused.jpg" });
  const linkedFile = screen.getByRole("checkbox", { name: "Select Homepage.jpg" });

  fireEvent.click(firstFile);
  expect(selectAll).toHaveProperty("indeterminate", true);
  expect(screen.getByRole("status")).toHaveTextContent("1 selected");
  fireEvent.click(selectAll);
  expect(firstFile).toBeChecked();
  expect(linkedFile).toBeChecked();
  expect(screen.getByRole("status")).toHaveTextContent("2 selected");

  fireEvent.click(screen.getByRole("button", { name: "Delete selected" }));
  expect(confirm).toHaveBeenCalledOnce();
  expect(mocks.remove).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "Delete selected" }));

  await waitFor(() => expect(firstFile).not.toBeInTheDocument());
  expect(mocks.remove.mock.calls).toEqual([["one"], ["two"]]);
  expect(linkedFile).toBeChecked();
  expect(screen.getByRole("status")).toHaveTextContent("1 selected");
  expect(mocks.error).toHaveBeenCalledWith(expect.stringContaining("linked from site content"));
});
