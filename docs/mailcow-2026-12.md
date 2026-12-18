# mailcow 2026-12 support

This implementation targets upstream tag `2026-12a`, commit
`2dbcac6c142f57ee4f2e1ebb7f8fade0b1900be4`, and database schema `16122026_1435` (`2026-12` and
`2026-12a` share it). The same release also runs on mailcow 2026-11 (schema `02112026_1600`), see
[the November notes](mailcow-2026-11.md). Each section below says what needs 2026-12 and what
applies on both.

## DNS check

mailcow 2026-12 rewrote its DNS check (`data/web/inc/ajax/dns_diagnostics.php`). The API has its own
implementation of the check (feature 010), so the new rules are rules of
`GET /dns-diagnostics/{diagnosticsName}` and apply on every supported mailcow release. Only the
standby TLSA record needs mailcow 2026-12, because only its ACME client publishes the keys.

### What a result carries

| Member | Values | Meaning |
| --- | --- | --- |
| `checks[].group` | `server`, `mailDelivery`, `clientSetup` | mailcow's three groups. `checks` comes in this order, and inside a group in the order of the classic page. |
| `checks[].state` | `ok`, `missing`, `different`, `optional`, `notVerified` | mailcow's four states (OK, Missing, Different, Optional) and `notVerified` for a check the API could not make. |
| `checks[].tlsa` | `null`, or `role`, `keyType`, `daneFails` | Set on TLSA checks. |
| `stateSummary` | a count per state | mailcow's count summary. The counts add up to the number of checks. |

Groups follow the record: A, AAAA, PTR and TLSA are `server`; SRV records and the autodiscover and
autoconfig aliases are `clientSetup`; everything else (MX, the MTA-STS host, every TXT record) is
`mailDelivery`. Domain administrators get no `server` group, as before.

The state follows from `status` and `optional`:

| `status` | `optional` | `state` |
| --- | --- | --- |
| `match`, `informational` | any | `ok` |
| `mismatch` | any | `different` |
| `missing` | `false` | `missing` |
| `missing` | `true` | `optional` |
| `lookupFailed`, `expectedUnknown` | any | `notVerified` |

Only SPF and DMARC are optional by nature. A TLS reporting record (`_smtp._tls`, checked while the
MTA-STS policy is active) that is not published is `missing`: mailcow 2026-12 counts it so. Before
this release the API reported it as optional.

### TLSA

A host may publish several TLSA records, so a TLSA check asks whether its own record is among them:
`match` when it is, `missing` when it is not. TLSA checks no longer report `mismatch`; `found` lists
every TLSA record the host publishes.

- `tlsa:25` is the **active** record: the one of the key the server presents on port 25 now.
  - The host publishes no TLSA record: `missing` and `optional` (state `optional`). DANE is not in
    use.
  - The record is among the published ones: `match`.
  - The host publishes TLSA records without it: `missing`, not optional, and `tlsa.daneFails` is
    `true`. Senders that validate DANE do not deliver.
- `tlsa-standby:25-<key type>` is a **standby** record: the one of another key of mailcow's ACME
  client, for switching the key type. It is always optional: `match` when published, otherwise
  `missing` (state `optional`). Published next to the active record, it keeps DANE valid when the
  key type changes.
- `tlsa.keyType` is the ACME client's name of the key (`rsa`, `ecdsa`). On the active record it is
  `null` when the presented key is none of the ACME client's keys.

The ACME client of mailcow 2026-12 writes the records of both keys of the server certificate to the
Redis hash `ACME_TLSA` (field `rsa` and `ecdsa`, value `3 1 1 <SHA-256 hex>`) and deletes the hash
when it does not manage the certificate. The API reads the hash on every run of an administrator.
Without it (mailcow 2026-11, `SKIP_LETS_ENCRYPT`, a certificate of another issuer, or a Redis that
does not answer) there is no standby record and no key type. A field that is not a key type, or a
value that is not exactly `3 1 1` and 64 hex digits, is ignored and never returned. A domain
administrator's run does not read the hash.

### Zone file

