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
  matches. For service settings that means three things of different weight:
  - The table `service_settings` exists. This is the only refusal: without it (2026-11) every
    operation answers with the capability refusal the other gated features use (`409`,
    `about:blank`), `GET /capabilities/settings` reports `serviceSettings: false`, and the
    interface hides the entry.
  - Redis `PM_SERVICES` lists the service. A service that is not listed does not exist: `404`,
    and it is absent from the list of services.
  - The process manager answers through dockerapi. One that does not answer is a state, not a
    refusal: reads return `reachable: false` with what is stored, a change is stored and reports
    `meta.reloaded: false`, and only the job run is refused (`409
    service-container-unreachable`). The classic interface behaves the same way.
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
- [x] Service settings (admin only): the settings a service publishes (`PM_SERVICES`), their
  values and sources (`service_settings` over `mailcow.conf`), validation of the nine types with
  parity tests against upstream's `Types.php`, save, reset to `mailcow.conf`, status of the
  service and its jobs, "run now". ACME is the only service today.
  - Six operations: `listSettingsServices`, `getServiceSettings`, `updateServiceSettings`,
    `getServiceStatus`, `runServiceJobs`, `listAcmeCertificateAuthorities`; problem type
    `service-container-unreachable`; audit events `serviceSettingsUpdate` and `serviceJobRun`.
  - One `PATCH` changes and resets (`null`) together; every invalid entry is named.
  - The process manager is asked for `status`, `reload` and `run` only, built from constants;
    the container follows from the published service name.
  - Secrets and access data are write-only; the version tag is an HMAC.
- [x] ACME reference data: certificate authorities (`AcmeProviders/*.json`) and the DNS API list
  (`dns-apis.json` through the published service information). The DNS API list has no operation
  of its own: the settings read carries it as the `choices` of `ACME_DNS_PROVIDER`, in the order
  of the classic page, and the `fieldSets` of `ACME_DNS_CREDENTIALS`.
- [x] Apple profile: `CalDAVPort` as an integer.
- [x] Language `ar-sa` in the list of interface languages.
- [x] nginx: HSTS `max-age=31536000` in the copied site configuration.
- [x] Contract, feature registry, problem types, audit events, `docs/mailcow-2026-12.md`,
  legacy inventory, roadmap allocation.
- [x] Interface (repository `mailcowui-ng`, `specs/015-mailcow-2026-12/tasks.md` there): the DNS
  check, Services → ACME, the domain search in the domain administrator form, `ar-sa`.
- [x] The identity says whether service settings are offered (`features.serviceSettings`), so
  that the interface's navigation needs no request of its own.

Release publication additionally requires fresh sequential full Codex Security scans of both
final application commits, following the root AGENTS.md rule.

## Validation (not a release handoff)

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

Service settings and the ACME reference data (18 December 2026, branch `wt/015-services`):

- Upstream's `Types.php` and mailcow-pm's `Types.py` of tag `2026-12a` were run in the tag's own
  images (`ghcr.io/mailcow/phpfpm:8.5.14-1`, `ghcr.io/mailcow/acme:2.00`) over 297 inputs; the
  port answers all of them as `Types.php` does. Three accepted values are ones mailcow-pm would
  ignore (a choice listed as a JSON boolean or float, and bytes that are not UTF-8); none can be
  reached with the settings the acme image publishes or through a JSON request.
- The feature's tests, the container service client tests and the contract, registry, audit and
  problem consistency tests pass on both schema fixtures: 1,036 tests on `2026-12a` (13 skipped:
  the refusal tests of the older schema) and on `2026-11` (109 skipped: the tests that need the
  table). Pint and PHPStan pass on the whole project. The contract lints and has no breaking
  change against `v1.1.1`. The whole suite was not run locally; CI runs it.
- Real answers of a mailcow 2026-12a installation (staging: acme 2.00, dockerapi 2.17) were
  compared: the value of `PM_SERVICES` for `acme` is identical to the description the tests build
  from upstream's files (`published` aside), and the API's code reads the real `mailcow-pm status`
  answer into documents that are valid against the contract. The tests use that status answer,
  anonymised (`tests/fixtures/service-settings/recorded/pm-status-acme.json`).

After both parts were joined (18 December 2026):

- The whole suite passed once locally on the `2026-12a` fixture (10,699 tests, 85 skipped), and CI
  runs it on both schemas for every commit on `main`: green on the commit that says in the identity
  whether service settings are offered (`43d97e8`), in 11 minutes, with the parts split by the
  times of that local run.
- The maintainer installed `latest` (API `43d97e8`, interface `4186185c`, installer branch
  `work/next-release` through Ansible) on the staging mailcow 2026-12a (acme 2.00, dockerapi 2.17,
  rspamd 4.3.2, SOGo 5.12.14) and confirmed that it works. Before that, on the first images with
  the December schema, System & Containers without the certificate copy and the webmail hand-off
  were confirmed there. The list handed over for the last check named the DNS check with the
  record for switching, the ACME page with a save, a reset and "Check now", the audit records and
  the phone navigation.
- Not exercised on a real server: a status with certificates per mail domain, CA certificates and
  DNS access data, and dockerapi 2.16's answer to the `pm` task on a 2026-11 installation. Tests
  cover these with recorded and constructed answers.
