# Security checks

These checks complement Codex Security and manual review. They do not certify that the application
is secure. Scanner configuration and tool versions are reviewed code.

## Required local scans before a release

The maintainer requires fresh subscription-based Codex Security repository scans
of **both API and UI** before releasing changed code, including previews. Follow
[the release rule in AGENTS.md](../AGENTS.md): scan the exact component commits,
review findings and coverage, fix confirmed issues, and retain evidence privately.
Codex loads the root rule automatically; Claude Code imports it through
`CLAUDE.md`. Failed, incomplete, dry-run, or stale scans do not satisfy this rule.
CI runs no Codex Security scan; this local scan is the only one.

## Account lifecycle binding

Sessions, impersonation targets and API keys bind to an opaque identifier in the API-owned
`restv2_account_instances` table, alongside the upstream creation timestamp. Foreign keys to
`admin.username` and `mailbox.username` delete that identifier when an account is deleted and
preserve it on rename. This also covers legacy writes and recreation within the same second,
without changing upstream tables or password-change behavior. API-key creation locks its owner
through issuance; missing bindings fail authentication.

The migration binds existing keys only when their current creation-time binding still matches.
Existing browser sessions require a new sign-in after this upgrade. Operators restoring accounts
with foreign-key checks disabled must invalidate existing credentials as part of that privileged
database restore; such writes bypass normal database integrity controls.

Mailbox deletion and rename intentionally maintain all references to that mailbox, including
alias recipients in other domains (mailbox specification FR-041/FR-045). This does not authorize
arbitrary edits to those aliases. Deletion previews retain the cascade counts but disclose alias
addresses only within the caller's alias scope, including aliases of assigned domains.

## Identity-provider session and suspension policy

A provider template cannot reactivate an existing inactive or login-disabled mailbox during
sign-in. The mailbox updater checks its current state under the write lock before applying
any template fields. An administrator must explicitly reactivate it; active mailboxes still
receive mapped-template updates, including a template that disables them.

Provider access-token expiry and the local browser session have separate lifetimes. As required
by feature 012 FR-026, a provider that supplies a refresh token is revalidated after five minutes;
failure ends the session. Without a refresh token, the local session follows the ordinary session
policy and is not revalidated with the provider. Provider-side logout or access-token expiry alone
does not revoke that session. Local account/domain deactivation, account replacement, authentication
source changes, removal of the provider configuration, and local session revocation still end access.
Operators requiring provider-driven revocation must configure refresh-token issuance. This legacy
compatibility rule does not permit an expired token to authenticate a new session.

## Legacy factor ownership

Upstream `tfa` and `fido2` rows identify their owner by username, without an account kind.
API v2 refuses second-factor and passkey management when an administrator and an authenticating
mailbox share that name. Shared factors cannot complete sign-in or password-reset verification;
pending sign-ins are cancelled if a collision appears. A suspended shared set cannot enable a
password-only login that reactivates another account's factors.

Mailbox creation and rename cannot claim an administrator name. Rename, deletion and factor
suspension refuse ambiguous existing accounts before moving or deleting shared credentials.
Legacy collisions require operator repair: establish distinct account names and verify factor
ownership before re-enrolment. API v2 does not guess which account owns legacy credentials or
alter the upstream schema. Legacy UI/API v1 remain separate implementations.

## Quarantine MIME limits

Quarantine MIME parsing has a global budget of 256 parts, checked incrementally before creating
attachment streams. The pinned mailparse extension's per-parent and nesting limits alone do not
bound a nested message's total part count. Preview and attachment extraction refuse excessive
complexity with `409 quarantine-message-too-complex`; authorized raw-message downloads still
follow their existing byte limit. A detail view without attachment permission skips attachment
decoding. Regression tests cover nested multipart input below the raw-byte limit, ordinary MIME
fixtures, permission-limited previews, and unchanged raw downloads.

## Quarantine notification links

The release and delete links of notification emails (`/qhandler/<action>/<secret>`) are the only
operations of this API that change mailcow data without sign-in. The secret is mailcow's `qhash`,
which the notifier writes into the email; the link's holder is the authorised party, as in legacy.

- Opening a link never changes an item. nginx answers `GET` and `HEAD` with the web app's entry
  page and sends neither the secret nor a query or referrer to the web app's container. The
  operations are `POST` only, so mail clients, link scanners and prefetching cannot confirm.
