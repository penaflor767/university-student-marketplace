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

export interface MarketplaceCategory {
  id: number;
  name: string;
  slug: string;
}

export interface MarketplaceListing {
  id: number;
  name: string;
  description: string | null;
  price: string;
  image_url: string | null;
  available_quantity: number;
  status: "available" | "sold" | "inactive";
  item_condition: string;
  category: MarketplaceCategory;
  seller: { id: number; name: string };
}

export interface MarketplaceCartItem {
  id: number;
  quantity: number;
  available: boolean;
  line_total: string | null;
  listing: MarketplaceListing;
}

export type CheckoutMode = "demo" | "xendit";
export type DemoPaymentMethod = "gcash" | "maya" | "cash_on_pickup";

export interface MarketplaceCart {
  data: MarketplaceCartItem[];
  subtotal: string;
  currency: string;
  checkout_mode: CheckoutMode;
  pending_order_number: string | null;
}

export interface MarketplaceOrder {
  id: number;
  order_number: string;
  status: "pending" | "paid" | "expired" | "cancelled" | "failed" | "simulated";
  payment_method: DemoPaymentMethod | null;
  currency: string;
  total_amount: string;
  checkout_url: string | null;
  items: Array<{
    id: number;
    listing_id: number;
    listing_name: string;
    unit_price: string;
    quantity: number;
  }>;
}

export interface NewListingInput {
  category_id: number;
  name: string;
  description: string;
  price: string;
  available_quantity: number;
  item_condition: string;
  image?: File | null;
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
    if (!(typeof FormData !== "undefined" && options.body instanceof FormData)) {
      headers.set("Content-Type", "application/json");
    }
  }
  if (options.csrfToken) {
    headers.set("X-XSRF-TOKEN", options.csrfToken);
  }

  let response: Response;
  let requestBody: BodyInit | undefined;

  if (options.body !== undefined) {
    if (typeof FormData !== "undefined" && options.body instanceof FormData) {
      requestBody = options.body;
    } else {
      requestBody = JSON.stringify(options.body);
    }
  }

  try {
    response = await fetch(getApiUrl(path), {
      method: options.method ?? "GET",
      credentials: "include",
      headers,
      body: requestBody,
    });
  } catch {
    throw new Error("Unable to reach the API server.");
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

export const marketplaceApi = {
  async categories(): Promise<MarketplaceCategory[]> {
    const response = await request<{ data: MarketplaceCategory[] }>("/api/categories");
    return response.data;
  },

  async listings(filters: { category?: string; q?: string } = {}): Promise<MarketplaceListing[]> {
    const query = new URLSearchParams();
    if (filters.category) query.set("category", filters.category);
    if (filters.q) query.set("q", filters.q);
    const queryString = query.toString();
    const suffix = queryString ? `?${queryString}` : "";
    const response = await request<{ data: MarketplaceListing[] }>(`/api/listings${suffix}`);
    return response.data;
  },

  async activateSeller(): Promise<void> {
    const csrfToken = await ensureCsrfCookie();
    await request("/api/seller/activate", { method: "POST", csrfToken });
  },

  async createListing(input: NewListingInput): Promise<MarketplaceListing> {
    const csrfToken = await ensureCsrfCookie();
    const body = new FormData();
    body.append("category_id", String(input.category_id));
    body.append("name", input.name);
    body.append("description", input.description);
    body.append("price", input.price);
    body.append("available_quantity", String(input.available_quantity));
    body.append("item_condition", input.item_condition);
    if (input.image) body.append("image", input.image);

    const response = await request<{ data: MarketplaceListing }>("/api/seller/listings", {
      method: "POST",
      body,
      csrfToken,
    });
    return response.data;
  },

  async sellerListings(): Promise<MarketplaceListing[]> {
    const response = await request<{ data: MarketplaceListing[] }>("/api/seller/listings");
    return response.data;
  },

  async deactivateListing(listingId: number): Promise<void> {
    const csrfToken = await ensureCsrfCookie();
    await request(`/api/seller/listings/${listingId}`, {
      method: "DELETE",
      csrfToken,
    });
  },

  async addToCart(listingId: number): Promise<void> {
    const csrfToken = await ensureCsrfCookie();
    await request("/api/cart/items", {
      method: "POST",
      body: { listing_id: listingId, quantity: 1 },
      csrfToken,
    });
  },

  async cart(): Promise<MarketplaceCart> {
    return request("/api/cart");
  },

  async updateCartItem(listingId: number, quantity: number): Promise<void> {
    const csrfToken = await ensureCsrfCookie();
    await request(`/api/cart/items/${listingId}`, {
      method: "PATCH",
      body: { quantity },
      csrfToken,
    });
  },

  async removeFromCart(listingId: number): Promise<void> {
    const csrfToken = await ensureCsrfCookie();
    await request(`/api/cart/items/${listingId}`, {
      method: "DELETE",
      csrfToken,
    });
  },

  async checkout(paymentMethod?: DemoPaymentMethod): Promise<{
    order_number: string;
    status: MarketplaceOrder["status"];
    payment_mode: CheckoutMode;
    payment_method: DemoPaymentMethod | null;
    total_amount: string;
    currency: string;
    checkout_url: string | null;
  }> {
    const csrfToken = await ensureCsrfCookie();
    const response = await request<{
      data: {
        order_number: string;
        status: MarketplaceOrder["status"];
        payment_mode: CheckoutMode;
        payment_method: DemoPaymentMethod | null;
        total_amount: string;
        currency: string;
        checkout_url: string | null;
      };
    }>("/api/orders", {
      method: "POST",
      body: paymentMethod ? { payment_method: paymentMethod } : undefined,
      csrfToken,
    });
    return response.data;
  },

  async order(orderNumber: string): Promise<MarketplaceOrder> {
    const response = await request<{ data: MarketplaceOrder }>(
      `/api/orders/${encodeURIComponent(orderNumber)}`,
    );
    return response.data;
  },

  async cancelOrder(orderNumber: string): Promise<MarketplaceOrder> {
    const csrfToken = await ensureCsrfCookie();
    const response = await request<{ data: MarketplaceOrder }>(
      `/api/orders/${encodeURIComponent(orderNumber)}/cancel`,
      { method: "POST", csrfToken },
    );
    return response.data;
  },

  async syncOrder(orderNumber: string): Promise<MarketplaceOrder> {
    const csrfToken = await ensureCsrfCookie();
    const response = await request<{ data: MarketplaceOrder }>(
      `/api/orders/${encodeURIComponent(orderNumber)}/sync`,
      { method: "POST", csrfToken },
    );
    return response.data;
  },
};
