"use client";

import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from "react";
import { ApiError, authApi, type AuthUser, type RegistrationInput } from "@/lib/api";

export type AuthStatus = "loading" | "authenticated" | "unauthenticated" | "error";

interface AuthContextValue {
  user: AuthUser | null;
  status: AuthStatus;
  error: string | null;
  login: (email: string, password: string, turnstileToken: string) => Promise<void>;
  register: (input: RegistrationInput) => Promise<unknown>;
  logout: () => Promise<void>;
  refreshUser: () => Promise<AuthUser | null>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [status, setStatus] = useState<AuthStatus>("loading");
  const [error, setError] = useState<string | null>(null);

  const refreshUser = useCallback(async (): Promise<AuthUser | null> => {
    setStatus("loading");
    setError(null);

    try {
      const currentUser = await authApi.currentUser();
      setUser(currentUser);
      setStatus("authenticated");

      return currentUser;
    } catch (requestError) {
      setUser(null);

      if (requestError instanceof ApiError && requestError.status === 401) {
        setStatus("unauthenticated");
        return null;
      }

      setStatus("error");
      setError(
        requestError instanceof Error
          ? requestError.message
          : "Unable to restore your session.",
      );
      throw requestError;
    }
  }, []);

  useEffect(() => {
    let active = true;

    void authApi.currentUser()
      .then((currentUser) => {
        if (active) {
          setUser(currentUser);
          setStatus("authenticated");
        }
      })
      .catch((requestError: unknown) => {
        if (!active) {
          return;
        }

        setUser(null);
        if (requestError instanceof ApiError && requestError.status === 401) {
          setStatus("unauthenticated");
          return;
        }

        setStatus("error");
        setError(
          requestError instanceof Error
            ? requestError.message
            : "Unable to restore your session.",
        );
      });

    return () => {
      active = false;
    };
  }, []);

  const login = useCallback(
    async (email: string, password: string, turnstileToken: string): Promise<void> => {
      setStatus("loading");
      setError(null);

      try {
        await authApi.login({ email, password, turnstileToken });
      } catch (requestError) {
        setUser(null);
        setStatus("unauthenticated");
        throw requestError;
      }

      const currentUser = await refreshUser();
      if (!currentUser) {
        throw new ApiError("Your session could not be started.", 401);
      }
    },
    [refreshUser],
  );

  const register = useCallback(
    (input: RegistrationInput) => authApi.register(input),
    [],
  );

  const logout = useCallback(async (): Promise<void> => {
    try {
      await authApi.logout();
      setUser(null);
      setStatus("unauthenticated");
      setError(null);
    } catch (requestError) {
      if (requestError instanceof ApiError && requestError.status === 401) {
        setUser(null);
        setStatus("unauthenticated");
        setError(null);
        return;
      }

      throw requestError;
    }
  }, []);

  const value = useMemo(
    () => ({ user, status, error, login, register, logout, refreshUser }),
    [user, status, error, login, register, logout, refreshUser],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);

  if (!context) {
    throw new Error("useAuth must be used within AuthProvider.");
  }

  return context;
}
