import { useEffect, useState, type FormEvent } from "react";
import { Link, useLocation } from "react-router-dom";
import { AdminPasswordInput } from "@/components/admin/AdminPasswordInput";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Logo } from "@/components/Logo";
import { ADMIN_PASSWORD_MIN_LENGTH, ADMIN_PASSWORD_REQUIREMENTS, isValidNewAdminPassword, resetAdminPassword } from "@/lib/admin-auth";

const AdminResetPassword = () => {
  const { hash } = useLocation();
  const [submitting, setSubmitting] = useState(false);
  const [completed, setCompleted] = useState(false);
  const [error, setError] = useState("");
  const token = new URLSearchParams(hash.slice(1)).get("token") ?? "";
  const hasToken = /^[a-f0-9]{64}$/.test(token);

  useEffect(() => {
    const policy = document.createElement("meta");
    policy.name = "referrer";
    policy.content = "no-referrer";
    document.head.appendChild(policy);
    return () => policy.remove();
  }, []);

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);
    const password = String(fields.get("password") ?? "");
    if (!isValidNewAdminPassword(password)) {
      setError(ADMIN_PASSWORD_REQUIREMENTS);
      return;
    }
    if (password !== fields.get("confirmation")) {
      setError("The passwords do not match.");
      return;
    }
    setError("");
    setSubmitting(true);
    try {
      await resetAdminPassword(token, password);
      window.history.replaceState(window.history.state, "", "/admin/reset-password");
      setCompleted(true);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Could not reset your password.");
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="min-h-screen flex items-center justify-center bg-background px-4">
      <div className="glass rounded-3xl p-8 md:p-10 border border-foreground/10 w-full max-w-md">
        <div className="flex justify-center"><Logo /></div>
        <h1 className="mt-6 font-display text-3xl font-bold text-center">Choose a new password</h1>
        {completed ? (
          <>
            <p role="status" className="my-5 text-sm text-muted-foreground text-center">
              Your password was reset. Sign in with your new password.
            </p>
            <Button asChild variant="hero" className="w-full"><a href="/admin/login">Sign in</a></Button>
          </>
        ) : hasToken ? (
          <form className="my-5 space-y-4" onSubmit={submit}>
            <p className="text-sm text-muted-foreground">Use at least {ADMIN_PASSWORD_MIN_LENGTH} characters.</p>
            <div className="space-y-2">
              <Label htmlFor="new-password">New password</Label>
              <AdminPasswordInput id="new-password" name="password" fieldLabel="New password" autoComplete="new-password" required disabled={submitting} />
            </div>
            <div className="space-y-2">
              <Label htmlFor="confirm-password">Confirm new password</Label>
              <AdminPasswordInput id="confirm-password" name="confirmation" fieldLabel="Confirm new password" autoComplete="new-password" required disabled={submitting} />
            </div>
            {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            <Button type="submit" variant="hero" className="w-full" disabled={submitting}>
              {submitting ? "Saving password…" : "Reset password"}
            </Button>
          </form>
        ) : (
          <p className="my-5 text-sm text-muted-foreground text-center">Open the reset link from your email.</p>
        )}
        {!completed && (
          <Button asChild variant="glass" className="w-full">
            <Link to="/admin/forgot-password">Request a new link</Link>
          </Button>
        )}
      </div>
    </div>
  );
};

export default AdminResetPassword;
