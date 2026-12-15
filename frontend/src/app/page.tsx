import Link from "next/link";

export default function Home() {
  return (
    <main className="landing-page">
      <header className="site-header">
        <Link aria-label="Campus Market home" className="brand" href="/">
          <span className="brand-mark">C</span>
          <span>campus<span className="brand-light">market</span></span>
        </Link>
        <nav aria-label="Main navigation" className="header-actions">
          <Link className="text-link" href="/marketplace">Browse</Link>
          <Link className="text-link" href="/login">Log in</Link>
          <Link className="button button-small" href="/register">Create account</Link>
        </nav>
      </header>

      <section className="hero">
        <div className="hero-copy">
          <p className="eyebrow"><span className="eyebrow-dot" /> MADE FOR CAMPUS LIFE</p>
          <h1>Good finds.<br /><span>Good neighbours.</span></h1>
          <p className="hero-description">
            Buy, sell, and pass things along with the people who know campus best.
            A more useful marketplace starts right here.
          </p>
          <div className="hero-actions">
            <Link className="button" href="/marketplace">Explore marketplace <span aria-hidden="true">→</span></Link>
            <Link className="text-link" href="/register">Join your campus</Link>
          </div>
          <div className="trust-note">
            <span className="trust-icon" aria-hidden="true">✓</span>
            <span>University community, built on trust</span>
          </div>
        </div>
        <div aria-label="A small preview of the campus marketplace" className="marketplace-preview">
          <div className="preview-topline">
            <span className="preview-label">AROUND CAMPUS</span>
            <span className="live-indicator">TODAY</span>
          </div>
          <div className="preview-card preview-card-featured">
            <div className="item-art item-books" aria-hidden="true"><span>READ<br />MORE</span></div>
            <div className="item-copy">
              <span className="item-category">TEXTBOOKS</span>
              <strong>Designing with Type</strong>
              <span className="item-meta">School of Arts · 2 min ago</span>
              <b className="item-price">$24</b>
            </div>
          </div>
          <div className="preview-card preview-card-secondary">
            <div className="item-art item-lamp" aria-hidden="true"><span>✦</span></div>
            <div className="item-copy">
              <span className="item-category">DORM FINDS</span>
              <strong>Desk lamp, barely used</strong>
              <span className="item-meta">North Residence · 18 min ago</span>
              <b className="item-price">$12</b>
            </div>
          </div>
          <div className="preview-note">
            <span className="note-avatar">J</span>
            <span><strong>Jamie from campus</strong><small>Just found their next read</small></span>
            <span aria-hidden="true" className="note-check">✓</span>
          </div>
        </div>
      </section>

      <footer className="landing-footer">
        <span>Useful things find new homes.</span>
        <span>For students, by students.</span>
      </footer>
    </main>
  );
}
