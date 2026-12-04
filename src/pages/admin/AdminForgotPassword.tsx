import { useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Logo } from "@/components/Logo";
import { requestAdminPasswordReset } from "@/lib/admin-auth";

const AdminForgotPassword = () => {
  const [submitting, setSubmitting] = useState(false);
  const [requested, setRequested] = useState(false);
  const [error, setError] = useState("");

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const email = String(new FormData(event.currentTarget).get("email") ?? "").trim();
    setError("");
    setSubmitting(true);
    try {
      await requestAdminPasswordReset(email);
      setRequested(true);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Could not request a reset link.");
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="min-h-screen flex items-center justify-center bg-background px-4">
      <div className="glass rounded-3xl p-8 md:p-10 border border-foreground/10 w-full max-w-md">
        <div className="flex justify-center"><Logo /></div>
        <h1 className="mt-6 font-display text-3xl font-bold text-center">Reset admin password</h1>
        {requested ? (
          <p className="my-5 text-sm text-muted-foreground text-center" role="status">
            If that email belongs to an admin account, you’ll receive a reset link shortly.
          </p>
        ) : (
          <form className="my-5 space-y-4" onSubmit={submit}>
            <div className="space-y-2">
              <Label htmlFor="reset-email">Admin email address</Label>
              <Input id="reset-email" name="email" type="email" autoComplete="email" maxLength={254} required />
            </div>
            {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            <Button type="submit" variant="hero" className="w-full" disabled={submitting}>
              {submitting ? "Requesting link…" : "Send reset link"}
            </Button>
          </form>
        )}
        <Button asChild variant="glass" className="w-full">
          <Link to="/admin/login"><ArrowLeft className="w-4 h-4" /> Back to login</Link>
        </Button>
      </div>
    </div>
  );
};

export default AdminForgotPassword;