- `previewQuarantineLink` and `confirmQuarantineLink` read the secret from the JSON body only, need
  the browser session's anti-forgery token, refuse cross-site requests and API keys, and share a
  limit of 60 requests a minute per client address.
- The recipient must be a mailbox with the quarantine permission. A confirmation checks this again
  while it holds the item's lock, and releases without learning, or deletes, exactly this item.
- The preview returns headers and the spam filter's verdict, never the body or attachments.
- Public errors carry no mail server answer and name no dependency. Unknown, used and no longer
  permitted links answer the same `404`.
- The secret is never returned, audited or logged: the access log is off for link addresses, the
  database connection masks bindings in exception messages, and confirmations are audited without
  an actor as `notificationLink`.
- The classic page's form post to the same address still reaches mailcow's `qhandler.php`, which is
  upstream behaviour outside this API.

Regression tests: `tests/Feature/Quarantine/QuarantineNotificationLinkTest.php`, the web app's
`tests/e2e/quarantine/notification-link.spec.ts` and the installer's `scripts/test-nginx.py`.

## Sync-job credential destinations

API v2 requires a non-empty remote password in the same request when an edit changes the IMAP
host, port, encryption or remote username of a job with a stored password. The check uses the
locked current row; an omitted or empty password cannot redirect the retained credential.
Host letter case and unrelated configuration edits can retain it. The UI adds an early check
and explanation, but the API is authoritative for all callers.

The upstream mailcow runner and legacy UI/API v1 are separate codebases and are not modified by
this rule. Their stored-credential edit and read policies require a separate upstream review;
API v2's write-only response and destination checks do not constrain those endpoints.

## Sieve parser isolation

Sieve validation runs the unmodified upstream parser in a PHP child with a one-second wall
deadline, a one-second CPU execution limit, 64 MiB memory, a one-MiB input ceiling and 16 KiB
combined output ceiling. The child receives no application environment. Ordinary syntax errors
retain the upstream message; timeout, memory, and output-limit failures refuse validation.
This bounds token-dense or deeply nested scripts on validation, mailbox filter writes, and
global filter writes without changing the vendored parser.

## Routine checks

The normal CI workflow calls `security.yml` on pull requests, main pushes and release tags.
It must pass before images or installer releases are published. A separate weekly run catches
new advisories even when application code has not changed.

| Check | Coverage | Gate |
| --- | --- | --- |
| Gitleaks CLI | All fetched Git history, default detectors and mailcow API keys | Any unreviewed finding or scanner failure |
| Semgrep CE | Selected PHP/Laravel, JS/TS and Python rules; see `security/tools.json` for this repository's targets | Any selected rule finding, invalid rule or scanner failure |
| Dependency audit | Composer lockfile including development packages in the API; existing npm audit policy in the UI | Composer advisories; npm production moderate+ and development critical |
| Trivy | Production Dockerfiles and container OS/application packages | High/critical configuration issues and **fixable** high/critical image vulnerabilities |
| Installer integration | Rendered Compose, secrets handling, rollback, route ownership and privilege restrictions | Any test failure |
| CodeQL | UI JavaScript/TypeScript, installer Python and GitHub Actions | Findings appear in GitHub code scanning; configure rulesets to require this check |

CodeQL does not support PHP. Semgrep CE has limited interprocedural coverage; source scanning is
not a substitute for the API's authorization matrices and targeted lifecycle tests.
Trivy does not scan our Compose or Ansible syntax: the installer integration tests cover deployment
behavior, rather than reporting an empty Trivy scan as successful coverage.

