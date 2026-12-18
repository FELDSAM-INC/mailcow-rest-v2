# mailcow 2026-12 adaptation

Maintainer scope (decided 18 December 2026): one release supports both mailcow 2026-11 (schema
`02112026_1600`) and 2026-12 / 2026-12a (schema `16122026_1435`). Existing features run on both;
what 2026-12 added needs 2026-12. Compatibility, the security fixes and the new features ship
together. The maintainer tries `latest` on the staging mailcow before the release is tagged. No
release is published merely by completing this implementation.

Upstream: tag `2026-12a`, commit `2dbcac6c` (2026-12 is `0c41e853`; 2026-12a adds php-fpm 8.5.14
and documentation, same schema). The real upstream initializer generated the SQL fixture.

Sources:

- https://github.com/mailcow/mailcow-dockerized/compare/2026-11b...2026-12a
- Tagged implementation in `data/web/inc/lib/mailcow/ServiceSettings`, `data/Dockerfiles/pm`,
  `data/Dockerfiles/acme`, `data/web/inc/ajax/dns_diagnostics.php` and
  `data/Dockerfiles/dockerapi/modules/DockerApi.py`.

## Rules for this feature

- A feature of 2026-12 is offered when the installation can serve it, not when the schema string
  matches: the table `service_settings` exists, Redis `PM_SERVICES` lists the service, and
  dockerapi answers the `pm` task. On 2026-11 the operations answer with the capability refusal
  the other gated features use, and the interface hides the entry.
- Legacy parity is the default for everything not listed here.
- Stock dockerapi is reached without verifying its certificate (maintainer decision of
  18 December 2026, `docs/security-checks.md`). Nothing here changes that.
- The process manager's `call` task is not exposed. `status`, `reload` and `run` are.
- Secrets of a service are write-only: never returned, never logged; the audit event names the
  settings that changed and not their values.

## Implementation checklist

- [x] Schema: `SchemaVersion::hasNovember2026Features()` compares release times, both schemas are
  supported, readiness names a schema newer than supported; fixture `2026-12a.sql`; CI runs the
  suite on both schemas.
- [x] Security fixes that 2026-12 made upstream: a DKIM key name of another domain is refused
  (409), SOGo alias membership is matched as text (`FIND_IN_SET`).
- [x] Stock dockerapi is reached without certificate verification, so container operations
  survive mailcow updates.
- [x] Webmail hand-off assumptions hold for 2026-12 and 2026-12a (the auth branch changed form).
- [x] DNS diagnostics as rewritten upstream: groups (server, mail delivery, client setup), the
  states and their counts, the active TLSA record with its key type, the other ACME key as a
  record for switching (Redis `ACME_TLSA`), TLSA optional while no record is published and
  "DANE fails" once records exist without the active one, DKIM compared on `p=` only, SPF valid
  for an IPv4-only server. Also from upstream's rules: TLS reporting is no longer optional, and
  the zone file carries the server-wide records inside the name.
- [ ] Service settings (admin only): the settings a service publishes (`PM_SERVICES`), their
  values and sources (`service_settings` over `mailcow.conf`), validation of the nine types with
  parity tests against upstream's `Types.php`, save, reset to `mailcow.conf`, status of the
  service and its jobs, "run now". ACME is the only service today.
- [ ] ACME reference data: certificate authorities (`AcmeProviders/*.json`) and the DNS API list
  (`dns-apis.json` through the published service information).
- [x] Apple profile: `CalDAVPort` as an integer.
- [x] Language `ar-sa` in the list of interface languages.
- [x] nginx: HSTS `max-age=31536000` in the copied site configuration.
- [ ] Contract, feature registry, problem types, audit events, `docs/mailcow-2026-12.md`,
  legacy inventory, roadmap allocation.
- [ ] Interface (repository `mailcowui-ng`, `specs/015-mailcow-2026-12/tasks.md` there): the DNS
  check, Services → ACME, the domain search in the domain administrator form, `ar-sa`.

Release publication additionally requires fresh sequential full Codex Security scans of both
final application commits, following the root AGENTS.md rule.

## Validation (not a release handoff)

Filled in as the items land.

DNS check and the three small parity items (18 December 2026). The contract change is additive:
`group`, `state` and `tlsa` of a check, `stateSummary` of a result and the check
`tlsa-standby:25-<key type>`; no existing enumeration got a value, because the compatibility check
refuses new values in response enumerations. The check against `v1.1.1` reports no breaking change
(four required response properties added), and the contract lint passes. The rules were taken from
`data/web/inc/ajax/dns_diagnostics.php` at tag `2026-12a` and are listed with their deviations in
`docs/mailcow-2026-12.md`. Tests were written first: one case per cell of the state table for
every record type, the TLSA cases by what the host publishes, unusable `ACME_TLSA` content, an
unreadable certificate, a failed lookup, an unavailable Redis, the domain administrator's view
(the hash is not read and nothing of it is returned), and the zone file with both TLSA records,
which `named-checkzone` accepts. The DNS diagnostics, own-account, public configuration,
preferences, configuration, architecture and contract consistency tests pass on both schema
fixtures (784 tests each on `2026-12a` and `2026-11`), with every response validated against the
contract. Pint and PHPStan pass, and `nginx -t` accepts the site snippet. The Apple profile
fixtures are upstream's own output at `2026-12a`; against `2026-09a` one line differs. The whole
suite was not run locally: CI runs it.
