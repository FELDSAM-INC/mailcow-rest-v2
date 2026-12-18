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