The Python runner downloads Gitleaks and Trivy binaries only after SHA-256 verification.
Semgrep and ZAP images are pinned by digest. Selected upstream Semgrep rules are pinned by commit
and individual checksums and run with metrics disabled and no network access. Rules remain under
[their upstream license](https://semgrep.dev/legal/rules-license); this project references and downloads them,
without copying them into its application source license.

## Local commands

Requirements: Linux x86_64, Python 3.9+, Git, Docker, and Internet access to download scanners and
vulnerability databases. Container image scans can inspect AMD64 or ARM64 images without executing them.

Run from the repository root, after committing changes so the history scan includes them:

```sh
python3 scripts/security/check.py secrets
python3 scripts/security/check.py source
python3 scripts/security/check.py config
```

In either application repository, scan a local or published image:

```sh
python3 scripts/security/check.py image --image IMAGE --platform linux/amd64
python3 scripts/security/check.py image --image IMAGE --platform linux/arm64
```

Reports go in ignored `security-reports/`. Gitleaks values are redacted. Image reports retain **all
severities and unfixed vulnerabilities**, even though the release gate blocks fixable high/critical
findings. CycloneDX SBOMs accompany image reports. Review unfixed findings before release.
The CI artifact retention is 7 days (14 days for release image evidence).

Before moving `latest` or version tags, the publishing job scans both architectures of the candidate
image **by digest**. It then promotes that same manifest, retaining build provenance and SBOM attestations.
The combined candidate stays in a runner-local registry until both platform scans pass.
Weekly scans recheck the current `latest` image. Recheck pinned older releases before recommending
them for continued use.

## Authenticated runtime testing

In an API checkout with the UI checkout next to it:

```sh
python3 scripts/security/runtime.py --ui-dir ../mailcowui-ng
```

From a UI checkout, run `python3 ../mailcow-rest-v2/scripts/security/runtime.py --ui-dir .`.
The `Runtime security` Actions workflow provides the same test weekly and on manual dispatch, without
production credentials. It tests this repository's checkout against the companion repository's main
branch. Source revisions are recorded by GitHub; release review should repeat against the exact pair.

The runner creates a temporary API snapshot, a unique Compose project, random credentials and sample
data. After building and seeding, the scanner and target use an **internal Docker network without
external egress**. It cannot accept a production URL. A `finally` block removes its containers,
volumes, worktree and network; existing development stacks are not reused.

Runtime coverage includes real HTTP sessions for administrator, domain administrator and mailbox user;
foreign mailbox reads/writes, foreign domain/list isolation, read-only and revoked API keys; passive
checks of frontend HTML/assets; and authenticated ZAP active scans of selected OpenAPI GET endpoints.
Authentication is checked before and after each role's scan. High-risk ZAP alerts, failed assertions,
missing endpoints and scanner errors fail the run. Medium/low alerts remain visible for review.

Active scans have five-minute role budgets and one-minute rule budgets. They do not exhaustively test
all endpoints or mutating operations, and the passive spider does not replace browser-based SPA tests.
Existing PHPUnit tests cover mutation authorization, CSRF, reset-token replay, MFA/passkeys, SSO,
impersonation and log redaction. Reports omit cookies, keys, payload evidence and HTTP bodies.

## Exceptions and credentials

`.gitleaksignore` contains exact reviewed historical fingerprints for synthetic test keys, public
certificates, schema placeholders and source hashes. Entire test directories are **not** excluded.
A different secret in the same file still fails. Never silence a real secret: revoke it and review
its exposure before considering history cleanup.

Trivy exceptions, if necessary, belong in `security/trivy-ignore.yaml`, with exact identifiers,
affected paths/packages, a reason and an expiration. No global severity suppression or ignored
scanner error is permitted. Review and fix findings rather than repeatedly refreshing a baseline.
The current npm policy retains high-severity development advisories as visible warnings; optional
Lighthouse tooling has unresolved upstream advisories and must not process untrusted external sites.

## Codex costs and GitHub administration

CI runs no Codex Security scan and makes no model API call: the paid pull-request scan was removed.
The checks above use local tools and have no model API charge; CI compute/storage still consume
resources. Full Codex scans run only locally through ChatGPT sign-in, before a release.

A repository administrator should verify these settings in each public repository:

1. Enable secret scanning, push protection and private vulnerability reporting under Security settings.
2. Require the CI security and CodeQL checks in the main-branch ruleset, restrict bypasses and require review.
3. Protect release tags; keep Actions token permissions read-only by default and use pinned actions.
4. Review Dependabot updates for application dependencies, base images and Actions. Scanner binary/rule
   pins in `security/tools.json` need deliberate checksum-reviewed updates.

Workflow files cannot enable these repository settings. They require authenticated GitHub administrator
access. The release gate requires completed local subscription scans of the exact API and UI
revisions, review of findings and coverage, passing tests and verified images. See `AGENTS.md`.

## Build cache and image promotion

Production images are built and checked on native `ubuntu-24.04` (AMD64) and
`ubuntu-24.04-arm` (ARM64) runners. Each platform has its own BuildKit GHA cache,
exported with `mode=max` so intermediate dependency and compilation layers survive.
The scopes are stable across commits; BuildKit hashes each layer's actual inputs
rather than discarding the whole cache whenever the Dockerfile or a lockfile changes.

- `api-production-linux-amd64` and `api-production-linux-arm64`: production builds.
- `api-dev-linux-amd64`: the development image, built once and passed as a Docker
  archive to formatting/static analysis and all schema-test jobs. Development and
  production builds can import their common PHP layers from each other's platform cache.

PHP compilation, PECL extensions, and the Python runtime have separate layers. A Python
security-floor update does not recompile PHP extensions. Composer installs depend on
`composer.json` and `composer.lock`; production builds do not install the dev toolchain.
Only runtime source files are copied into the application image. OpenAPI/Swagger assets
run on the build host's architecture, and their tools are cached before contract inputs.

Native jobs test images locally with read-only permissions. Trusted builds retain the exact
OCI archives, including provenance and SBOM attestations, as short-lived Actions artifacts.
Once the application and security checks pass, the publisher assembles those archives in
a registry bound to the runner's loopback interface. It scans both architectures by digest,
then copies the same index and attestations to GHCR. Each platform builds once.
ARM64 uses the separately checksum-pinned Trivy binary; severity policy and
complete reports/SBOMs are unchanged.

Only `main` publishes. A release tag runs no test and builds nothing: the release workflow
takes the index that `main` published for the tagged commit, checks that both architectures
carry that commit's revision label, scans the index again and gives it the version tag with its
digest and attestations preserved. The released image is therefore the tested one, bit for bit.
A tag on a commit that is not on `main`, or that `main` has not published, fails. A version
tag that exists is never moved. The release job is the only writer besides the publisher.

The first run after changing cache scopes is cold. Later runs reuse unchanged layers.
npm/Composer cache mounts also help on a reused local builder; their mutable download
contents are not themselves exported by the GHA layer cache. To inspect actual cache hits,
use `docker build --progress=plain` and look for `CACHED` on the expensive steps.

## Alias-domain sender cleanup and template rendering

A delegated alias-domain creation is refused if its conversion of external sender addresses
would affect a mailbox outside the caller's current domains. Cleanup inside those domains also
requires `extendSenderAcl`; full administrators retain the existing global cleanup behavior.
The transaction checks ownership before creating the alias domain and scopes the deletion itself.

The quarantine template helper applies a 128 MiB OS address-space limit before reading input,
compiling Jinja, rendering HTML/text, or serializing JSON. The existing wall-clock and output
limits remain in force. A large expansion returns the existing render validation failure.

## DKIM key names and SOGo aliases across domains

Two weaknesses that mailcow fixed in 2026-12 existed in the same form here, up to version 1.1.1.

**DKIM key names.** mailcow stores a private key under `<selector>.<name>`, and a selector may
contain dots. The selector `dkim.sub` of `example.org` and the selector `dkim` of
`sub.example.org` name the same field, so a key generated, imported or copied for one of them
replaced the private key of the other, also when another domain administrator owned it. The key
store script now refuses a write to a field that exists and is not the name's own (`taken`); the
API answers `409` and the other key stays. The key of a new domain follows the same rule and its
creation step reports the failure.

**SOGo aliases.** The rebuild of `_sogo_static_view` matched aliases to mailboxes with the mailbox
name as a regular expression. A local part may contain `| * + ? ^ $ { }`, so a mailbox such as
`x|y@example.org` was given every alias whose destination begins with `x`, also aliases of other
domains, as addresses of its own in SOGo. The statement now uses `FIND_IN_SET`, as upstream does.
The other `REGEXP` conditions of the API quote the address first.

## Plain and plain MD5 password forms

A stored password may have one of Dovecot's legacy forms, among them the plain forms (`{PLAIN}`,
`{CLEAR}`, `{CLEARTEXT}`, `{PLAIN-TRUNC}`) and `{PLAIN-MD5}`. Up to version 1.1.1 the API compared
those with `==`. PHP compares two strings that both look like numbers as numbers, so a stored
`0123` accepted `123`, a stored `1e3` accepted `1000`, and a stored MD5 of the form `0e<digits>`
accepted every password whose MD5 has that form. The sign-in and the confirmation of the current
password use this check. The API now compares the bytes (`hash_equals`).

