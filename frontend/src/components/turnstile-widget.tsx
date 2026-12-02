"use client";

import { useEffect, useRef, useState } from "react";

interface TurnstileOptions {
  sitekey: string;
  theme: "light";
  size: "normal";
  callback: (token: string) => void;
  "expired-callback": () => void;
  "timeout-callback": () => void;
  "error-callback": (errorCode?: string) => void;
}

interface TurnstileApi {
  render: (container: HTMLElement, options: TurnstileOptions) => string;
  remove: (widgetId: string) => void;
}

declare global {
  interface Window {
    turnstile?: TurnstileApi;
  }
}

const SCRIPT_ID = "cloudflare-turnstile-api";
const SCRIPT_URL =
  "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";

let scriptPromise: Promise<TurnstileApi> | null = null;

function loadTurnstileApi(): Promise<TurnstileApi> {
  if (typeof window === "undefined") {
    return Promise.reject(new Error("Turnstile can only load in a browser."));
  }

  if (window.turnstile) {
    return Promise.resolve(window.turnstile);
  }

  if (scriptPromise) {
    return scriptPromise;
  }

  scriptPromise = new Promise<TurnstileApi>((resolve, reject) => {
    let script = document.getElementById(SCRIPT_ID) as HTMLScriptElement | null;

    const handleLoad = () => {
      if (window.turnstile) {
        resolve(window.turnstile);
      } else {
        script?.remove();
        scriptPromise = null;
        reject(new Error("The Turnstile script did not initialize."));
      }
    };
    const handleError = () => {
      script?.remove();
      scriptPromise = null;
      reject(new Error("The Turnstile script could not be loaded."));
    };

    if (!script) {
      script = document.createElement("script");
      script.id = SCRIPT_ID;
      script.src = SCRIPT_URL;
      script.async = true;
      script.defer = true;
    }

    script.addEventListener("load", handleLoad, { once: true });
    script.addEventListener("error", handleError, { once: true });

    if (!script.isConnected) {
      document.head.appendChild(script);
    }
  });

  return scriptPromise;
}

interface TurnstileWidgetProps {
  siteKey: string;
  resetSignal: number;
  onToken: (token: string | null) => void;
}

export default function TurnstileWidget({
  siteKey,
  resetSignal,
  onToken,
}: TurnstileWidgetProps) {
  const containerRef = useRef<HTMLDivElement>(null);
  const [retrySignal, setRetrySignal] = useState(0);
  const [message, setMessage] = useState(
    siteKey
      ? "Loading security check…"
      : "Turnstile is not configured. Set NEXT_PUBLIC_TURNSTILE_SITE_KEY to enable account access.",
  );
  const [failed, setFailed] = useState(!siteKey);

  useEffect(() => {
    if (!siteKey || !containerRef.current) {
      return;
    }

    let active = true;
    let api: TurnstileApi | null = null;
    let widgetId: string | null = null;

    void loadTurnstileApi()
      .then((loadedApi) => {
        if (!active || !containerRef.current) {
          return;
        }

        api = loadedApi;
        containerRef.current.replaceChildren();
        widgetId = api.render(containerRef.current, {
          sitekey: siteKey,
          theme: "light",
          size: "normal",
          callback: (token) => {
            if (active) {
              onToken(token);
              setMessage("Security check complete.");
              setFailed(false);
            }
          },
          "expired-callback": () => {
            if (active) {
              onToken(null);
              setFailed(true);
              setMessage("The security check expired. Please complete it again.");
            }
          },
          "timeout-callback": () => {
            if (active) {
              onToken(null);
              setFailed(true);
              setMessage("The security check timed out. Please complete it again.");
            }
          },
          "error-callback": () => {
            if (active) {
              onToken(null);
              setFailed(true);
              setMessage("The security check failed to load. Please try again.");
            }
          },
        });
        setMessage("Complete the security check to continue.");
      })
      .catch(() => {
        if (active) {
          onToken(null);
          setFailed(true);
          setMessage("The security check is unavailable. Check your connection and retry.");
        }
      });

    return () => {
      active = false;
      if (api && widgetId) {
        api.remove(widgetId);
      }
    };
  }, [onToken, resetSignal, retrySignal, siteKey]);

  return (
    <div className="turnstile-field">
      {siteKey && <div aria-label="Cloudflare Turnstile verification" ref={containerRef} />}
      <p className={failed ? "field-error" : "field-hint"} role={failed ? "alert" : "status"}>
        {message}
      </p>
      {failed && siteKey && (
        <button
          className="turnstile-retry"
          onClick={() => {
            onToken(null);
            setRetrySignal((current) => current + 1);
          }}
          type="button"
        >
          Retry security check
        </button>
      )}
    </div>
  );
}
