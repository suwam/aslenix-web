import { createContext, useContext, useEffect, useState, type ReactNode } from "react";
import { getAdminSession, signInAdmin, signOutAdmin, type AdminUser } from "@/lib/admin-auth";

type AuthContextValue = {
  user: AdminUser | null;
  loading: boolean;
  isAdmin: boolean;
  adminCheckFailed: boolean;
  signIn: (email: string, password: string) => Promise<void>;
  signOut: () => Promise<void>;
};

const AuthContext = createContext<AuthContextValue | undefined>(undefined);

export const AuthProvider = ({ children }: { children: ReactNode }) => {
  const [user, setUser] = useState<AdminUser | null>(null);
  const [loading, setLoading] = useState(true);
  const [adminCheckFailed, setAdminCheckFailed] = useState(false);

  useEffect(() => {
    const request = new AbortController();
    const loadSession = async () => {
      try {
        const { user } = await getAdminSession(request.signal);
        if (!request.signal.aborted) setUser(user);
      } catch {
        if (!request.signal.aborted) setAdminCheckFailed(true);
      } finally {
        if (!request.signal.aborted) setLoading(false);
      }
    };
    void loadSession();
    return () => request.abort();
  }, []);

  const signIn = async (email: string, password: string) => {
    setUser(await signInAdmin(email, password));
    setAdminCheckFailed(false);
  };

  const signOut = async () => {
    await signOutAdmin();
    setUser(null);
  };

  return (
    <AuthContext.Provider value={{ user, loading, isAdmin: !!user, adminCheckFailed, signIn, signOut }}>
      {children}
    </AuthContext.Provider>
  );
};

export const useAuth = () => {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error("useAuth must be used within AuthProvider");
  return ctx;
};
