# Cloudflare Turnstile setup

The registration and login forms use explicit Turnstile rendering. The browser
sends the generated `cf-turnstile-response` token to Laravel; Laravel verifies
it with Cloudflare Siteverify before validating account fields or attempting
authentication. Verification failures and timeouts are rejected. The Turnstile
secret belongs only in `backend/.env`.

## Local development

Cloudflare provides public dummy keys that work on localhost. To exercise
successful local challenges, set the matching pair:

```dotenv
# frontend/.env.local
NEXT_PUBLIC_TURNSTILE_SITE_KEY=1x00000000000000000000AA

# backend/.env
TURNSTILE_SITE_KEY=1x00000000000000000000AA
TURNSTILE_SECRET_KEY=1x0000000000000000000000000000000AA
```

These are Cloudflare test keys, not production credentials. Test keys return
dummy tokens and must not be used to protect a public production site. Restart
the frontend and Laravel processes after changing environment values.
Cloudflare displays a testing notice with these keys; it is part of the
provider-hosted widget and cannot be removed through application styling. Use
a real Cloudflare widget's matching site key and secret to remove the notice.

The login and registration pages use Turnstile's standard 300-by-65-pixel
rectangular size. Cloudflare renders the widget inside its own iframe, so the
application cannot restyle the widget itself.

If PHP's cURL uses OpenSSL and Siteverify fails TLS certificate validation
(for example, cURL error 60), configure `TURNSTILE_CA_BUNDLE` in
`backend/.env` to an up-to-date PEM CA bundle from a trusted source. PHP
installations with a correctly configured `curl.cainfo` do not need this
setting. Do not disable TLS certificate verification.

Cloudflare also documents an always-failing pair for exercising widget failures:

```dotenv
NEXT_PUBLIC_TURNSTILE_SITE_KEY=2x00000000000000000000AB
TURNSTILE_SITE_KEY=2x00000000000000000000AB
TURNSTILE_SECRET_KEY=2x0000000000000000000000000000000AA
```

The frontend public site key can be exposed in the browser. The Laravel secret
must never be added to a `NEXT_PUBLIC_` variable, frontend source, or frontend
environment file.

## Production

Create a Turnstile widget in Cloudflare and allow only the production frontend
hostname. Set the real public site key in `frontend/.env.local` or the frontend
deployment environment as `NEXT_PUBLIC_TURNSTILE_SITE_KEY`. Set the matching
real site key and secret in Laravel's deployment environment as
`TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY`. Keep the secret in the backend
secret manager or backend environment only; do not commit either credential.

The client widget and backend Siteverify secret must belong to the same
Cloudflare widget. Continue using the Laravel API URL configured by
`NEXT_PUBLIC_API_BASE_URL`; cookie credentials and Sanctum CSRF handling remain
required for login, registration, and logout requests.

Automated tests mock the Siteverify endpoint and do not call Cloudflare.

References:

- [Cloudflare Turnstile test keys](https://developers.cloudflare.com/turnstile/troubleshooting/testing/)
- [Cloudflare client-side rendering](https://developers.cloudflare.com/turnstile/get-started/client-side-rendering/)
- [Cloudflare server-side validation](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/)
