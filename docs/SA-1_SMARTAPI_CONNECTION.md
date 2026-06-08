# TradeGenome — SmartAPI Broker Connection (Phase SA-1)

> Canonical design reference for the broker-feed foundation. SA-1 is **auth
> + session + an authenticated client only** — the spine that SA-2
> (execution sync), SA-3 (market-data sync) and SA-4 (live websocket) all
> hang off. Read alongside `docs/TRADEGENOME_TRADER_LIFECYCLE_ROADMAP.md`
> §8 (feed-first decision) and `docs/CODING_STANDARDS.md` (DDD layering).
>
> **Status: SHIPPED 2026-06-06.** `app/Domain/BrokerFeed/` is built and the
> live `broker:connect` smoke test authenticates, persists an encrypted
> session, and fetches the profile against the real API. 15 tests
> (`TotpGeneratorTest` 9 + `BrokerAuthFlowTest` 6) green; suite shows no
> regressions. Two deviations from the plan below, both intentional:
> (1) the standalone `Actions/` were folded into `SmartApiAuthenticator` +
> `BrokerFeedManager` to avoid redundant indirection; (2) the console
> commands live in `app/Console/Commands/` (project convention,
> auto-discovered) rather than a domain `Console/` folder.

## 1. Purpose

The trader wants to open one dashboard and see the whole day with **no
manual data entry** (roadmap §8). Every data tile is fed by a live broker
connection. SA-1 builds the connection itself: authenticate to Angel One
SmartAPI, hold a valid session with **zero daily human touch**, and expose
an authenticated client that the data-pull slices call.

SA-1 deliberately pulls **no trading data yet**. It proves and productises
the link. If SA-1 is right, SA-2/3/4 are "call an endpoint and map the
payload"; if SA-1 is wrong, every later slice inherits the pain. So this
doc is conservative about the foundation and explicit about the seams left
for later phases.

Verified 2026-06-06: SmartAPI login returns `200 SUCCESS` with
`jwtToken` + `feedToken`; the account has `nse_fo / nse_cm / mcx_fo`
enabled. The credentials and flow in this doc are confirmed working, not
assumed.

## 2. Where SA-1 sits (and what hangs off it)

```text
SA-1  Auth & Session  ◄── this doc
  │     (BrokerFeed bounded context, broker_sessions table,
  │      server-side TOTP, jwt/feed-token lifecycle, authed client)
  ├──► SA-2  Execution sync   → reuses IMP-1 mapping → ExecutionGroup/StrategyExecution/TradeLeg
  ├──► SA-3  Market-data sync  → option chain / OI / PCR / levels snapshots
  ├──► SA-4  Live websocket    → running P&L / live quotes (feed token from SA-1)
  └──► DL-5  Today cockpit assembles all of the above + M4 scorecard/analytics
```

The connection is provider-shaped, not SmartAPI-shaped, so Kotak Neo can
later slot in as a second source (roadmap §8.0 fallback) without touching
SA-2/3/4.

## 3. Non-negotiables honoured

- **Single-tenant scoping.** `broker_sessions` and every query scope by
  `user_id`, like all repositories in this codebase.
- **Secrets never in VCS, never in logs.** Tokens are stored with the
  `encrypted` cast; credentials come from config (which reads env);
  exceptions and logs redact tokens.
- **No analytics-invariant collision.** SA-1 stores raw session state and
  (later slices) raw market snapshots — *external truth*, not analytics.
  The descriptive / derive-on-read analytics layer is untouched and still
  derives *from* this raw data.
- **Reflection stays human (roadmap §8.1).** SA-1 automates data only. It
  never fabricates bias, emotion, or lessons.
- **Laravel 13 idioms**, config-not-env access outside `config/*`, DTOs /
  Actions / Services / Repositories / Enums per `docs/CODING_STANDARDS.md`.
- **Tests never hit the live API.** All tests use `Http::fake()` with
  recorded fixtures; SQLite in-memory for the session table.

## 4. Bounded context & file layout

New context `app/Domain/BrokerFeed/`, mirroring the `BrokerImport` layout:

