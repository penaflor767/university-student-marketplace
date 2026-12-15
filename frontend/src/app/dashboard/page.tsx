"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { ApiError, authApi } from "@/lib/api";
import { useAuth } from "@/contexts/auth-context";

type MarketplaceRole = "buyer" | "seller" | "admin";

interface EndpointResult {
  loading: boolean;
  response?: unknown;
  error?: string;
}

const roleDetails: Record<MarketplaceRole, { description: string }> = {
  buyer: { description: "Buyer area access" },
  seller: { description: "Seller area access" },
  admin: { description: "Admin area access" },
};

function responseText(value: unknown): string {
  try {
    return JSON.stringify(value, null, 2) ?? String(value);
  } catch {
    return "The endpoint returned an unreadable response.";
  }
}

export default function DashboardPage() {
  const router = useRouter();
  const { user, status, error: authError, logout, refreshUser } = useAuth();
  const [accessResults, setAccessResults] = useState<{
    roleKey: string;
    values: Partial<Record<MarketplaceRole, EndpointResult>>;
  }>({ roleKey: "", values: {} });
  const [logoutError, setLogoutError] = useState("");
  const [loggingOut, setLoggingOut] = useState(false);

  const assignedRoles = (user?.roles ?? []).filter(
    (role): role is MarketplaceRole => role in roleDetails,
  );
  const assignedRolesKey = assignedRoles.join(",");

  useEffect(() => {
    if (status === "unauthenticated") {
      router.replace("/login");
    }
  }, [router, status]);

  useEffect(() => {
    if (!user || assignedRoles.length === 0) {
      return;
    }

    let active = true;
    async function loadRoleAccess() {
      const entries = await Promise.all(
        assignedRoles.map(async (role) => {
          try {
            const response = await authApi.roleAccess(role);
            return [role, { loading: false, response }] as const;
          } catch (requestError) {
            if (requestError instanceof ApiError && requestError.status === 401) {
              await refreshUser().catch(() => null);
            }

            const detail =
              requestError instanceof ApiError
                ? requestError.responseBody ?? { message: requestError.message }
                : { message: requestError instanceof Error ? requestError.message : "Request failed." };
            return [role, { loading: false, error: responseText(detail) }] as const;
          }
        }),
      );

      if (active) {
        setAccessResults({
          roleKey: assignedRolesKey,
          values: Object.fromEntries(entries),
        });
      }
    }

    void loadRoleAccess();
    return () => {
      active = false;
    };
  // The role list is represented by a stable string so only assigned areas are requested.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [assignedRolesKey, refreshUser, user?.id]);

  const results =
    accessResults.roleKey === assignedRolesKey ? accessResults.values : {};

  async function handleLogout() {
    setLoggingOut(true);
    setLogoutError("");

    try {
      await logout();
      router.replace("/login");
    } catch (requestError) {
      setLogoutError(
        requestError instanceof Error
          ? requestError.message
          : "Logout could not be completed. Please try again.",
      );
    } finally {
      setLoggingOut(false);
    }
  }

  if (status === "loading" || status === "unauthenticated") {
    return (
      <main className="loading-state" aria-live="polite">
        <span className="spinner" aria-hidden="true" />
        <span>{status === "loading" ? "Restoring your session…" : "Redirecting to login…"}</span>
      </main>
    );
  }

  if (status === "error" || !user) {
    return (
      <main className="center-state">
        <h1>We couldn’t restore your session</h1>
        <p>{authError ?? "Check your connection and try again."}</p>
        <button className="button" onClick={() => void refreshUser().catch(() => null)} type="button">
          Try again
        </button>
        <Link className="text-link" href="/login">Go to login</Link>
      </main>
    );
  }

  return (
    <main className="dashboard-shell">
      <header className="dashboard-header">
        <Link aria-label="Campus Market home" className="brand" href="/">
          <span className="brand-mark">C</span>
          <span>campus<span className="brand-light">market</span></span>
        </Link>
        <div className="market-nav">
          <Link className="text-link" href="/marketplace">Marketplace</Link>
          <Link className="text-link" href="/cart">Cart</Link>
          <button
            className="button button-outline button-small"
            disabled={loggingOut}
            onClick={() => void handleLogout()}
            type="button"
          >
            {loggingOut ? "Signing out…" : "Log out"}
          </button>
        </div>
      </header>

      <section className="dashboard-main">
        <div className="dashboard-heading">
          <p className="eyebrow"><span className="eyebrow-dot" /> YOUR CAMPUS ACCOUNT</p>
          <h1>Good to see you, {user.name}.</h1>
          <p>Your profile and role access are loaded from the marketplace API.</p>
        </div>

        {logoutError && <p className="form-alert" role="alert">{logoutError}</p>}

        <div className="dashboard-grid">
          <section aria-labelledby="profile-title" className="dashboard-panel">
            <h2 id="profile-title">Your profile</h2>
            <dl className="profile-list">
              <div><dt>Name</dt><dd>{user.name}</dd></div>
              <div><dt>Username</dt><dd>@{user.username}</dd></div>
              <div><dt>Email</dt><dd>{user.email}</dd></div>
              <div>
                <dt>Assigned roles</dt>
                <dd className="role-list">
                  {user.roles.length > 0 ? user.roles.map((role) => (
                    <span className="role-badge" key={role}>{role}</span>
                  )) : <span>No roles assigned</span>}
                </dd>
              </div>
            </dl>
          </section>

          <section aria-labelledby="access-title" className="dashboard-panel">
            <h2 id="access-title">Backend role access</h2>
            <div className="endpoint-list">
              {assignedRoles.length === 0 && (
                <p className="field-hint">No Buyer, Seller, or Admin areas are assigned to this account.</p>
              )}
              {assignedRoles.map((role) => {
                const result = results[role];
                return (
                  <article className="endpoint-card" key={role}>
                    <h3>{roleDetails[role].description} <span aria-hidden="true">·</span> GET /api/{role}/access</h3>
                    {result?.loading || !result ? (
                      <p className="field-hint">Checking with Laravel…</p>
                    ) : result.error ? (
                      <pre className="endpoint-result error" role="status">{result.error}</pre>
                    ) : (
                      <pre className="endpoint-result" role="status">{responseText(result.response)}</pre>
                    )}
                  </article>
                );
              })}
            </div>
          </section>
        </div>
      </section>
    </main>
  );
}
