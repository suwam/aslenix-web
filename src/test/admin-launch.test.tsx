import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import App from "@/App";

const auth = vi.hoisted(() => ({
  user: null as null | { id: string; email: string },
  read: vi.fn(),
  getSession: vi.fn(),
  signIn: vi.fn(),
  requestReset: vi.fn(),
  finishReset: vi.fn(),
}));

vi.mock("@/pages/Index", () => ({ default: () => <h1>Public homepage</h1> }));
vi.mock("@/pages/admin/AdminDashboard", () => ({ default: () => <h1>Admin dashboard loaded</h1> }));
vi.mock("@/components/admin/AdminShell", () => ({
  AdminShell: ({ title, children }: React.PropsWithChildren<{ title: string }>) => <main><h1>{title}</h1>{children}</main>,
}));
vi.mock("@/lib/admin-auth", async (importOriginal) => ({
  ...await importOriginal<typeof import("@/lib/admin-auth")>(),
  getAdminSession: auth.getSession,
  signInAdmin: auth.signIn,
  signOutAdmin: async () => undefined,
  requestAdminPasswordReset: auth.requestReset,
  resetAdminPassword: auth.finishReset,
}));
vi.mock("@/integrations/supabase/client", () => ({
  supabase: {
    from(table: string) {
      auth.read(table);
      return {
        select: () => ({ order: async () => ({
          data: [{ id: "lead-1", name: "Example enquiry", email: "test@example.com", status: "new", is_read: false, created_at: "2026-12-03T10:00:00Z" }],
          error: null,
        }) }),
      };
    },
  },
}));

const admin = { id: "test-admin", email: "admin@example.com" };

const open = (path: string) => {
  window.history.replaceState(null, "", path);
  render(<App />);
};

describe("Nest Nepal admin routing", () => {
  beforeEach(() => {
    auth.user = null;
    auth.read.mockClear();
    auth.getSession.mockReset();
    auth.getSession.mockImplementation(async () => ({ user: auth.user }));
    auth.signIn.mockReset();
    auth.requestReset.mockReset();
    auth.finishReset.mockReset();
  });

  it("keeps the public homepage accessible without an admin lookup", async () => {
    open("/");
    expect(await screen.findByRole("heading", { name: "Public homepage" })).toBeVisible();
    expect(auth.getSession).not.toHaveBeenCalled();
    expect(auth.read).not.toHaveBeenCalled();
  });

  it("redirects a signed-out admin deep link to login", async () => {
    open("/admin/leads");
    expect(await screen.findByRole("heading", { name: "Welcome Back" })).toBeInTheDocument();
    expect(window.location.pathname).toBe("/admin/login");
    expect(auth.getSession).toHaveBeenCalledOnce();
    expect(auth.read).not.toHaveBeenCalled();
  });

  it("shows a sign-in failure without opening the dashboard", async () => {
    auth.signIn.mockRejectedValue(new Error("Invalid email or password."));
    open("/admin/login");
    const submit = await screen.findByRole("button", { name: "Sign In" });
    fireEvent.change(screen.getByLabelText("Email"), { target: { value: admin.email } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "Example test password" } });
    fireEvent.click(submit);
    expect(await screen.findByRole("alert")).toHaveTextContent("Invalid email or password.");
    expect(window.location.pathname).toBe("/admin/login");
  });

  it("opens the dashboard after a successful local login", async () => {
    auth.signIn.mockResolvedValue(admin);
    open("/admin/login");
    const submit = await screen.findByRole("button", { name: "Sign In" });
    fireEvent.change(screen.getByLabelText("Email"), { target: { value: admin.email } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "Example test password" } });
    fireEvent.click(submit);
    expect(await screen.findByRole("heading", { name: "Admin dashboard loaded" })).toBeVisible();
    expect(auth.signIn).toHaveBeenCalledExactlyOnceWith(admin.email, "Example test password");
  });

  it("lets a signed-out admin request a reset email", async () => {
    auth.requestReset.mockResolvedValue(undefined);
    open("/admin/forgot-password");
    const email = await screen.findByLabelText("Admin email address");
    fireEvent.change(email, { target: { value: admin.email } });
    fireEvent.click(screen.getByRole("button", { name: "Send reset link" }));
    expect(await screen.findByText(/if that email belongs to an admin account/i)).toBeVisible();
    expect(auth.requestReset).toHaveBeenCalledExactlyOnceWith(admin.email);
  });

  it("completes a reset from an emailed fragment and shows a sign-in link", async () => {
    auth.finishReset.mockResolvedValue(undefined);
    const token = "a".repeat(64);
    const password = "T7!k2mQz";
    open("/admin/reset-password#token=" + token);
    const newPassword = await screen.findByLabelText("New password", { exact: true });
    const confirmation = screen.getByLabelText("Confirm new password");
    const submit = screen.getByRole("button", { name: "Reset password" });
    fireEvent.change(newPassword, { target: { value: password.slice(1) } });
    fireEvent.change(confirmation, { target: { value: password.slice(1) } });
    fireEvent.click(submit);
    expect(screen.getByRole("alert")).toHaveTextContent("at least 8 characters");
    expect(auth.finishReset).not.toHaveBeenCalled();

    fireEvent.change(newPassword, { target: { value: password } });
    fireEvent.change(confirmation, { target: { value: password } });
    expect(newPassword).toHaveAttribute("type", "password");
    fireEvent.click(screen.getByRole("button", { name: "Show new password" }));
    expect(newPassword).toHaveAttribute("type", "text");
    expect(confirmation).toHaveAttribute("type", "password");
    fireEvent.click(screen.getByRole("button", { name: "Hide new password" }));
    expect(newPassword).toHaveAttribute("type", "password");
    fireEvent.click(submit);
    expect(await screen.findByText(/your password was reset/i)).toBeVisible();
    expect(auth.finishReset).toHaveBeenCalledExactlyOnceWith(token, password);
    expect(window.location.hash).toBe("");
    expect(screen.getByRole("link", { name: "Sign in" })).toHaveAttribute("href", "/admin/login");
  });

  it("loads enquiries after the local admin session is verified", async () => {
    auth.user = admin;
    open("/admin/leads");
    expect(await screen.findByText("Example enquiry")).toBeVisible();
    expect(auth.read).toHaveBeenCalledExactlyOnceWith("leads");
  });
});