```text
app/Domain/BrokerFeed/
  Contracts/
    BrokerAuthenticator.php        # interface: authenticate(), refresh(), logout()
    BrokerSessionProvider.php      # interface: currentSession(), ensureFresh(), isConnected()
  Providers/SmartApi/
    SmartApiAuthenticator.php      # implements BrokerAuthenticator (login + generateTokens)
    SmartApiClient.php             # low-level authed HTTP (headers, bearer, 401→re-auth)
    SmartApiConfig.php             # typed wrapper over config('brokerfeed.smartapi')
  Actions/
    AuthenticateBrokerSession.php  # orchestrates login → persist session
    RefreshBrokerSession.php       # generateTokens → update session
  Services/
    BrokerFeedManager.php          # resolves provider; the public entry point
    TotpGenerator.php              # RFC 6238 TOTP from base32 secret (pure, unit-tested)
  Repositories/
    BrokerSessionRepository.php    # user_id-scoped persistence (interface + Eloquent impl)
  Models/
    BrokerSession.php              # encrypted token columns
  DTOs/
    BrokerSessionData.php          # jwt, refresh, feed, issuedAt, expiresAt
    BrokerProfileSnapshot.php      # name, exchanges, products (smoke-test result)
  Enums/
    BrokerProvider.php             # SmartApi, KotakNeo  (or extend BrokerImport\Enums\BrokerSource)
    BrokerSessionStatus.php        # Active, Expired, Error
  Exceptions/
    BrokerAuthException.php
    BrokerFeedException.php
  Console/
    BrokerConnectCommand.php       # php artisan broker:connect
    BrokerStatusCommand.php        # php artisan broker:status
```

> The **data-pull** contract (`BrokerDataProvider` with `orderBook()`,
> `tradeBook()`, `positions()`, `quote()`, `optionChain()`, `feedToken()`)
> is **introduced in SA-2**, not SA-1, to avoid stubbing a dozen unused
> methods now. SA-1 ships only auth + session + a `profile()` smoke call.

## 5. Data model

One additive migration, one table.

```text
broker_sessions
  id                bigint pk
  user_id           bigint  fk → users, indexed
  provider          string  (BrokerProvider value, default 'smartapi')
  client_code       string
  jwt_token         text    encrypted, nullable
  refresh_token     text    encrypted, nullable
  feed_token        text    encrypted, nullable
  status            string  (BrokerSessionStatus, default 'expired')
  issued_at         timestamp nullable
  expires_at        timestamp nullable
  last_error        text    nullable
  created_at / updated_at
  UNIQUE (user_id, provider)     -- one session row per provider per user; upsert
```

Eloquent casts: `jwt_token / refresh_token / feed_token => 'encrypted'`,
`status => BrokerSessionStatus::class`, `provider => BrokerProvider::class`,
`issued_at / expires_at => 'datetime'`. The encrypted cast means the tokens
are unreadable at rest in MySQL.

## 6. Authentication flow (SmartAPI, confirmed)

```text
AuthenticateBrokerSession
  1. TotpGenerator->generate(SMARTAPI_TOTP_SECRET)        # 6-digit, 30s window
  2. POST {base}/rest/auth/angelbroking/user/v1/loginByPassword
        headers:  Content-Type, Accept,
                  X-UserType: USER, X-SourceID: WEB,
                  X-ClientLocalIP, X-ClientPublicIP, X-MACAddress,
                  X-PrivateKey: {SMARTAPI_CLIENT_ID}
        body:     { clientcode, password: {MPIN}, totp }
  3. ⇒ data.jwtToken, data.refreshToken, data.feedToken
  4. BrokerSessionRepository->upsert(user, provider, tokens, status=Active)
  5. (optional smoke) GET /rest/secure/.../user/v1/getProfile
        ⇒ BrokerProfileSnapshot { name, exchanges[], products[] }
```

Header notes:
- `X-PrivateKey` is the **API key** (`SMARTAPI_CLIENT_ID` env, =`QOHHbREv`).
- `password` carries the **MPIN** (SmartAPI's field name is historical).
- `X-ClientPublicIP` / `X-MACAddress` are accepted as placeholders, but
  production should populate the real public IP (audit fields). SA-1 ships a
  small `ClientNetworkContext` helper returning best-effort values.

## 7. Session lifecycle — the "no daily OTP" property

The win that made SmartAPI the chosen feed: because the **TOTP secret is
ours**, re-authentication is fully automatable. There is no SMS step.

```text
ensureFresh(user, provider):
  session = repo.current(user, provider)
  if session.active and not near_expiry:   return session
  if session.refresh_token and refreshable: RefreshBrokerSession   # generateTokens
  else:                                     AuthenticateBrokerSession  # full TOTP login
```

- **Reuse, don't re-login.** SmartAPI throttles login hard (roughly
  1/sec, capped per day). The client **must** reuse the stored jwt for all
  calls and only re-auth on expiry or a `401`. Re-logging-in per request is
  a design error that will get the key rate-limited.