Only accounts whose stored value has one of these forms were affected. Such a value is imported,
written by hand, or sent already in that form: when an administrator or a domain administrator
sets the password of a mailbox or of an account, a value that starts with a scheme prefix
(`MailboxCapabilities.preHashedPasswordSchemes`) is stored as given. A password sent as plain
text is stored as a salted or bcrypt hash. A second factor, where active, still stood in the way.

## Address lookups over plain HTTP

Two functions ask mailcow's services for the server's public addresses over plain HTTP, as mailcow
asks them: the DNS check (`http://ip4.mailcow.email`, `http://ip6.mailcow.email`, or the URLs set
with `RESTV2_IP_ECHO_URL_IPV4` and `RESTV2_IP_ECHO_URL_IPV6`) and the host's public addresses in
System & Containers (`http://ipv4.mailcow.email`, `http://ipv6.mailcow.email`, or
`RESTV2_IP_CHECK_IPV4_URL` and `RESTV2_IP_CHECK_IPV6_URL`). Up to version 1.1.1 these requests
followed redirects. Whoever answered in place of such a service, on the network path or at a
configured URL, could therefore send the API's request to an address of their choice, including a
service that only the mailcow network reaches, and have an address-shaped answer taken as the
server's address. The requests no longer follow redirects, as legacy's do not; only the body of
the first answer is read, and only when it is one IP address of the asked family. The country
lookup for sign-in records (`RESTV2_COUNTRY_LOOKUP_URL`, HTTPS) follows none either. Set
`RESTV2_PUBLIC_IPV4` and `RESTV2_PUBLIC_IPV6` to avoid the DNS check's request altogether.

