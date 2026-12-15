"use client";

import { startTransition, useCallback, useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { ApiError, authApi, type ApiValidationErrors } from "@/lib/api";
import { useAuth } from "@/contexts/auth-context";
import TurnstileWidget from "@/components/turnstile-widget";

const oauthErrorMessages: Record<string, string> = {
  cancelled: "Google sign-in was cancelled. You can try again or use your email and password.",
  unverified_email: "Your Google account must have a verified email address.",
  university_email: "Use your verified university Google account to sign in.",
  state: "Google sign-in could not be verified. Please try again.",
  provider: "Google sign-in could not be completed. Please try again.",
  not_configured: "Google sign-in is not configured yet. Use your email and password instead.",
};

export default function LoginPage() {
  const router = useRouter();
  const { login, status, error: restoreError } = useAuth();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [errors, setErrors] = useState<ApiValidationErrors>({});
  const [message, setMessage] = useState("");
  const [loading, setLoading] = useState(false);
  const [googleLoading, setGoogleLoading] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [captchaToken, setCaptchaToken] = useState("");
  const [captchaError, setCaptchaError] = useState("");
  const [captchaResetSignal, setCaptchaResetSignal] = useState(0);

  const handleCaptchaToken = useCallback((token: string | null) => {
    setCaptchaToken(token ?? "");
    if (token) {
      setCaptchaError("");
    }
  }, []);

  useEffect(() => {
    if (status === "authenticated") {
      router.replace("/dashboard");
    }
  }, [router, status]);

  useEffect(() => {
    const url = new URL(window.location.href);
    const oauthError = url.searchParams.get("oauth_error");

    if (!oauthError) {
      return;
    }

    startTransition(() => {
      setMessage(
        oauthErrorMessages[oauthError] ??
          "Google sign-in could not be completed. Please try again.",
      );
    });
    router.replace("/login", { scroll: false });
  }, [router]);

  function handleGoogleLogin() {
    setGoogleLoading(true);
    setMessage("");

    try {
      window.location.assign(authApi.googleRedirectUrl());
    } catch (error) {
      setGoogleLoading(false);
      setMessage(
        error instanceof Error
          ? error.message
          : "Unable to start Google sign-in right now.",
      );
    }
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setErrors({});
    setMessage("");

    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      setErrors({ email: ["Enter a valid email address."] });
      return;
    }
    if (!password) {
      setErrors({ password: ["Enter your password."] });
      return;
    }
    if (!captchaToken) {
      setCaptchaError("Complete the security check before signing in.");
      return;
    }

    setLoading(true);
    setCaptchaError("");
    try {
      await login(email.trim(), password, captchaToken);
      router.replace("/dashboard");
    } catch (error) {
      if (error instanceof ApiError) {
        setErrors(error.validationErrors);
        setCaptchaError(error.validationErrors["cf-turnstile-response"]?.[0] ?? "");
        if (Object.keys(error.validationErrors).length === 0) {
          setMessage(error.message);
        }
      } else {
        setMessage(
          error instanceof Error ? error.message : "Unable to sign in right now.",
        );
      }
    } finally {
      setLoading(false);
      setCaptchaToken("");
      setCaptchaResetSignal((current) => current + 1);
    }
  }

  if (status === "loading" && !loading) {
    return (
      <main className="loading-state" aria-live="polite">
        <span className="spinner" aria-hidden="true" />
        <span>Checking your session…</span>
      </main>
    );
  }

  return (
    <main className="auth-shell">
      <section aria-labelledby="login-title" className="auth-card">
        <Link aria-label="Campus Market home" className="brand" href="/">
          <span className="brand-mark">C</span>
          <span>campus<span className="brand-light">market</span></span>
        </Link>
        <h1 id="login-title">Welcome back</h1>
        <p className="auth-intro">Log in to pick up where your campus community left off.</p>

        {status === "error" && restoreError && (
          <p className="form-alert" role="alert">{restoreError}</p>
        )}
        {message && <p className="form-alert" role="alert">{message}</p>}

        <form className="form-stack" noValidate onSubmit={handleSubmit}>
          <div className="field">
            <label htmlFor="email">Email</label>
            <input
              autoComplete="email"
              id="email"
              onChange={(event) => {
                setEmail(event.target.value);
                setErrors((current) => ({ ...current, email: [] }));
                setMessage("");
              }}
              required
              type="email"
              aria-invalid={Boolean(errors.email?.length)}
              aria-describedby={errors.email?.length ? "login-email-error" : undefined}
              value={email}
            />
            {errors.email?.[0] && (
              <span className="field-error" id="login-email-error" role="alert">{errors.email[0]}</span>
            )}
          </div>

          <div className="field">
            <label htmlFor="password">Password</label>
            <div className="input-with-action">
              <input
                autoComplete="current-password"
                id="password"
                onChange={(event) => {
                  setPassword(event.target.value);
                  setErrors((current) => ({ ...current, password: [] }));
                  setMessage("");
                }}
                required
                type={showPassword ? "text" : "password"}
                aria-invalid={Boolean(errors.password?.length)}
                aria-describedby={errors.password?.length ? "login-password-error" : undefined}
                value={password}
              />
              <button
                aria-label={showPassword ? "Hide password" : "Show password"}
                className="visibility-button"
                onClick={() => setShowPassword((shown) => !shown)}
                type="button"
              >
                {showPassword ? "Hide" : "Show"}
              </button>
            </div>
            {errors.password?.[0] && (
              <span className="field-error" id="login-password-error" role="alert">{errors.password[0]}</span>
            )}
          </div>

          <div className="field">
            <span className="field-label">Security check</span>
            <TurnstileWidget
              onToken={handleCaptchaToken}
              resetSignal={captchaResetSignal}
              siteKey={process.env.NEXT_PUBLIC_TURNSTILE_SITE_KEY ?? ""}
            />
            {captchaError && <span className="field-error" role="alert">{captchaError}</span>}
          </div>

          <button
            className="button submit-button"
            disabled={loading || googleLoading || !captchaToken}
            type="submit"
          >
            {loading ? "Signing in…" : "Log in"}
          </button>
          <div className="login-divider" role="separator">
            <span>OR</span>
          </div>
          <button
            aria-busy={googleLoading}
            className="google-button"
            disabled={loading || googleLoading}
            onClick={handleGoogleLogin}
            type="button"
          >
            {googleLoading ? (
              <span aria-hidden="true" className="spinner google-spinner" />
            ) : (
              <svg
                aria-hidden="true"
                className="google-button-logo"
                focusable="false"
                height={20}
                viewBox="0 0 48 48"
                width={20}
              >
                <path
                  d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5Z"
                  fill="#EA4335"
                />
                <path
                  d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v8.51h12.94c-.58 2.96-2.26 5.48-4.75 7.18l7.73 6c4.51-4.17 7.06-9.88 7.06-17.14Z"
                  fill="#4285F4"
                />
                <path
                  d="M10.53 28.59A14.4 14.4 0 0 1 9.75 24c0-1.59.27-3.13.76-4.59l-7.98-6.19A23.9 23.9 0 0 0 0 24c0 3.87.93 7.52 2.56 10.78l7.97-6.19Z"
                  fill="#34A853"
                />
                <path
                  d="M24 48c6.48 0 11.93-2.13 15.91-5.8l-7.73-6c-2.13 1.43-4.85 2.28-8.18 2.28-6.29 0-11.63-4.25-13.53-9.97L2.5 34.7C6.51 43.62 14.62 48 24 48Z"
                  fill="#FBBC05"
                />
              </svg>
            )}
            <span>{googleLoading ? "Connecting to Google…" : "Continue with Google"}</span>
          </button>
        </form>

        <p className="auth-switch">
          New to campus market? <Link href="/register">Create an account</Link>
        </p>
      </section>
    </main>
  );
}
