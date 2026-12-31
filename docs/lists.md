# The signed lists

For the Aloha mobile and desktop apps and the Aloha server app (concept section 8, Appendix A.2 and A.3).

| URL | Signed by | Consumer |
|---|---|---|
| `https://directory.aloha.social/lists/v1/keys.json` | root key (offline) | everyone |
| `https://directory.aloha.social/lists/v1/servers.json` | list key(s) | mobile and desktop apps |
| `https://directory.aloha.social/lists/v1/search.json` | list key(s) | Aloha server app |
| `https://directory.aloha.social/media/<sha256>.webp` | covered by its hash in `servers.json` | apps |

The files are static and cached by the CDN (`max-age=300`, ETag). Use `If-None-Match`. **Trust the signature, not where the file came from.**

## Envelope

```json
{
  "payload": "<base64url of the RFC 8785 canonical JSON payload>",
  "signatures": [{"kid": "aloha-list-2026a", "alg": "Ed25519", "sig": "<base64url>"}]
}
```

The signature covers the **exact bytes** of the decoded payload. Verify those bytes first, and only then parse them. During a key rotation a list carries two signatures; one valid signature from a trusted key is enough.

## Verification algorithm

The algorithm is implemented in `tools/verify-list.mjs` (Node.js, no dependencies) and `src/Crypto/ListVerifier.php`. A test checks that both accept the published lists.

1. **Pin the root public key(s)** in the app, and ship the current `keys.json` and `servers.json` with each release as a bootstrap.
2. **Verify `keys.json`** against a pinned root key: a valid `Ed25519` signature by a root `kid`, with `list == "keys"` and `version == 1`. Its serial must be higher than the last key set you accepted. Trust only keys with `"status": "active"` whose `not_after`, if present, is in the future. **There may be none left: accept such a key set too**, because this is how the only list key is revoked. Step 5 then drops the lists, and none is accepted until a newer key set names an active key.
3. **Verify the list** against those list keys, with the same envelope rules. `list` must be the name you expect (`servers` or `search`), and `version == 1`.
4. **Serial**: reject any list whose `serial` is not higher than the last one you accepted. This stops replays of an old list that still contained a server which has since been delisted. Persist the accepted serial.
5. **Remember who signed it.** Store, with each accepted list, the `kid`s of the signatures that verified. Whenever you accept a new `keys.json`, and every time you use a stored list, check that at least one of those keys is still trusted by step 2 (in the current key set, `active`, and `not_after`, if present, still in the future). If none is, drop the list: stop using it, set its serial floor back to the serial of the bootstrap list shipped with the app (a client that ships no bootstrap list, such as a server, sets it back to 0), and fetch the list again. Without this rule a stolen list key pins a client for good: a forged list with a huge serial makes every later genuine list fail step 4, even after the key was revoked.
6. **Time**: reject an `issued_at` more than 5 minutes in the future. An expired list (`expires_at`, 30 days after issue) is still used but marked as old. **After 90 days without a fresh list, stop recommending servers.**
7. **On a signature or serial failure, fetch `keys.json` again** (a list key may have been rotated or revoked; step 5 then drops a forged list), then retry once. Report failures anonymously with `POST /api/v1/lists/failures {"list": "servers", "reason": "signature"}`. Reasons are `signature`, `serial`, `format`, `expired` and `keys`. Only a counter is kept.

The reference verifiers check one list at a time and keep no state: the last accepted serial is passed in (`--last-serial`, `$lastSerial`) for step 4, and steps 5 and 7 are up to the client.

```sh
node tools/verify-list.mjs --root aloha-root-2026=<base64url root key> --keys keys.json --list servers.json
```

## Size limit

- **Clients** refuse an envelope over a fixed size, to bound memory. Accept at least 8 MB (8,000,000 bytes), as the reference verifiers do. Aloha Social versions before that change accept 2 MB.
- **The directory** publishes at most `list_max_bytes` (a threshold in `config.php`, 2,000,000 by default, 8,000,000 at most). Raise it once the clients with the 2 MB limit are gone. For orientation: 2 MB hold about 370 servers with long texts of ordinary length, or about 1,400 without any.
- **A list that would be larger gets shorter instead of failing**, because a list that cannot be published cannot drop a hostile server either. The longest texts are left out first, whichever server they belong to: `long_description` is missing and `rules` is an empty list. Show the link to `terms_url` in that case; the server's page on the website still has the full texts. Only when no long text is left are whole entries left out, the most recently listed first.
- `app:monitor` warns from 75% (`alarm_list_size_percent`), and `/metrics` reports `list_size_bytes` and how many entries were shortened or left out. The curators get an e-mail when a server is left out.

## Payload of `servers.json`