## Internal service trust boundary

The Docker API client requires HTTPS and rejects HTTP redirects.

**Stock dockerapi.** On the internal service names `dockerapi` and `dockerapi-mailcow` at port
443 the client does not verify the certificate, for any operation, including the Rspamd UI
password. This is how mailcow's own containers use the service: the classic interface sets
`CURLOPT_SSL_VERIFYPEER` to 0, and the watchdog, ACME, Dovecot and PHP-FPM containers call it
with `curl --insecure`. dockerapi makes a new self-signed certificate at every start and asks
its callers for no credentials, so any container on the mailcow network can already restart
containers or set the Rspamd password by calling it directly. The private network is the trust
boundary; a verified certificate would not add one.

Between 29 November 2026 and version 1.1.1 a configured `RESTV2_DOCKERAPI_CA_FILE` was applied
to the stock names too, and the installer pinned a copy of the certificate. The copy was out
of date after every start of `dockerapi-mailcow` (a mailcow update, a reboot, a restart), and
every container operation then failed with `503 temporary-failure` until someone refreshed
it. The maintainer decided on 18 December 2026 to drop that pin: it protected one client of an
unauthenticated service and cost the availability of container status and control. On the
stock names the setting is now ignored, readable or not.

**Custom endpoints.** For any other `RESTV2_DOCKERAPI_URL` the client verifies the peer against
the system trust store. To use a private CA, mount its public PEM file read-only into the API
container and set `RESTV2_DOCKERAPI_CA_FILE` to that path. An unreadable or invalid CA fails
closed.

The supported Compose integration joins the existing mailcow network. MariaDB, Redis, Postfix
and the Docker API are trusted mailcow services; network isolation is part of that deployment's
security boundary. Reset messages use mailcow's internal Postfix on port 25 with the upstream
opportunistic STARTTLS policy, without certificate verification. The SMTP destination comes only
from operator environment configuration, never from an API request or account preference.

This setup does not protect tokens or mail contents from a compromised host or an attacker able
to impersonate services inside that trusted network. Do not attach untrusted workloads or route
these connections across an untrusted network. Setting a remote `RESTV2_SMTP_HOST` does not add
TLS authentication; it must remain within an independently protected trusted network. Extending
the trust boundary requires a separately reviewed transport/network configuration.

## Session replacement and image-job permissions

Browser `/me` identities carry a non-authenticating `sessionId` registry reference. It changes
on each sign-in, including two sign-ins as the same account within one second, while cookie
renewal and lifted restrictions preserve it. The UI includes it in cache and pending-write
ownership, so another tab's replacement session clears earlier private state and cannot replay
an earlier session's write. API-key identities omit this browser-session reference.

