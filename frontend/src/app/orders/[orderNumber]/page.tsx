"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import {
  marketplaceApi,
  type DemoPaymentMethod,
  type MarketplaceOrder,
} from "@/lib/api";
import { useAuth } from "@/contexts/auth-context";

const paymentMethodLabels: Record<DemoPaymentMethod, string> = {
  gcash: "GCash",
  maya: "Maya",
  cash_on_pickup: "Cash on campus meetup",
};

function priceText(amount: string, currency: string): string {
  return `${currency} ${Number(amount).toLocaleString("en-PH", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

export default function OrderStatusPage() {
  const params = useParams<{ orderNumber: string }>();
  const orderNumber = params.orderNumber;
  const router = useRouter();
  const { status, error: authError, refreshUser } = useAuth();
  const [order, setOrder] = useState<MarketplaceOrder | null>(null);
  const [error, setError] = useState("");
  const [refreshing, setRefreshing] = useState(false);

  const refreshOrder = useCallback(async (verifyWithXendit = false, clearExistingError = true) => {
    setRefreshing(true);
    if (clearExistingError) setError("");
    try {
      const currentOrder = await (verifyWithXendit
        ? marketplaceApi.syncOrder(orderNumber)
        : marketplaceApi.order(orderNumber));
      setOrder(currentOrder);
      if (currentOrder.status !== "pending") setError("");
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Could not check this order.");
    } finally {
      setRefreshing(false);
    }
  }, [orderNumber]);

  useEffect(() => {
    if (status === "unauthenticated") {
      router.replace("/login");
      return;
    }
    if (status !== "authenticated") return;

    let active = true;
    const returnResult = new URLSearchParams(window.location.search).get("result");
    const loadOrder = async () => {
      const currentOrder = await marketplaceApi.order(orderNumber);
      if (!active) return;

      setOrder(currentOrder);
      if (currentOrder.status !== "pending") return;

      try {
        const verifiedOrder = returnResult === "cancelled"
          ? await marketplaceApi.cancelOrder(orderNumber)
          : await marketplaceApi.syncOrder(orderNumber);
        if (active) setOrder(verifiedOrder);
      } catch (requestError: unknown) {
        if (!active) return;

        const message = requestError instanceof Error
          ? requestError.message
          : "Could not verify this order right now.";
        setError(`${message} The order remains unconfirmed; do not pay again until its status can be verified.`);
      }
    };

    void loadOrder().catch((requestError: unknown) => {
      if (active) setError(requestError instanceof Error ? requestError.message : "Could not load this order.");
    });

    return () => {
      active = false;
    };
  }, [orderNumber, router, status]);

  useEffect(() => {
    if (!order || order.status !== "pending") return;
    const timer = window.setInterval(() => void refreshOrder(false, false), 5000);
    return () => window.clearInterval(timer);
  }, [order, refreshOrder]);

  const statusText = order?.status === "paid"
    ? "Payment confirmed"
    : order?.status === "simulated"
      ? "Demo checkout complete"
    : order?.status === "expired"
      ? "Checkout expired"
      : order?.status === "cancelled"
        ? "Checkout cancelled"
      : order?.status === "failed"
        ? "Checkout could not be started"
        : "Awaiting payment confirmation";

  return (
    <main className="market-shell">
      <header className="market-header">
        <Link aria-label="Campus Market home" className="brand" href="/">
          <span className="brand-mark">C</span>
          <span>campus<span className="brand-light">market</span></span>
        </Link>
        <nav aria-label="Order navigation" className="market-nav">
          <Link className="text-link" href="/marketplace">Marketplace</Link>
          <Link className="text-link" href="/dashboard">Account</Link>
        </nav>
      </header>

      <section className="order-panel">
        <p className="eyebrow">ORDER STATUS</p>
        <h1>{order ? statusText : "Checking your order…"}</h1>
        {status === "error" ? (
          <div className="market-empty">
            <p>{authError ?? "Your account session could not be restored."}</p>
            <button className="button" onClick={() => void refreshUser().catch(() => null)} type="button">Try again</button>
          </div>
        ) : error && <p className="form-alert" role="alert">{error}</p>}
        {order ? (
          <>
            <p className="order-number">Order reference: <strong>{order.order_number}</strong></p>
            <div className={`order-status-badge order-status-${order.status}`}>
              {order.status === "simulated" ? "Demo simulation" : order.status}
            </div>
            {order.status === "simulated" && (
              <p className="order-pending-note">
                This is a project simulation; no payment was collected.
                {order.payment_method && ` Selected method: ${paymentMethodLabels[order.payment_method]}.`}
              </p>
            )}
            {order.status === "cancelled" && (
              <p className="order-pending-note">
                Xendit confirmed the checkout was cancelled. Your cart items were kept.
              </p>
            )}
            <div className="order-lines">
              {order.items.map((item) => (
                <div key={item.id}>
                  <span>{item.listing_name} × {item.quantity}</span>
                  <strong>{priceText((Number(item.unit_price) * item.quantity).toFixed(2), order.currency)}</strong>
                </div>
              ))}
              <div className="order-total">
                <span>Total</span>
                <strong>{priceText(order.total_amount, order.currency)}</strong>
              </div>
            </div>
            {order.status === "pending" && (
              <p className="order-pending-note">
                A browser return alone does not confirm payment. Refresh status to have the backend verify the session with Xendit.
              </p>
            )}
          </>
        ) : !error ? <p className="market-empty">Loading order details…</p> : null}
        <div className="order-actions">
          <button
            className="button button-outline"
            disabled={refreshing}
            onClick={() => void refreshOrder(order?.status === "pending")}
            type="button"
          >
            {refreshing ? "Checking…" : "Refresh status"}
          </button>
          <Link className="button" href={order?.status === "cancelled" ? "/cart" : "/marketplace"}>
            {order?.status === "cancelled" ? "Back to cart" : "Back to marketplace"}
          </Link>
        </div>
      </section>
    </main>
  );
}
