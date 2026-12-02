"use client";

import { useCallback, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { ApiError, type ApiValidationErrors } from "@/lib/api";
import { useAuth } from "@/contexts/auth-context";
import TurnstileWidget from "@/components/turnstile-widget";

const usernamePattern = /^[A-Za-z][A-Za-z0-9_]{2,19}$/;
const passwordPattern = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,}$/;

const fieldLabels: Record<string, string> = {
  name: "Full name",
  username: "Username",
  email: "Email",
  password: "Password",
  "cf-turnstile-response": "Security check",
};

function firstError(errors: ApiValidationErrors, field: string): string | undefined {
  return errors[field]?.[0];
}

export default function RegisterPage() {
  const router = useRouter();
  const { register } = useAuth();
  const [values, setValues] = useState({
    name: "",
    username: "",
    email: "",
    password: "",
    passwordConfirmation: "",
  });
  const [errors, setErrors] = useState<ApiValidationErrors>({});
  const [requestError, setRequestError] = useState("");
  const [loading, setLoading] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [showConfirmation, setShowConfirmation] = useState(false);
  const [captchaToken, setCaptchaToken] = useState("");
  const [captchaError, setCaptchaError] = useState("");
  const [captchaResetSignal, setCaptchaResetSignal] = useState(0);

  const handleCaptchaToken = useCallback((token: string | null) => {
    setCaptchaToken(token ?? "");
    if (token) {
      setCaptchaError("");
    }
  }, []);

  function updateField(field: keyof typeof values, value: string) {
    setValues((current) => ({ ...current, [field]: value }));
    setErrors((current) => ({ ...current, [field]: [] }));
    setRequestError("");
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setErrors({});
    setRequestError("");

    const nextErrors: ApiValidationErrors = {};
    if (!values.name.trim()) {
      nextErrors.name = ["Enter your full name."];
    }
    if (!usernamePattern.test(values.username)) {
      nextErrors.username = [
        "Use 3–20 characters: English letters, numbers, or underscores. Start with a letter.",
      ];
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(values.email)) {
      nextErrors.email = ["Enter a valid email address."];
    }
    if (!passwordPattern.test(values.password)) {
      nextErrors.password = [
        "Use at least 8 characters with uppercase, lowercase, a number, a special character, and no spaces.",
      ];
    } else if (new TextEncoder().encode(values.password).length > 72) {
      nextErrors.password = ["Password must be no more than 72 bytes."];
    }
    if (values.passwordConfirmation !== values.password) {
      nextErrors.passwordConfirmation = ["Passwords do not match."];
    }

    if (Object.keys(nextErrors).length > 0) {
      setErrors(nextErrors);
      return;
    }
    if (!captchaToken) {
      setCaptchaError("Complete the security check before creating your account.");
      return;
    }

    setLoading(true);
    setCaptchaError("");
    try {
      await register({
        name: values.name.trim(),
        username: values.username,
        email: values.email.trim(),
        password: values.password,
        turnstileToken: captchaToken,
      });
      router.replace("/login");
    } catch (error) {
      if (error instanceof ApiError) {
        setErrors(error.validationErrors);
        const unmatchedFields = Object.keys(error.validationErrors).filter(
          (field) => !fieldLabels[field],
        );
        setCaptchaError(error.validationErrors["cf-turnstile-response"]?.[0] ?? "");
        setRequestError(
          unmatchedFields.length > 0 || Object.keys(error.validationErrors).length === 0
            ? error.message
            : "",
        );
      } else {
        setRequestError(
          error instanceof Error ? error.message : "Registration could not be completed.",
        );
      }
    } finally {
      setLoading(false);
      setCaptchaToken("");
      setCaptchaResetSignal((current) => current + 1);
    }
  }

  return (
    <main className="auth-shell">
      <section aria-labelledby="register-title" className="auth-card">
        <Link aria-label="Campus Market home" className="brand" href="/">
          <span className="brand-mark">C</span>
          <span>campus<span className="brand-light">market</span></span>
        </Link>
        <h1 id="register-title">Join your campus</h1>
        <p className="auth-intro">Create an account to find useful things and pass them along.</p>

        {requestError && <p className="form-alert" role="alert">{requestError}</p>}

        <form className="form-stack" noValidate onSubmit={handleSubmit}>
          <div className="field">
            <label htmlFor="name">Full name</label>
            <input
              autoComplete="name"
              id="name"
              maxLength={255}
              onChange={(event) => updateField("name", event.target.value)}
              required
              value={values.name}
            />
            {firstError(errors, "name") && <span className="field-error" role="alert">{firstError(errors, "name")}</span>}
          </div>

          <div className="field">
            <label htmlFor="username">Username</label>
            <input
              autoComplete="username"
              id="username"
              maxLength={20}
              onChange={(event) => updateField("username", event.target.value)}
              required
              aria-invalid={Boolean(firstError(errors, "username"))}
              aria-describedby={firstError(errors, "username") ? "username-error" : "username-hint"}
              value={values.username}
            />
            {firstError(errors, "username") ? (
              <span className="field-error" id="username-error" role="alert">{firstError(errors, "username")}</span>
            ) : (
              <span className="field-hint" id="username-hint">3–20 characters; begin with a letter.</span>
            )}
          </div>

          <div className="field">
            <label htmlFor="email">Email</label>
            <input
              autoComplete="email"
              id="email"
              onChange={(event) => updateField("email", event.target.value)}
              required
              type="email"
              aria-invalid={Boolean(firstError(errors, "email"))}
              aria-describedby={firstError(errors, "email") ? "email-error" : undefined}
              value={values.email}
            />
            {firstError(errors, "email") && <span className="field-error" id="email-error" role="alert">{firstError(errors, "email")}</span>}
          </div>

          <div className="field">
            <label htmlFor="password">Password</label>
            <div className="input-with-action">
              <input
                autoComplete="new-password"
                id="password"
                onChange={(event) => updateField("password", event.target.value)}
                required
                type={showPassword ? "text" : "password"}
                aria-invalid={Boolean(firstError(errors, "password"))}
                aria-describedby={firstError(errors, "password") ? "password-error" : "password-hint"}
                value={values.password}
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
            {firstError(errors, "password") ? (
              <span className="field-error" id="password-error" role="alert">{firstError(errors, "password")}</span>
            ) : (
              <span className="field-hint" id="password-hint">At least 8 characters, with upper/lowercase, a number and a symbol. Maximum 72 bytes.</span>
            )}
          </div>

          <div className="field">
            <label htmlFor="password-confirmation">Confirm password</label>
            <div className="input-with-action">
              <input
                autoComplete="new-password"
                id="password-confirmation"
                onChange={(event) => updateField("passwordConfirmation", event.target.value)}
                required
                type={showConfirmation ? "text" : "password"}
                aria-invalid={Boolean(firstError(errors, "passwordConfirmation"))}
                aria-describedby={firstError(errors, "passwordConfirmation") ? "confirmation-error" : undefined}
                value={values.passwordConfirmation}
              />
              <button
                aria-label={showConfirmation ? "Hide confirmation" : "Show confirmation"}
                className="visibility-button"
                onClick={() => setShowConfirmation((shown) => !shown)}
                type="button"
              >
                {showConfirmation ? "Hide" : "Show"}
              </button>
            </div>
            {firstError(errors, "passwordConfirmation") && (
              <span className="field-error" id="confirmation-error" role="alert">
                {firstError(errors, "passwordConfirmation")}
              </span>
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

          <button className="button submit-button" disabled={loading || !captchaToken} type="submit">
            {loading ? "Creating account…" : "Create account"}
          </button>
        </form>

        <p className="auth-switch">
          Already have an account? <Link href="/login">Log in</Link>
        </p>
      </section>
    </main>
  );
}
