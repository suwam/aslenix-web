export type AdminUser = { id: string; email: string };

export const ADMIN_PASSWORD_MIN_LENGTH = 8;
export const ADMIN_PASSWORD_REQUIREMENTS = `Use at least ${ADMIN_PASSWORD_MIN_LENGTH} characters and up to 72 bytes.`;

export const isValidNewAdminPassword = (password: string) =>
  Array.from(password).length >= ADMIN_PASSWORD_MIN_LENGTH && new TextEncoder().encode(password).length <= 72
  && password.trim().length > 0 && !password.includes("\0");

type AdminSessionResponse = { user: AdminUser | null };

async function adminRequest<T>(
  action: string,
  body?: Record<string, string>,
  signal?: AbortSignal,
): Promise<T> {
  const headers = new Headers({ Accept: "application/json" });
  if (body) {
    headers.set("Content-Type", "application/json");
    headers.set("X-Aslenix-Request", "1");
  }
  let response: Response;
  try {
    response = await fetch(`/aslenix-api/index.php?auth=${action}`, {
      method: body ? "POST" : "GET",
      body: body ? JSON.stringify(body) : undefined,
      credentials: "same-origin",
      cache: "no-store",
      headers,
      signal,
    });
  } catch {
    throw new Error("Could not reach Aslenix. Try again in a moment.");
  }
  if (response.status === 204) return undefined as T;
  const data = await response.json().catch(() => null);
  if (!response.ok || data === null) {
    throw new Error(typeof data?.message === "string" ? data.message : "Admin sign-in is temporarily unavailable.");
  }
  return data as T;
}

export const getAdminSession = (signal?: AbortSignal) => adminRequest<AdminSessionResponse>("session", undefined, signal);

export async function signInAdmin(email: string, password: string): Promise<AdminUser> {
  const { user } = await adminRequest<AdminSessionResponse>("login", { email, password });
  if (!user) throw new Error("The server could not start your admin session.");
  return user;
}

export const signOutAdmin = () => adminRequest<void>("logout", {});
export const changeAdminPassword = (currentPassword: string, newPassword: string) =>
  adminRequest<void>("password", { currentPassword, newPassword });
export const requestAdminPasswordReset = (email: string) =>
  adminRequest<void>("forgot-password", { email });
export const resetAdminPassword = (token: string, newPassword: string) =>
  adminRequest<void>("reset-password", { token, newPassword });
