"use client";

import { useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { ApiError, marketplaceApi, type MarketplaceCategory, type MarketplaceListing } from "@/lib/api";
import { useAuth } from "@/contexts/auth-context";

function priceText(amount: string): string {
  return `₱${Number(amount).toLocaleString("en-PH", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

export default function MarketplacePage() {
  const router = useRouter();
  const { user, refreshUser } = useAuth();
  const [categories, setCategories] = useState<MarketplaceCategory[]>([]);
  const [listings, setListings] = useState<MarketplaceListing[]>([]);
  const [sellerListings, setSellerListings] = useState<MarketplaceListing[]>([]);
  const [category, setCategory] = useState("");
  const [search, setSearch] = useState("");
  const [categoriesLoading, setCategoriesLoading] = useState(true);
  const [categoryError, setCategoryError] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [addingId, setAddingId] = useState<number | null>(null);
  const [activatingSeller, setActivatingSeller] = useState(false);
  const [publishing, setPublishing] = useState(false);
  const [removingListingId, setRemovingListingId] = useState<number | null>(null);
  const [formError, setFormError] = useState("");
  const [sellerListingsError, setSellerListingsError] = useState("");
  const [imageFile, setImageFile] = useState<File | null>(null);
  const [imageInputKey, setImageInputKey] = useState(0);
  const [form, setForm] = useState({
    category_id: "",
    name: "",
    description: "",
    price: "",
    available_quantity: "1",
    item_condition: "good",
  });
  const isSeller = user?.roles.includes("seller") ?? false;

  useEffect(() => {
    let active = true;

    void marketplaceApi.categories()
      .then((items) => {
        if (active) {
          setCategories(items);
          if (items.length === 0) setCategoryError("No active categories are available. Refresh the page or contact an administrator.");
        }
      })
      .catch((requestError: unknown) => {
        if (active) setCategoryError(requestError instanceof Error ? requestError.message : "Could not load categories.");
      })
      .finally(() => {
        if (active) setCategoriesLoading(false);
      });

    return () => {
      active = false;
    };
  }, []);

  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(() => {
      setLoading(true);
      setError("");

      void marketplaceApi.listings({ category, q: search.trim() })
        .then((items) => {
          if (active) setListings(items);
        })
        .catch((requestError: unknown) => {
          if (active) setError(requestError instanceof Error ? requestError.message : "Could not load listings.");
        })
        .finally(() => {
          if (active) setLoading(false);
        });
    }, 180);

    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [category, search]);

  useEffect(() => {
    if (!isSeller) {
      return;
    }

    let active = true;
    void marketplaceApi.sellerListings()
      .then((items) => {
        if (active) setSellerListings(items);
      })
      .catch((requestError: unknown) => {
        if (active) {
          setSellerListingsError(requestError instanceof Error ? requestError.message : "Could not load your listings.");
        }
      });

    return () => {
      active = false;
    };
  }, [isSeller]);

  async function addToCart(listingId: number) {
    if (!user) {
      router.push("/login");
      return;
    }

    setAddingId(listingId);
    setNotice("");
    setError("");

    try {
      await marketplaceApi.addToCart(listingId);
      setNotice("Added to your cart.");
    } catch (requestError) {
      if (requestError instanceof ApiError && requestError.status === 401) {
        router.push("/login");
      } else {
        setError(requestError instanceof Error ? requestError.message : "Could not add this item.");
      }
    } finally {
      setAddingId(null);
    }
  }

  async function becomeSeller() {
    setActivatingSeller(true);
    setFormError("");

    try {
      await marketplaceApi.activateSeller();
      await refreshUser();
      setNotice("Seller access is ready. You can publish a listing below.");
    } catch (requestError) {
      setFormError(requestError instanceof Error ? requestError.message : "Could not enable seller access.");
    } finally {
      setActivatingSeller(false);
    }
  }

  async function publishListing(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPublishing(true);
    setFormError("");
    setNotice("");

    try {
      const newListing = await marketplaceApi.createListing({
        category_id: Number(form.category_id),
        name: form.name,
        description: form.description,
        price: form.price,
        available_quantity: Number(form.available_quantity),
        item_condition: form.item_condition,
        image: imageFile,
      });
      setSellerListings((current) => [newListing, ...current.filter((item) => item.id !== newListing.id)]);
      setForm({ category_id: "", name: "", description: "", price: "", available_quantity: "1", item_condition: "good" });
      setImageFile(null);
      setImageInputKey((key) => key + 1);
      setNotice("Your listing is now live.");
      try {
        setListings(await marketplaceApi.listings({ category, q: search.trim() }));
      } catch (requestError) {
        setError(requestError instanceof Error ? requestError.message : "The listing was published, but the page could not refresh.");
      }
    } catch (requestError) {
      if (requestError instanceof ApiError) {
        const validationMessages = Object.values(requestError.validationErrors).flat();
        setFormError(validationMessages.length > 0 ? validationMessages.join(" ") : requestError.message);
      } else {
        setFormError(requestError instanceof Error ? requestError.message : "Could not publish this listing.");
      }
    } finally {
      setPublishing(false);
    }
  }

  async function removeListing(listing: MarketplaceListing) {
    if (listing.status !== "available") return;
    if (!window.confirm(`Remove "${listing.name}" from the marketplace? Past orders will be kept.`)) return;

    setRemovingListingId(listing.id);
    setSellerListingsError("");
    setNotice("");

    try {
      await marketplaceApi.deactivateListing(listing.id);
      setSellerListings((current) => current.map((item) =>
        item.id === listing.id ? { ...item, status: "inactive" } : item,
      ));
      setListings((current) => current.filter((item) => item.id !== listing.id));
      setNotice("Listing removed from the marketplace. Past orders were kept.");
    } catch (requestError) {
      setSellerListingsError(requestError instanceof Error ? requestError.message : "Could not remove this listing.");
    } finally {
      setRemovingListingId(null);
    }
  }

  return (
    <main className="market-shell">
      <header className="market-header">
        <Link aria-label="Campus Market home" className="brand" href="/">
          <span className="brand-mark">C</span>
          <span>campus<span className="brand-light">market</span></span>
        </Link>
        <nav aria-label="Marketplace navigation" className="market-nav">
          {user ? <span className="market-greeting">Hi, {user.name}</span> : <Link className="text-link" href="/login">Log in</Link>}
          <Link className="button button-outline button-small" href="/cart">Cart</Link>
          {user ? <Link className="text-link" href="/dashboard">Account</Link> : <Link className="button button-small" href="/register">Join</Link>}
        </nav>
      </header>

      <section className="market-intro">
        <p className="eyebrow"><span className="eyebrow-dot" /> CAMPUS MARKETPLACE</p>
        <h1>Find something useful.<br /><span>Give good things a new home.</span></h1>
        <p>Browse student listings, shop securely, or post something for your campus community.</p>
      </section>

      {notice && <p className="market-notice" role="status">{notice}</p>}
      {error && <p className="form-alert" role="alert">{error}</p>}

      <section aria-labelledby="browse-title" className="market-content">
        <div className="market-toolbar">
          <div>
            <p className="eyebrow">STUDENT FINDS</p>
            <h2 id="browse-title">Browse listings</h2>
          </div>
          <div className="market-filters">
            <label>
              <span className="visually-hidden">Search listings</span>
              <input
                aria-label="Search listings"
                onChange={(event) => setSearch(event.target.value)}
                placeholder="Search items"
                type="search"
                value={search}
              />
            </label>
            <label>
              <span className="visually-hidden">Filter by category</span>
              <select aria-label="Filter by category" onChange={(event) => setCategory(event.target.value)} value={category}>
                <option value="">All categories</option>
                {categories.map((item) => <option key={item.id} value={item.slug}>{item.name}</option>)}
              </select>
            </label>
          </div>
        </div>

        {loading ? (
          <p className="market-empty" aria-live="polite">Loading listings…</p>
        ) : error ? (
          <p className="market-empty">Listings are temporarily unavailable. Please try again shortly.</p>
        ) : listings.length === 0 ? (
          <p className="market-empty">No listings match that search yet.</p>
        ) : (
          <div className="listing-grid">
            {listings.map((listing) => (
              <article className="listing-card" key={listing.id}>
                <div className="listing-card-top">
                  <span className="listing-category">{listing.category.name}</span>
                  <span className="listing-condition">{listing.item_condition.replace("_", " ")}</span>
                </div>
                {listing.image_url ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img alt={listing.name} className="listing-image" loading="lazy" src={listing.image_url} />
                ) : (
                  <div aria-hidden="true" className="listing-image-placeholder">No photo</div>
                )}
                <h3>{listing.name}</h3>
                <p className="listing-description">{listing.description || "A student-listed campus find."}</p>
                <p className="listing-seller">Listed by {listing.seller.name}</p>
                <div className="listing-card-bottom">
                  <strong>{priceText(listing.price)}</strong>
                  <button
                    className="button button-small"
                    disabled={addingId === listing.id}
                    onClick={() => void addToCart(listing.id)}
                    type="button"
                  >
                    {addingId === listing.id ? "Adding…" : "Add to cart"}
                  </button>
                </div>
                <p className="listing-stock">{listing.available_quantity} available</p>
              </article>
            ))}
          </div>
        )}
      </section>

      <section aria-labelledby="seller-title" className="seller-panel">
        <div className="seller-panel-heading">
          <div>
            <p className="eyebrow">PASS IT ALONG</p>
            <h2 id="seller-title">Have something to sell?</h2>
          </div>
          {!user ? (
            <Link className="button" href="/login">Log in to sell</Link>
          ) : !isSeller ? (
            <button className="button" disabled={activatingSeller} onClick={() => void becomeSeller()} type="button">
              {activatingSeller ? "Setting up…" : "Become a seller"}
            </button>
          ) : null}
        </div>
        {isSeller && (
          <>
            <form className="listing-form" onSubmit={(event) => void publishListing(event)}>
              <label>
                Item name
                <input maxLength={200} onChange={(event) => setForm({ ...form, name: event.target.value })} required value={form.name} />
              </label>
              <label>
                Category
                <select
                  disabled={categoriesLoading || categories.length === 0}
                  onChange={(event) => setForm({ ...form, category_id: event.target.value })}
                  required
                  value={form.category_id}
                >
                  <option value="">{categoriesLoading ? "Loading categories…" : categories.length === 0 ? "No categories available" : "Choose one"}</option>
                  {categories.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                </select>
                {categoryError && <span className="field-error" role="alert">{categoryError}</span>}
              </label>
              <label>
                Price (PHP)
                <input min="0.01" onChange={(event) => setForm({ ...form, price: event.target.value })} required step="0.01" type="number" value={form.price} />
              </label>
              <label>
                Quantity
                <input min="1" onChange={(event) => setForm({ ...form, available_quantity: event.target.value })} required type="number" value={form.available_quantity} />
              </label>
              <label>
                Condition
                <select onChange={(event) => setForm({ ...form, item_condition: event.target.value })} value={form.item_condition}>
                  <option value="new">New</option>
                  <option value="like_new">Like new</option>
                  <option value="good">Good</option>
                  <option value="fair">Fair</option>
                  <option value="poor">Poor</option>
                </select>
              </label>
              <label className="listing-form-wide">
                Description
                <textarea maxLength={5000} onChange={(event) => setForm({ ...form, description: event.target.value })} rows={3} value={form.description} />
              </label>
              <label className="listing-form-wide">
                Attach an image <span className="field-hint">Optional · JPG, PNG, or WebP · Up to 2 MB</span>
                <input
                  accept="image/jpeg,image/png,image/webp"
                  key={imageInputKey}
                  onChange={(event) => setImageFile(event.target.files?.[0] ?? null)}
                  type="file"
                />
                {imageFile && <span className="field-hint">Selected: {imageFile.name}</span>}
              </label>
              {formError && <p className="form-alert listing-form-wide" role="alert">{formError}</p>}
              <button className="button listing-form-wide listing-submit" disabled={publishing || categoriesLoading || categories.length === 0} type="submit">
                {publishing ? "Publishing…" : "Publish listing"}
              </button>
            </form>

            <section aria-labelledby="seller-listings-title" className="seller-listings">
              <h3 id="seller-listings-title">Your listings</h3>
              {sellerListingsError && <p className="form-alert" role="alert">{sellerListingsError}</p>}
              {sellerListings.length === 0 ? (
                <p className="field-hint">You haven’t published any listings yet.</p>
              ) : (
                <div className="seller-listing-list">
                  {sellerListings.map((listing) => (
                    <article className="seller-listing-row" key={listing.id}>
                      <div>
                        <strong>{listing.name}</strong>
                        <span className={`seller-listing-status seller-listing-status-${listing.status}`}>
                          {listing.status === "inactive" ? "Removed" : listing.status}
                        </span>
                      </div>
                      {listing.status === "available" && (
                        <button
                          className="button button-outline button-small"
                          disabled={removingListingId === listing.id}
                          onClick={() => void removeListing(listing)}
                          type="button"
                        >
                          {removingListingId === listing.id ? "Removing…" : "Remove listing"}
                        </button>
                      )}
                    </article>
                  ))}
                </div>
              )}
            </section>
          </>
        )}
      </section>
    </main>
  );
}