- **Refresh first.** `POST /rest/auth/angelbroking/jwt/v1/generateTokens`
  with the refresh token mints a new jwt + feed token without a fresh TOTP.
- **Full TOTP login** is the fallback when refresh fails.
- **Pre-warm before market.** A scheduled `broker:connect` ~08:45 IST keeps
  a fresh session before 09:15, so the cockpit is live at the bell.
- **Expiry handling.** SmartAPI does not publish a precise jwt TTL; treat it
  as same-trading-day and lean on `401`-driven re-auth rather than guessing
  `expires_at`. Store `expires_at` as a soft hint only.

## 8. Provider abstraction

```php
interface BrokerAuthenticator {
    public function authenticate(int $userId): BrokerSessionData;
    public function refresh(int $userId): BrokerSessionData;
    public function logout(int $userId): void;
}

interface BrokerSessionProvider {
    public function currentSession(int $userId): ?BrokerSessionData;
    public function ensureFresh(int $userId): BrokerSessionData;
    public function isConnected(int $userId): bool;
}
```

`BrokerFeedManager` resolves the active provider from
`config('brokerfeed.default')` (=`smartapi`). Kotak Neo later registers as
`kotak_neo` implementing the same contracts — the cockpit and SA-2/3/4 never
name SmartAPI directly.

## 9. Config & secrets

`config/brokerfeed.php` (new), read once at boot — **no `env()` outside
config**, per project rule:

```php
return [
    'default' => env('BROKER_FEED_DEFAULT', 'smartapi'),
    'smartapi' => [
        'base'        => env('SMARTAPI_BASE', 'https://apiconnect.angelbroking.com'),
        'api_key'     => env('SMARTAPI_CLIENT_ID'),      // X-PrivateKey
        'client_code' => env('SMARTAPI_CLIENT_CODE'),
        'mpin'        => env('SMARTAPI_MPIN'),
        'totp_secret' => env('SMARTAPI_TOTP_SECRET'),
    ],
];
```

Security posture:
- Dev: plaintext `.env`, gitignored (already verified untracked).
- **Production:** `SMARTAPI_TOTP_SECRET` + `SMARTAPI_MPIN` are effectively a
  permanent key to the account — they belong in an encrypted secret store
  (or app-encrypted config), never plaintext on a shared host. SA-1 notes
  this; a hardening task is filed for first deploy.
- Tokens at rest: `encrypted` cast. Never logged. Exceptions redact.

## 10. Console & scheduling

- `php artisan broker:connect {provider?}` — authenticate now, print
  profile snapshot + session status. The human-runnable smoke test.
- `php artisan broker:status` — show current session freshness without
  re-auth (for the cockpit "feed connected" dot and ops).
- Scheduler (`routes/console.php`): `broker:connect` at ~08:45 IST on
  weekdays to pre-warm. Requires an always-on worker during market hours
  (roadmap §8.5) — flagged, not solved, in SA-1.

## 11. Error handling & rate limits

| Case | Behaviour |
|---|---|
| network / timeout | `BrokerFeedException`, session left as-is, retried next `ensureFresh` |
| `401` invalid/expired session | one automatic refresh→login, then surface |
| invalid TOTP / bad creds | `BrokerAuthException`, session→`Error`, `last_error` set, **no retry storm** |
| rate-limit (`AB1004`/429) | exponential backoff; never hammer login |
| market closed | not an error; data slices handle empties (SA-2+) |

All SmartAPI responses carry `{status, message, errorcode, data}`; the
client treats `status !== true` as failure and maps `errorcode`.

## 12. Testing plan

- **Unit — `TotpGenerator`** against RFC 6238 test vectors (deterministic,
  no network). This is the piece that must be provably correct.
- **Feature — auth flow** with `Http::fake()`:
  - login fixture → asserts session row stored, tokens encrypted, status
    `Active`, correct headers/body sent (incl. `X-PrivateKey`, MPIN in
    `password`, a 6-digit `totp`).
  - `401` on a secure call → asserts one refresh/re-auth, not a loop.
  - bad-creds fixture → status `Error`, `last_error` set, no retry storm.
  - `ensureFresh` reuses a fresh session (asserts **no** second login call).
- **Scoping** — a session for user A is never returned for user B.
- **No live calls in CI.** Live verification stays a manual
  `broker:connect` run.

## 13. What SA-1 does NOT do (explicit deferrals)