`zoneFile` now follows the order of the checks and, like mailcow's own zone file, carries every
checked record inside the name. For an administrator whose host name lies inside the name, these
are also the host name's A and AAAA records and both TLSA records. Before this release the API left
the server-wide records out. Records outside the name, such as the reverse names, stay out, and so
does a check whose expected value is unknown.

### Unchanged rules that 2026-12 also adopted

- DKIM is compared on its `p=` tag alone; other tags and their order are free.
- SPF of a server without a public IPv6 address needs to authorise the IPv4 address only.

### Differences from the classic page

- **A check that could not be made** (`lookupFailed`, `expectedUnknown`) is `notVerified`. The
  classic page shows such a record as Missing or Optional.
- **An unreadable certificate** on port 25: the active TLSA check is `expectedUnknown` with the
  cause, lists what the host publishes, and claims no DANE failure. The classic page compares the
  published records with its error text and reports "DANE fails" whenever any are published. Every
  ACME key is then a standby record, as on the classic page.
- **Several standby records** (the presented key is none of the ACME keys) come sorted by key type.
  The classic page lists them as Redis returns the hash, which is no stable order.
- **`found`** always lists every value found. The classic page hides the "In DNS" lines of a record
  that is OK and has an exact value, and of standby records, and shows the published TLSA records
  under the active record only when DANE fails. A client that wants the same page hides them by
  these rules.
- **DKIM**: a record without the `v=DKIM1` tag is still compared (the tag is optional in RFC 6376);
  the classic page ignores such a record and reports Missing. Records at the selector's name that
  carry another key are `different` here even when they are not DKIM records at all.
- **SPF** is evaluated as RFC 7208 prescribes (feature 010), not with mailcow's own list of allowed
  hosts, and more than one SPF record is `different`.
- The hints of the classic page (the active record's "With DANE, this record must be set", the
  standby record's "For switching the key type", "DANE fails") are not sent as messages: a client
  shows them from `tlsa.role` and `tlsa.daneFails`.

### Compatibility

Everything is added as new members; no existing enumeration got a new value. A client written
against 1.1.1 ignores the new members. It shows a standby record as a generic TLSA record that is
optional, the active record without published TLSA records as optional instead of missing, and a
missing TLS reporting record as missing instead of optional.

## Smaller changes

- **Apple connection profile**: `CalDAVPort` is written as `<integer>`, as mailcow 2026-12 does
  (`data/web/mobileconfig.php`). It was a `<real>`. On every supported mailcow release.
- **Arabic**: `ar-sa` (`العربية (Arabic)`) is in the list of interface languages, in first place as
  in `data/web/inc/vars.inc.php`. The list of `GET /public-config` comes from the operator's own
  `vars.inc.php` and `vars.local.inc.php` where mailcow's `data/web/inc` is mounted, so mailcow
  2026-11 installations keep their list; the built-in default is 2026-12a's. mailcow ships no
  Arabic text for the released-message wrapper of the quarantine, which stays English as in
  mailcow.
- **nginx**: `deploy/nginx/site.restv2.custom` repeats `Strict-Transport-Security` in the location
  of the quarantine notification links with `max-age=31536000`, the value of mailcow 2026-12's
  site template (it was 15768000). Copy the file again when updating.

## Service settings and ACME

mailcow 2026-12 lets a service container take settings from the interface instead of
`mailcow.conf`. The container's process manager (`mailcow-pm`) publishes which settings it takes
and of which type, reads their values from the table `service_settings`, and reports its status.
Today only the ACME service does this. The classic page is System › Configuration › Services ›
ACME.

| Feature | API | UI |
| --- | --- | --- |
| Services that publish settings | `GET /settings/services` | Services menu |
| Settings of a service | `GET`, `PATCH /settings/services/{service}` | Services › ACME form |
| Status, jobs and certificates | `GET /settings/services/{service}/status` | Certificate table, job line |
| "Check now" | `POST /settings/services/{service}/job-runs` | Check now |
| Certificate authorities | `GET /acme-certificate-authorities` | CA selection |

Administrators only. An administrator's read-only key may read and may neither change settings
nor start jobs. The contract served at `/api/v2/docs` documents the bodies and the rules.

**When it is offered.** `GET /capabilities/settings` reports `serviceSettings`, and so does
`features` of the identity (`GET /me`), from which the interface builds its navigation: `true` when the
installation has the table `service_settings`. Without it (mailcow 2026-11) every operation above
answers `409` (`about:blank`, "Service settings require mailcow 2026-12."), as the operations that
need mailcow 2026-11 do on older installations. A service that published nothing is `404`. A
process manager that does not answer is a state and not a refusal: reads return
`reachable: false` with what is stored, a change is stored and reports `meta.reloaded: false`, and
only "Check now" is refused (`409 service-container-unreachable`). The classic interface behaves
the same way.

**Settings.** The read describes each setting by one of mailcow's nine types (`bool`, `hosts`,
`url`, `email`, `text`, `choice`, `secret`, `pem`, `credentials`) with its value, its source
(`interface`, `mailcowConf`, `global`) and whether the running service uses it. A `choice` carries
its choices in the order the classic page presents them; `credentials` carries the fields of every
selectable entry (for ACME: the DNS APIs of acme.sh and their variables). A form can be built from
the read alone.