The publisher alone receives `packages: write` on trusted main or release-tag events.
Image builds on all events use the same native matrix and per-platform caches.

### Quarantine text and SMTP credential boundaries

A quarantine preview without `quarantineAttachments` uses the same MIME attachment
classification as downloads and excludes attachment parts and their descendants from text.
The raw MIME fallback requires attachment permission; a bodyless or malformed message returns
empty preview text without it. Authorized attachment and whole-message downloads are unchanged.

Stored relayhost and transport passwords stay bound to their destination host, effective port,
MX-lookup mode and username. Changing any of these requires password re-entry or explicit
removal, checked under the existing transaction and routing locks. Transports may still inherit
credentials already bound to the target next hop; they cannot carry those credentials onward
to a new endpoint without supplying or removing them. Same-endpoint formatting changes and
ordinary edits retain the stored bytes.


## App-password versions and changing domain ownership

App-password reads select a non-secret digest of the stored password hash. PHP keys that digest
with HMAC before constructing the version tag. The application encryption key never appears in
SQL text or bindings, and neither the stored hash nor its unkeyed digest is returned to clients.

Alias, alias-domain and BCC mutations recheck scope after locking the current object. Current
locking reads retain the active domain assignment and any alias-domain mapping until commit,
so a transfer or revoked assignment between bulk resolution and a later item cannot authorize
that item's write. Single-object writes use the same checks; alias-copy source snapshots are
also resolved under these locks.

## Sync-source OAuth settings and who is trusted with them

Since mailcow 2026-11 a sync source can authenticate with OAuth, and whoever may manage sources
for a scope sets all of its OAuth settings: the client ID and secret, the authorization, token
and user-info endpoints. An administrator does so for every scope, a domain administrator with
the `syncjobs` permission for the domains assigned to them, as in mailcow.

A mailbox user who connects a remote account through a source therefore trusts the party that
set that source up with that remote account, to the extent of the scopes the source requests.
The API sends the authorization code with the client secret to the source's token endpoint, and,
when the token answer names no e-mail address, the fresh access token to the source's user-info
endpoint. Both are whatever the source's manager entered. Requiring the user-info host to match
the token host would not change this: the same manager chooses the token endpoint, and real
providers serve the two from different hosts (Microsoft's `login.microsoftonline.com` and
`graph.microsoft.com`).

What the API does enforce: endpoints of non-administrators must be HTTPS and resolve to public
addresses, the resolved address is pinned, TLS is verified, redirects and proxies are refused;
the connection is started by the mailbox user in their own session, bound to it and to the
source's version, single-use and short-lived with PKCE; tokens are stored per source, mailbox
and remote user, never returned and never audited; changing a source's connection settings
removes the tokens obtained through it.

Grant `syncjobs` to domain administrators only where their domain's users may trust them with
the accounts they connect, as with the mailboxes themselves, which a domain administrator can
read by other means. To keep OAuth sources in the hands of administrators only, make the shared
source global or assigned by an administrator and withhold `syncjobs` from the delegated
administrators.

## Sync-job network capability

The `syncjobs` permission delegates connections from mailcow's imapsync runner to a caller's
chosen IMAP host and TCP port, including private IMAP servers used for migrations. Mailbox
users cannot grant this permission to themselves (the upstream default is disabled for mailbox
users); administrators control it. Domain administrators have it by upstream default, so review
that grant when delegating domains to untrusted tenants.

Host validation follows upstream syntax and does not impose a public-address-only policy.
Only grant sync-job access to accounts trusted with the runner's reachable IMAP destinations.
Operators needing destination restrictions must enforce egress/allowlists on the actual runner
network, covering resolved addresses at connection time, including loopback and private service
access where applicable. An API-only DNS lookup would not enforce this boundary against DNS
changes or jobs created through the legacy UI. The runner is upstream mailcow code outside this
repository; these checks do not establish its deployed egress policy. Custom parameters remain
validated against the allowed options, and changing a stored credential's endpoint requires
password re-entry.

## Passkey enrollment

A user can add a passkey within five minutes of signing in. The API checks the
original server-side sign-in time both when issuing options and when saving a
credential, including during required second-factor setup. Ordinary session use
and renewal do not extend this window. After it expires, sign out and sign in
again to add a passkey.
