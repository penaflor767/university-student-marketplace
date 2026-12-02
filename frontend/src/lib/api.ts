export type ApiValidationErrors = Record<string, string[]>;

export class ApiError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly validationErrors: ApiValidationErrors = {},
    public readonly responseBody: unknown = null,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

export interface AuthUser {
  id: number | string;
  name: string;
  username: string;
  email: string;
  roles: string[];
}

export interface RegistrationInput {
  name: string;
  username: string;
  email: string;
  password: string;
  turnstileToken: string;
}

const apiBaseUrl = process.env.NEXT_PUBLIC_API_BASE_URL?.replace(/\/+$/, "");

function getApiUrl(path: string): string {
  if (!apiBaseUrl) {
    throw new Error("NEXT_PUBLIC_API_BASE_URL is not configured.");
  }

  return `${apiBaseUrl}${path.startsWith("/") ? path : `/${path}`}`;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readValidationErrors(value: unknown): ApiValidationErrors {
  if (!isRecord(value)) {
    return {};
  }

  return Object.fromEntries(
    Object.entries(value).flatMap(([field, messages]) =>
      Array.isArray(messages)
        ? [[field, messages.filter((message): message is string => typeof message === "string")]]
        : [],
    ),
  );
}

async function readResponse(response: Response): Promise<unknown> {
  const text = await response.text();

  if (!text) {
    return null;
  }

  try {
    return JSON.parse(text) as unknown;
  } catch {
    return text;
  }
}

function errorFromResponse(status: number, body: unknown): ApiError {
  const message =
    isRecord(body) && typeof body.message === "string"
      ? body.message
      : `The request failed with status ${status}.`;
  const errors = isRecord(body) ? readValidationErrors(body.errors) : {};

  return new ApiError(message, status, errors, body);
}

function getXsrfToken(): string {
  if (typeof document === "undefined") {
    throw new Error("CSRF requests must be made from the browser.");
  }

  const cookie = document.cookie
    .split("; ")
    .find((entry) => entry.startsWith("XSRF-TOKEN="));

  if (!cookie) {
    throw new Error("The CSRF cookie was not set by the API.");
  }

  try {
    return decodeURIComponent(cookie.slice("XSRF-TOKEN=".length));
  } catch {
    throw new Error("The CSRF cookie could not be decoded.");
  }
}

async function ensureCsrfCookie(): Promise<string> {
  let response: Response;

  try {
    response = await fetch(getApiUrl("/sanctum/csrf-cookie"), {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
    });
  } catch {
    throw new Error("Unable to reach the authentication server.");
  }

  if (!response.ok) {
    throw errorFromResponse(response.status, await readResponse(response));
  }

  return getXsrfToken();
}

async function request<T>(
  path: string,
  options: { method?: string; body?: unknown; csrfToken?: string } = {},
): Promise<T> {
  const headers = new Headers({ Accept: "application/json" });

  if (options.body !== undefined) {
    headers.set("Content-Type", "application/json");
  }
  if (options.csrfToken) {
    headers.set("X-XSRF-TOKEN", options.csrfToken);
  }

  let response: Response;

  try {
    response = await fetch(getApiUrl(path), {
      method: options.method ?? "GET",
      credentials: "include",
      headers,
      body: options.body === undefined ? undefined : JSON.stringify(options.body),
    });
  } catch {
    throw new Error("Unable to reach the authentication server.");
  }

  const responseBody = await readResponse(response);

  if (!response.ok) {
    throw errorFromResponse(response.status, responseBody);
  }

  return responseBody as T;
}

function parseUserResponse(response: unknown): AuthUser {
  if (!isRecord(response) || !isRecord(response.user)) {
    throw new Error("The authentication server returned an invalid user response.");
  }

  const user = response.user;
  if (
    (typeof user.id !== "number" && typeof user.id !== "string") ||
    typeof user.name !== "string" ||
    typeof user.username !== "string" ||
    typeof user.email !== "string" ||
    !Array.isArray(user.roles) ||
    !user.roles.every((role) => typeof role === "string")
  ) {
    throw new Error("The authentication server returned an invalid user response.");
  }

  return {
    id: user.id,
    name: user.name,
    username: user.username,
    email: user.email,
    roles: user.roles,
  };
}

export const authApi = {
  googleRedirectUrl(): string {
    return getApiUrl("/api/auth/google/redirect");
  },

  async register(input: RegistrationInput): Promise<unknown> {
    const csrfToken = await ensureCsrfCookie();
    const { turnstileToken, ...fields } = input;

    return request("/api/register", {
      method: "POST",
      body: { ...fields, "cf-turnstile-response": turnstileToken },
      csrfToken,
    });
  },

  async login(input: {
    email: string;
    password: string;
    turnstileToken: string;
  }): Promise<void> {
    const csrfToken = await ensureCsrfCookie();
    const { turnstileToken, ...credentials } = input;

    await request("/api/login", {
      method: "POST",
      body: { ...credentials, "cf-turnstile-response": turnstileToken },
      csrfToken,
    });
  },

  async currentUser(): Promise<AuthUser> {
    return parseUserResponse(await request("/api/user"));
  },

  async logout(): Promise<void> {
    const csrfToken = await ensureCsrfCookie();

    await request("/api/logout", {
      method: "POST",
      csrfToken,
    });
  },

  async roleAccess(role: "buyer" | "seller" | "admin"): Promise<unknown> {
    return request(`/api/${role}/access`);
  },
};