- No order/trade/position pulls → **SA-2**.
- No option chain / OI / quotes / snapshots → **SA-3**.
- No websocket / live P&L → **SA-4** (uses SA-1's feed token).
- No cockpit UI → **DL-5**.
- No Kotak Neo provider yet → later, behind the same contracts.
- No multi-account / multi-user broker management UI → future.

## 14. Implementation sequence

1. **Migration + `BrokerSession` model + repository** (user-scoped, encrypted).
2. **`TotpGenerator` + unit tests** (RFC 6238). *Foundational; do first.*
3. **`config/brokerfeed.php` + `SmartApiConfig`.**
4. **`SmartApiClient`** (headers, bearer, `status!==true` handling, 401 hook).
5. **`SmartApiAuthenticator` + `AuthenticateBrokerSession` / `RefreshBrokerSession`.**
6. **`BrokerFeedManager` + `BrokerSessionProvider::ensureFresh`.**
7. **Console commands + scheduler entry.**
8. **Feature tests with `Http::fake()`.**
9. **Manual `broker:connect` smoke** against the live API to confirm parity
   with the 2026-06-06 verification.

Done when: `broker:connect` establishes and persists an encrypted session,
`broker:status` reports it fresh, a second call reuses it without
re-login, and the suite is green with zero live calls.

## 15. Open questions

1. **Session ownership** — single trading account ⇒ one `user_id`'s session,
   or is the broker account app-global (one connection, many app users)?
   Pre-PMF single-tenant suggests **one session keyed to the operating
   user**; confirm.
2. **Public IP/MAC** — populate real values (extra lookup) or ship
   placeholders for SA-1 and harden later? (Lean: placeholders now.)
3. **Pre-warm host** — where does the 08:45 scheduler run before we have an
   always-on prod worker? (Blocks reliable pre-market freshness; §8.5.)

## 16. Roadmap traceability — so nothing is missed

Every roadmap phase mapped to the slice that delivers its data and the
collection pipe (M1 manual / M2 import-or-feed / M3 market feed / M4
derived, per §7). SA-1 unlocks the M2/M3 column.

| Roadmap phase | Delivered by | Pipe | Gated on |
|---|---|---|---|
| 1 · Core foundation | shipped + SA-2 (auto fills) | M2/M4 | — |
| 2 · Market preparation | SA-3 (auto levels/context) + quick taps for bias | M3 + tiny M1 | SA-1→SA-3 |
| 3 · Derivatives intel (OI/PCR/max pain) | **SA-3** | M3 | SA-1 |
| 4 · Liquidity mapping | SA-3 + later compute | M3/M4 | SA-3 data history |
| 5 · Trade planning (scenarios) | DL-2 taps over SA-3 context | M1+M3 | SA-3 |
| 6 · Execution intelligence (checklist, R, MFE/MAE) | DL-3 (checklist) + SA-2 (R) + SA-4 (MFE/MAE via live) | M1+M2+M3 | SA-2/SA-4 |
| 7 · Behavioral intelligence | signals (built) + quick emotion taps; AI auto-detect = Tier C | M1+M4→C | data volume |
| 8 · AI trade review (plan vs actual) | REF-1A (descriptive, shipped) → Tier C prescriptive Coach | M4→C | §5 decision |
| 9 · Daily scorecard | DL-4 (derive) | M4 | SA-2 data |
| 10 · Weekly coach | AN-1 packaging → Tier C text | M4→C | data volume |
| 11 · Strategy genome | extend AN-1 cohorts | M4 | trade history |
| 12 · Digital twin | Tier C (sidecar + ML) | C | months of data + §5 |

Reading: **SA-1 → SA-2 → SA-3** unlocks phases 1–6 of the roadmap on the
data side. Phases 7–12 are then **reflection taps + derived analytics +
(eventually) the AI sidecar** — no further broker plumbing. This is the
single thread that reaches the whole roadmap without a missing link.

## 17. Decisions of record

| Decision | Status |
|---|---|
| Angel One SmartAPI is the primary feed | Accepted (verified 2026-06-06) |
| Broker connection is provider-abstracted (Kotak Neo as future second source) | Accepted |
| Pure Laravel for the connection; Python sidecar deferred to Tier C | Accepted |
| Server-side TOTP ⇒ no daily OTP | Accepted (proven) |
| SA-1 is auth/session only; data pulls in SA-2+ | Accepted |
| Market snapshots are raw external truth, not an analytics-invariant breach | Accepted |
| Reflection stays human; feed automates data only | Accepted |
