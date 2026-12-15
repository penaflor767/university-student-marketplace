# Google OAuth setup

Google sign-in uses Laravel Socialite with a server-side OAuth code exchange.
The callback runs through Laravel's web/session middleware so Socialite can
validate its session-bound OAuth state. A successful callback authenticates
through the existing `web` guard, regenerates the session, and redirects to the
frontend dashboard. The frontend restores the Sanctum session through its
existing `/api/user` request.

## Google Cloud Console

1. Create or select a Google Cloud project.
2. Configure the OAuth consent screen and add development accounts as test
   users while the app is in testing mode.
3. Create an OAuth client ID with application type **Web application**.
4. Add the frontend origin under **Authorized JavaScript origins**:
   `http://localhost:3000`
5. Add the Laravel callback under **Authorized redirect URIs**:
   `http://localhost:8000/api/auth/google/callback`

For production, add the exact HTTPS frontend origin and backend callback URI
for the deployed hosts. Google requires an exact redirect URI match.

## Local environment

Set these in `backend/.env`; never put the client secret in frontend variables:

```dotenv
GOOGLE_CLIENT_ID=your-google-client-id
GOOGLE_CLIENT_SECRET=your-google-client-secret
GOOGLE_REDIRECT_URI=http://localhost:8000/api/auth/google/callback
GOOGLE_CA_BUNDLE=
FRONTEND_URL=http://localhost:3000
SANCTUM_STATEFUL_DOMAINS=localhost:3000,localhost:8000
```

Use the client ID and secret from the same Google OAuth web client. Keep
credentials out of source control and chat. Restart Laravel after changing
environment configuration. The Next.js app uses the existing
`NEXT_PUBLIC_API_BASE_URL` to reach the backend; no Google credential is needed
in the frontend environment. `GOOGLE_CA_BUNDLE` is optional and should point
to a trusted PEM CA bundle only if PHP reports a certificate-verification
failure when exchanging the authorization code.

Google sign-in is restricted on the backend to exact email domains in
`GOOGLE_ALLOWED_EMAIL_DOMAINS`. The default for Caraga State University is
`carsu.edu.ph`; use a comma-separated list if the university has additional
official student or faculty email domains:

```dotenv
GOOGLE_ALLOWED_EMAIL_DOMAINS=carsu.edu.ph,additional.official-domain.edu.ph
```

Only verified Google emails whose domain exactly matches an allowlisted domain
can create or access an account. Subdomains and lookalike domains are not
accepted. Confirm the institution's official email domains before adding them.

## Test sign-in

1. Start Laravel at `http://localhost:8000` and Next.js at
   `http://localhost:3000`.
2. Open `/login` and click **Continue with Google**.
3. Complete Google consent using a verified account on an allowed university
   email domain.
4. Confirm the browser returns to `/dashboard` and shows the account and its
   Buyer role (for a newly created account).
5. Refresh the dashboard and confirm the Sanctum session remains active.
6. Log out and confirm protected pages redirect to login.

The backend matches accounts by verified email. Existing accounts retain their
profile and roles; newly created Google accounts receive only the Buyer role.
Google access and refresh tokens are not stored or sent to the frontend.
Email/password login and its Turnstile requirement are unchanged. OAuth uses
Google's own consent flow and session-bound state rather than a CAPTCHA token
across the external redirect.

## Common errors

- **`redirect_uri_mismatch`**: Make the Google Console URI exactly match
  `GOOGLE_REDIRECT_URI`, including scheme, host, port, path, and trailing slash.
- **Google sign-in not configured**: Check that the three `GOOGLE_*` values are
  set in Laravel's environment and clear Laravel's config cache if enabled.
- **Consent denied**: Try again and approve access; the app returns to login
  with a safe cancellation message.
- **Unverified email**: Use a Google account whose email is verified.
- **University email required**: Sign in with an account on an exact domain
  listed in `GOOGLE_ALLOWED_EMAIL_DOMAINS` in the backend environment.
- **State validation failed**: Start from the app's login page, keep cookies
  enabled, and avoid reusing or opening an old callback URL. The callback
  requires the session that initiated OAuth.
- **Google token exchange fails with cURL error 60**: Set `GOOGLE_CA_BUNDLE`
  in `backend/.env` to the path of a current, trusted PEM CA bundle, then clear
  Laravel's config cache and restart the backend. TLS verification remains
  enabled; do not set Guzzle's `verify` option to `false`.
- **Session does not persist after callback**: Confirm Laravel's session
  driver is working, the frontend/API hosts and cookie settings are compatible,
  `FRONTEND_URL` is correct, and `SANCTUM_STATEFUL_DOMAINS` includes the
  frontend host. For production, use HTTPS and configure secure cookie and
  shared-domain settings appropriate to the deployment.
- **App is in Google testing mode**: Add the account under OAuth consent-screen
  test users or publish the consent configuration as appropriate.

Automated callback tests mock Socialite and do not contact Google. Real Google
sign-in requires configured credentials and the matching Cloud Console setup.
