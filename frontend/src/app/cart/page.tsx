"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  ApiError,
  marketplaceApi,
  type DemoPaymentMethod,
  type MarketplaceCart,
  type MarketplaceOrder,
} from "@/lib/api";
import { useAuth } from "@/contexts/auth-context";

function priceText(amount: string): string {
  return `₱${Number(amount).toLocaleString("en-PH", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function pendingOrderNumberFrom(error: unknown): string | null {
  if (!(error instanceof ApiError) || error.status !== 409 || !isRecord(error.responseBody)) {
    return null;
  }

  const data = error.responseBody.data;
  return isRecord(data) && typeof data.order_number === "string"
    ? data.order_number
    : null;
}

export default function CartPage() {
  const router = useRouter();
  const { status, error: authError, refreshUser } = useAuth();
  const [cart, setCart] = useState<MarketplaceCart | null>(null);
  const [loading, setLoading] = useState(true);
  const [busyListing, setBusyListing] = useState<number | null>(null);
  const [checkingOut, setCheckingOut] = useState(false);
  const [pendingOrderNumber, setPendingOrderNumber] = useState<string | null>(null);
  const [cancellingPendingOrder, setCancellingPendingOrder] = useState(false);
  const [error, setError] = useState("");
  const [paymentMethod, setPaymentMethod] = useState<DemoPaymentMethod>("gcash");

  const loadCart = useCallback(async (clearError = true) => {
    if (clearError) setError("");
    try {
      const nextCart = await marketplaceApi.cart();
      setCart(nextCart);
      setPendingOrderNumber(nextCart.pending_order_number);
    } catch (requestError) {
      if (requestError instanceof ApiError && requestError.status === 401) {
        router.replace("/login");
      } else {
        setError(requestError instanceof Error ? requestError.message : "Could not load your cart.");
      }
    } finally {
      setLoading(false);
    }
  }, [router]);

  useEffect(() => {
    if (status === "unauthenticated") {
      router.replace("/login");
      return;
    }
    if (status !== "authenticated") return;

    let active = true;
    void marketplaceApi.cart()
      .then((result) => {
        if (active) {
          setCart(result);
          setPendingOrderNumber(result.pending_order_number);
        }
      })
      .catch((requestError: unknown) => {
        if (!active) return;
        if (requestError instanceof ApiError && requestError.status === 401) {
          router.replace("/login");
        } else {
          setError(requestError instanceof Error ? requestError.message : "Could not load your cart.");
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [router, status]);

  useEffect(() => {
    if (status !== "authenticated" || !pendingOrderNumber) return;

    let active = true;
    let checking = false;
    const synchronizePendingOrder = async () => {
      if (checking) return;
      checking = true;

      try {
        let order: MarketplaceOrder;
        try {
          order = await marketplaceApi.syncOrder(pendingOrderNumber);
        } catch (requestError) {
          if (active) {
            setError(requestError instanceof Error
              ? `Could not verify the pending checkout yet. ${requestError.message}`
              : "Could not verify the pending checkout yet.");
          }
          return;
        }

        if (!active) return;
        if (order.status === "pending") {
          setError("");
          return;
        }

        setPendingOrderNumber(null);
        if (order.status === "paid") {
          const purchasedListings = new Set(order.items.map((item) => item.listing_id));
          setCart((currentCart) => {
            if (!currentCart) return currentCart;

            const remainingItems = currentCart.data.filter(
              (item) => !purchasedListings.has(item.listing.id),
            );
            const subtotalMinor = remainingItems.reduce(
              (total, item) => total + (item.line_total ? Math.round(Number(item.line_total) * 100) : 0),
              0,
            );

            return {
              ...currentCart,
              data: remainingItems,
              subtotal: (subtotalMinor / 100).toFixed(2),
            };
          });
        }

        try {
          const updatedCart = await marketplaceApi.cart();
          if (!active) return;

          setCart(updatedCart);
          setPendingOrderNumber(updatedCart.pending_order_number);
          setError("");
        } catch (requestError) {
          if (active) {
            setError(requestError instanceof Error
              ? `The checkout status was updated, but the cart could not be refreshed. ${requestError.message}`
              : "The checkout status was updated, but the cart could not be refreshed.");
          }
        }
      } finally {
        checking = false;
      }
    };

    void synchronizePendingOrder();
    const timer = window.setInterval(() => void synchronizePendingOrder(), 10000);

    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, [pendingOrderNumber, status]);

  async function updateQuantity(listingId: number, quantity: number) {
    setBusyListing(listingId);
    try {
      await marketplaceApi.updateCartItem(listingId, quantity);
      await loadCart();
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Could not update quantity.");
    } finally {
      setBusyListing(null);
    }
  }

  async function removeItem(listingId: number) {
    setBusyListing(listingId);
    try {
      await marketplaceApi.removeFromCart(listingId);
      await loadCart();
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Could not remove this item.");
    } finally {
      setBusyListing(null);
    }
  }

  async function checkout() {
    setCheckingOut(true);
    setError("");

    try {
      const result = await marketplaceApi.checkout(
        cart?.checkout_mode === "demo" ? paymentMethod : undefined,
      );
      if (result.checkout_url) {
        const paymentUrl = new URL(result.checkout_url);
        if (paymentUrl.protocol !== "https:") {
          throw new Error("The payment provider returned an insecure checkout link.");
        }
        window.location.assign(paymentUrl.toString());
        return;
      }
      if (result.payment_mode === "demo" && result.status === "simulated") {
        router.push(`/orders/${encodeURIComponent(result.order_number)}`);
        return;
      }
      throw new Error("Checkout did not return a payment link or demo order.");
    } catch (requestError) {
      setPendingOrderNumber(pendingOrderNumberFrom(requestError));
      setError(requestError instanceof Error ? requestError.message : "Checkout could not be started.");
      await loadCart(false);
      setCheckingOut(false);
    }
  }

  async function cancelPendingCheckout() {
    if (!pendingOrderNumber) return;

    setCancellingPendingOrder(true);
    setError("");
    try {
      const order = await marketplaceApi.cancelOrder(pendingOrderNumber);
      if (order.status === "pending") {
        setError("Xendit still reports this checkout as active. Try cancelling again or finish the existing checkout.");
        return;
      }

      setPendingOrderNumber(null);
      if (order.status === "paid") {
        setError("This order is already paid; it was not cancelled.");
      }
      await loadCart(false);
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Could not cancel this checkout.");
    } finally {
      setCancellingPendingOrder(false);
    }
  }

  const hasUnavailableItems = cart?.data.some((item) => !item.available) ?? false;

  return (
    <main className="market-shell">
      <header className="market-header">
        <Link aria-label="Campus Market home" className="brand" href="/">
          <span className="brand-mark">C</span>
          <span>campus<span className="brand-light">market</span></span>
        </Link>
        <nav aria-label="Cart navigation" className="market-nav">
          <Link className="text-link" href="/marketplace">Continue shopping</Link>
          <Link className="text-link" href="/dashboard">Account</Link>
        </nav>
      </header>

      <section className="cart-content">
        <p className="eyebrow">YOUR CAMPUS FINDS</p>
        <h1>Your cart</h1>
        {error && <p className="form-alert" role="alert">{error}</p>}
        {pendingOrderNumber && (
          <div className="market-empty">
            <p>Your unpaid checkout is holding inventory. Cancel it with Xendit to restore your cart and try again.</p>
            <div className="order-actions">
              <Link className="button button-outline" href={`/orders/${encodeURIComponent(pendingOrderNumber)}`}>
                View existing order
              </Link>
              <button
                className="button"
                disabled={cancellingPendingOrder}
                onClick={() => void cancelPendingCheckout()}
                type="button"
              >
                {cancellingPendingOrder ? "Cancelling checkout…" : "Cancel unpaid checkout"}
              </button>
            </div>
          </div>
        )}
        {status === "error" ? (
          <div className="market-empty">
            <p>{authError ?? "Your account session could not be restored."}</p>
            <button className="button" onClick={() => void refreshUser().catch(() => null)} type="button">Try again</button>
          </div>
        ) : loading || status === "loading" ? (
          <p className="market-empty" aria-live="polite">Loading your cart…</p>
        ) : !cart || cart.data.length === 0 ? (
          <div className="cart-empty">
            <p>Your cart is empty for now.</p>
            <Link className="button" href="/marketplace">Browse listings</Link>
          </div>
        ) : (
          <div className="cart-layout">
            <div className="cart-items">
              {cart.data.map((item) => (
                <article className={`cart-item${item.available ? "" : " cart-item-unavailable"}`} key={item.id}>
                  <div className="cart-item-copy">
                    <span className="listing-category">{item.listing.category.name}</span>
                    <h2>{item.listing.name}</h2>
                    <p>{item.available ? `${priceText(item.listing.price)} each` : "No longer available"}</p>
                    {!item.available && <span className="cart-warning">Remove this item before checkout.</span>}
                  </div>
                  <div className="cart-item-actions">
                    <div className="quantity-control" aria-label={`Quantity for ${item.listing.name}`}>
                      <button
                        aria-label="Decrease quantity"
                        disabled={!item.available || busyListing === item.listing.id || item.quantity <= 1}
                        onClick={() => void updateQuantity(item.listing.id, item.quantity - 1)}
                        type="button"
                      >−</button>
                      <span>{item.quantity}</span>
                      <button
                        aria-label="Increase quantity"
                        disabled={!item.available || busyListing === item.listing.id || item.quantity >= item.listing.available_quantity}
                        onClick={() => void updateQuantity(item.listing.id, item.quantity + 1)}
                        type="button"
                      >+</button>
                    </div>
                    <strong>{item.line_total ? priceText(item.line_total) : "—"}</strong>
                    <button className="remove-link" disabled={busyListing === item.listing.id} onClick={() => void removeItem(item.listing.id)} type="button">
                      Remove
                    </button>
                  </div>
                </article>
              ))}
            </div>
            <aside className="cart-summary">
              <h2>Order summary</h2>
              <div><span>Subtotal</span><strong>{priceText(cart.subtotal)}</strong></div>
              {cart.checkout_mode === "demo" ? (
                <div className="cart-payment-method">
                  <label htmlFor="demo-payment-method">Choose a demo payment method</label>
                  <select
                    id="demo-payment-method"
                    onChange={(event) => {
                      const value = event.currentTarget.value;
                      if (value === "gcash" || value === "maya" || value === "cash_on_pickup") {
                        setPaymentMethod(value);
                      }
                    }}
                    value={paymentMethod}
                  >
                    <option value="gcash">GCash</option>
                    <option value="maya">Maya</option>
                    <option value="cash_on_pickup">Cash on campus meetup</option>
                  </select>
                  <p>This is a simulation only. No payment will be collected.</p>
                </div>
              ) : (
                <p>Full listing prices are charged through Xendit checkout. The amount is verified by the server before payment is accepted.</p>
              )}
              <button
                className="button cart-checkout"
                disabled={checkingOut || hasUnavailableItems || cart.data.length === 0}
                onClick={() => void checkout()}
                type="button"
              >
                {checkingOut
                  ? cart.checkout_mode === "demo" ? "Completing demo checkout…" : "Opening checkout…"
                  : cart.checkout_mode === "demo" ? "Complete demo checkout" : "Checkout"}
              </button>
              <span className="cart-currency">Currency: {cart.currency}</span>
            </aside>
          </div>
        )}
      </section>
    </main>
  );
}