A change sends `values`: setting names to typed values, or `null` to return a setting to
`mailcow.conf`. Values are checked exactly as upstream's `Types.php` checks them and stored in
the form `mailcow.conf` uses. Parity is tested against upstream's own answers for a table of
inputs (`tests/fixtures/legacy/service-setting-types/`, regenerated per upstream tag with
`scripts/legacy/generate-service-setting-type-goldens.sh`). The same table records whether
mailcow-pm's own check (`Types.py`) takes each accepted value: it is the laxer side, so what the
API stores is what the container uses.

Where the API differs from the classic interface on purpose:

- One request changes and resets settings together, and names every invalid entry. The classic
  interface has two calls and stops at the first invalid entry. Nothing is stored unless
  everything is valid, as before.
- Values are typed: a boolean, a list of host names, named values for access data. Each named
  value is checked on its own, so a line break in a value can never add a second name.
- The version tag (`ETag`, `If-Match`) protects against the classic interface changing the same
  rows in between.
- A name sent twice in access data is refused; the classic interface keeps both lines.
- Access data cannot be sent in a request that resets the setting that selects its fields.
- An unreachable Redis answers `503` instead of "unknown service".

**Secrets.** Values of `secret` and `credentials` settings are write-only. They are stored in
`service_settings` as mailcow stores them and appear nowhere else: not in a response, a problem,
the audit log or the service log. A read says whether one is set and, for access data, which names
are stored. The audit event `serviceSettingsUpdate` names the settings that changed and those that
were reset, never a value.

**Process manager.** The API asks the process manager for `status`, `reload` and `run`, through
mailcow's container service. Its `call` task, which runs commands a service defines, is not
exposed and cannot be sent. Which container is asked follows from the published service name
(`<service>-mailcow`), never from the request. Status reads and the reload wait 30 seconds at
most; "Check now" waits for `DOCKER_TIMEOUT`.

**Certificate authorities.** The list comes from mailcow's
`data/web/inc/lib/mailcow/ServiceSettings/AcmeProviders/*.json` under the existing read-only mount
of `data/web/inc` (`RESTV2_MAILCOW_INC_DIR`); no new mount is needed. A file mailcow itself would
leave out is left out, at most 100 files of 16 KiB are read, and without the mount the list holds
Let's Encrypt.

**Checked against a mailcow 2026-12a installation.** The value of `PM_SERVICES` for `acme` and
the answer of `mailcow-pm status` were read on the staging server (acme 2.00, dockerapi 2.17). The
published description is identical to the one the tests build from upstream's files. The API's
own code reads both answers, and what it makes of them is valid against the contract. The tests
use that status answer, anonymised (`tests/fixtures/service-settings/recorded/pm-status-acme.json`).

Still to check there before a release, because no sample covers it: a save, a reset and "Check
now" through dockerapi end to end (the answers of `reload` and `run`, and `source: service` in
the status afterwards); how long a status read takes, also with certificates per mail domain;
CA certificates and DNS access data in the status; and what dockerapi 2.16 answers for the
process manager on a 2026-11 installation.