```json
{
  "list": "servers", "version": 1, "serial": 1794586000,
  "issued_at": "2026-11-13T12:00:00Z", "expires_at": "2026-12-13T12:00:00Z",
  "min_server_version": "0.26.299",
  "media_base_url": "https://directory.aloha.social/media/",
  "entries": [{
    "domain": "social.example.org",
    "name": "Example Social",
    "description": "A friendly general-purpose server for people in Hamburg.",
    "long_description": "…",
    "logo": "sha256:9f2c…", "banner": "sha256:…",
    "languages": ["de", "en"], "topic": "general", "audience": "…",
    "region": {"hosting": "DE", "operator_seat": "DE", "gdpr": true},
    "operator": {"name": "Example e.V.", "type": "association", "website": "https://…", "funding": "donations",
                 "commitment_until": "2028-12", "shutdown_notice_months": 3},
    "moderation": {"moderators": 4, "response_hours": 24, "policy_url": "https://…"},
    "terms_url": "https://…", "privacy_url": "https://…", "rules": ["…"], "min_age": 16,
    "signup": {"mode": "approval", "email_required": true, "state": "open", "capacity": "plenty", "approval_wait": "short"},
    "account": {"storage_mb": 2048, "media_mb": 40, "features": ["dm", "shorts", "video"]},
    "atproto": {"enabled": true, "handle_example": "alice.social.example.org", "move_away": false},
    "state": "featured",
    "weight": 1,
    "balance": 1,
    "listed_since": "2026-06-30", "reviewed_at": "2026-09-30"
  }]
}
```

- **`state`** is `featured`, `listed` or `full`. Paused, delisted and withdrawn servers are not in the list.
- **`signup.state`** is `open`, `closed` (no free accounts or signup closed) or `unavailable` (no heartbeat for 3 hours).
- **`capacity`** is `plenty` (100 or more free accounts), `some` (20–99), `few` (1–19) or `full`.
- **`approval_wait`** is `none`, `short` or `long`.
- **Optional fields are omitted** rather than set to `null`. Ignore fields you do not know.
- **`atproto.enabled`** says whether the server supports Bluesky, in every entry: `true` only while the automatic checks confirm that its Bluesky handles work, with `handle_example` and `move_away` beside it. Treat a missing `atproto` as not supported.
- **Logos and banners**: `logo` and `banner` are `sha256:<hex>`. Fetch `media_base_url + hex + ".webp"` and check that the SHA-256 of the bytes matches before showing the image.
- **Numbers in canonical JSON**: `weight` is a number from 0.5 to 2, `balance` from 0.25 to 1. RFC 8785 writes `1.0` as `1`.
- **`weight`** is set by the curators (for example, to support a new server in an underserved language).
- **`balance`** is computed daily by the directory. It drops below 1 while a featured server takes much more than its fair share of the newcomers in its primary language (from the account totals in heartbeats), and returns to 1 when the spread evens out. Treat a missing `balance` as 1.

### Choosing the suggested server (concept 9.2, on the device)

1. **Filter.** Keep entries with `state == "featured"`, `signup.state == "open"` and `capacity != "full"`. The person's language must be in `languages`, with English as the fallback, and the person must meet `min_age`.
2. **Score.** Favour the person's region, a short `approval_wait` and a higher `capacity`, with a soft cap. Multiply by `weight` and by `balance`.
3. **Pick.** Among the top five, pick one at random, weighted by score.
4. **Live check.** Before signup, call the chosen server's `/api/v2/instance`. If it is now full, move on to the next server and say so.

No data about the person leaves the device.

## Payload of `search.json`

```json
{
  "list": "search", "version": 1, "serial": 1794586000, "issued_at": "…", "expires_at": "…",
  "entries": [
    {"kind": "aloha", "domain": "search.example.net", "capabilities": ["accounts", "hashtags"],
     "languages": ["en", "de"], "rate_limit_per_minute": 60, "index_policy_url": "https://…",
     "log_retention_days": 7, "weight": 1},
    {"kind": "atproto_appview", "url": "https://public.api.bsky.app", "capabilities": ["accounts"],
     "methods": ["app.bsky.actor.searchActorsTypeahead", "app.bsky.actor.searchActors"], "authenticated": false}
  ]
}
```

- **Which providers appear.** A provider is included only while it is listed, a curator has accepted it as a provider, its heartbeat is fresh, and its heartbeat confirms each capability.
- **Weight.** Its `weight` already includes the load hint.
- **How servers use the list.** Servers use up to 4 providers, preferring shared languages and then rotating at random. They respect `429` and `Retry-After`, and query the AppView without authentication (concept 10.3, 15.3).
- **Unknown kinds.** Ignore any `kind` you do not know.

## Payload of `keys.json`

```json
{"list": "keys", "version": 1, "serial": 3, "issued_at": "…", "expires_at": "…",
 "keys": [{"alg": "Ed25519", "kid": "aloha-list-2026a", "public_key": "<base64url>", "status": "active"},
          {"alg": "Ed25519", "kid": "aloha-list-2025b", "public_key": "<base64url>", "status": "revoked"}]}
```
