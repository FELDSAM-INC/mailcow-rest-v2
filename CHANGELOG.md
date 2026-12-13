# Changelog

The contract version (`info.version` of `api/openapi.yaml`) is the API version. mailcowui-ng pins a
released contract; every release lists its contract changes.

## 0.1.0 — unreleased

Quarantine notification links (2026-12-13): the release and delete links of notification emails
(`/qhandler/release/<secret>`, `/qhandler/delete/<secret>`) keep working without sign-in and now
lead to a confirmation page of the modern interface. Two public operations serve it:
`previewQuarantineLink` (`POST /quarantine-links/preview`, read-only: the message's headers and the
spam filter's verdict) and `confirmQuarantineLink` (`POST /quarantine-links/confirmation`: releases
without learning, or deletes). The link's secret is sent in the JSON body and is never returned,
logged or audited. Both need the browser session's anti-forgery token, refuse API keys, check the
recipient's mailbox and quarantine permission (again under the item lock for a confirmation), and
share a limit of 60 requests a minute per client address. Opening, prefetching or scanning a link
(`GET`, `HEAD`) never changes an item. Confirmations are audited without an actor
(`notificationLink` in `quarantineItemRelease` and `quarantineItemDeletion`). Public confirmation
errors carry no mail server answer and name no dependency. `deploy/nginx/site.restv2.custom` routes
the links to the page and keeps legacy's form post working.

Brand colour correction (2026-10-23): `updateBrandColors` accepts all valid six-digit colours,
including bright yellow, without a contrast rejection. Effective colours retain their exact fill
and select black or white foreground text. Dark mode inherits the light accent when unset. Clients
adapt text-only links separately using the minimum text contrast and theme surfaces from settings
capabilities; the dark surface now matches the UI palette (`#222932`). Response shapes are unchanged.


Contract: the 31 operations of feature 001 (authentication, sessions, API keys, identity and
branding configuration):

- CSRF bootstrap and session state: `getCsrfToken`, `getSession`.
- Password sign-in with second factors (TOTP, WebAuthn, Yubico OTP) and sign-out: `createSession`,
  `deleteSession`, `cancelPendingSignIn`, `createSecondFactorWebAuthnChallenge`,
  `verifySecondFactor`.
- Passkey sign-in and the user's own passkeys: `createPasskeyChallenge`,
  `createSessionWithPasskey`, `listPasskeys`, `registerPasskey`,
  `createPasskeyRegistrationOptions`, `getPasskey`, `updatePasskey`, `deletePasskey`.
- Identity and preferences: `getIdentity`, `getPreferences`, `updatePreferences`.
- API keys: `listApiKeys`, `createApiKey`, `listApiKeyOwnerCandidates`, `getApiKey`,
  `revokeApiKey`.
- Public branding configuration: `getPublicConfig`, `getPublicConfigLogo`.
- Audit log: `listAuditEvents`.
- System: `getLiveness`, `getReadiness`, `getOpenApiDocument`, `getApiDocs`,
  `getProblemTypeDocumentation`.

Contract changes made while implementing feature 001:

- `listAuditEvents` has a repeatable `authMethod` filter and a `requestId` filter (gaps G18 and
  G19); values of shared enumerations that the server does not record match nothing.
- `ValidationRuleCode` documents `format: requestId`.
- `WebAuthnCreationOptions.attestation` is legacy's conveyance: `indirect`, `direct` only with
  `WEBAUTHN_ONLY_TRUSTED_VENDORS=y`, `none` when only the `none` format is accepted.
- `getPublicConfig`'s `Cache-Control` must contain `no-cache` (the server sends
  `no-cache, public`) instead of being exactly `no-cache`.
- The texts of `createSession` and `verifySecondFactor` describe the separate second-factor
  throttling.
- `getApiRoot` (owner request, 2026-10-18): `GET /api/v2/` answers `302` with the relative
  `Location: /api/v2/docs`, so a browser opening the base path lands on the documentation.

Release checks (quickstart Part C: SC-002, SC-003, SC-004, SC-006) ran on 2026-10-18 on the
FeldHost fork (upstream `2026-09a` baseline) with the image of 3a35973:

- SC-003 passes: the legacy UI, `/api/v1`, SOGo, IMAP and SMTP are unchanged; only the four
  `restv2_` tables were added, and `db_schema` is unchanged.
- SC-004 passes for the API's part: each failed sign-in publishes one `F2B_CHANNEL` message in the
  legacy text, ten for ten failures, as in the legacy UI. After the fork's netfilter fix, ten such
  messages made the unmodified netfilter ban the address on the tenth.
- SC-002 passes with a virtual authenticator: registration took 69 ms, and the first passkey
  sign-in completed 262 ms after the password sign-in. The browser stopwatch check is still open.
- SC-006 passes: the key was created and first used for a read within 196 ms.
- Still open: the browser passkey stopwatch. A plain upstream `2026-09a` host was waived by the
  owner (none is available).

Contract: the 16 operations of feature 002 (domains) and the audit target filters:

- Domains: `listDomains`, `createDomain`, `applyDomainBulkAction`, `getDomain`, `updateDomain`,
  `deleteDomain`, `previewDomainDeletion`, `getDomainFooter`, `replaceDomainFooter`,
  `getDomainsCapabilities`, `listDomainTags`.
- Domain templates: `listDomainTemplates`, `createDomainTemplate`, `getDomainTemplate`,
  `updateDomainTemplate`, `deleteDomainTemplate`.
- `listAuditEvents`: `targetType=domain|domainFooter` and `targetId` match domain names in any
  form and letter case; without `targetType`, a domain name matches the domain's and its footer's
  records.

Contract changes made while implementing feature 002:

- `Domain.footer` (`DomainFooterSummary`): whether a footer is set, its sizes and exclusion counts
  (G28); `DomainPatch` accepts it as a read-only member.
- `DomainCapabilities.templateDefaults` (`DomainTemplateDefaults`, administrators only) and
  `default` keywords in `DomainTemplateCreateRequest` (G29).
- `BulkTarget.version` accepts the version tag with or without its quotes (G33).
- `PermissionFlagRequiredProblem` declares `requiredFlags` and `requiredFlagsMatch` once; every
  feature's `*PermissionFlag*Problem` extends it (G34).
- `DomainCreationReport` has no `groupwareDirectoryUpdate`: like legacy, a domain creation does not
  rebuild the groupware directory.
- `defaultMailboxQuota` removed from domains and domain templates (owner decision, 2026-10-18: an
  upstream leftover that mailbox templates replace): from `Domain`, `DomainCreateRequest`,
  `DomainPatch`, `DomainTemplate`, `DomainTemplateCreateRequest`, `DomainTemplatePatch` and
  `DomainTemplateDefaults` (so also `DomainCapabilities.templateDefaults`), and from the `sort`
  values of `listDomains`. `DomainUsage.defaultNewMailboxQuota`, derived from it, is removed too.
  A sent `defaultMailboxQuota` is ignored like any undeclared member. The server keeps mailcow's
  columns valid for the classic interface without exposing or auditing them.

Release checks of feature 002 (quickstart Part C: SC-001, SC-002, SC-003, SC-008): not run yet.

Contract: the 17 operations of feature 003 (mailboxes, mailbox templates and the password policy
read), and 002's `applyDomainTemplateBulkAction`:

- Mailboxes: `listMailboxes`, `createMailbox`, `getMailboxCapabilities`, `listMailboxTags`,
  `applyMailboxBulkAction`, `getMailbox`, `updateMailbox`, `deleteMailbox`,
  `previewMailboxDeletion`, `renameMailbox`.
- Mailbox templates: `listMailboxTemplates`, `createMailboxTemplate`, `getMailboxTemplate`,
  `updateMailboxTemplate`, `deleteMailboxTemplate`, `applyMailboxTemplateBulkAction`.
- Password policy: `getPasswordPolicy` (feature 013 adds the change operation with the same tag).
- `listAuditEvents`: `targetType=mailbox|mailboxTemplate` with `targetId`.

Contract changes made while implementing feature 003:

- `MailboxCapabilities.preHashedPasswordSchemes`, the exact list of hash-scheme prefixes stored as
  given (G31), and `MailboxCapabilities.templateDefaults` (`MailboxTemplateDefaults`), the built-in
  values of new mailboxes and templates (G32).
- `OutcomeUnknownProblem`, shared by every `outcome-unknown` variant, declares `step` (G11);
  `MailboxOutcomeUnknownProblem` extends it.
- Every `503 temporary-failure` now carries `dependency` (`sharedStore` for mailcow's Redis; for
  mailboxes also `mailStore`, `webmail` and `database`), additively.
- `applyMailboxTemplateBulkAction` (`POST /mailbox-templates/bulk-actions`) and
  `applyDomainTemplateBulkAction` (`POST /domain-templates/bulk-actions`) delete up to 100 templates
  at once, as legacy's `delete_selected` does (G39, G40). Legacy's mass deletion of domain templates
  stops after the first template; the API deletes every target.
- Bulk actions resolve and deduplicate every target before applying any, so an object named twice
  in different spellings is deleted and reported once.
- `createMailbox` without a quota takes it from the template chain (named template, Default
  template, unlimited) instead of the domain's default mailbox quota, which the API no longer has
  (owner decision, 2026-10-18); the texts of `MailboxCreateRequest` and `MailboxTemplateDefaults`
  say so.

Release checks of feature 003 (quickstart Part C: SC-001, SC-003, SC-007, SC-008): not run yet.

Contract: the 23 operations of feature 004 (aliases, alias domains, resources and sender settings):

- Aliases: `listAliases`, `createAlias`, `applyAliasBulkAction` (activate, deactivate, show or hide
  in the groupware, delete, copy over alias domains), `getAlias`, `updateAlias`, `deleteAlias`,
  `copyAliasOverAliasDomains`, `getAliasesCapabilities`.
- Alias domains: `listAliasDomains`, `createAliasDomain`, `applyAliasDomainBulkAction`,
  `getAliasDomain`, `updateAliasDomain`, `deleteAliasDomain`.
- Resources: `listResources`, `createResource`, `applyResourceBulkAction`, `getResource`,
  `updateResource`, `deleteResource`.
- Sender settings: `getMailboxSenderSettings`, `updateMailboxSenderSettings`,
  `listSenderPermissionCandidates`.
- Problem types: `domain-alias-limit-reached` (registered with 003), `alias-domain-already-exists`
  and `not-primary-domain-alias`; the shared `address-in-use`, `attribute-not-permitted`,
  `permission-flag-required` and `temporary-failure` are reused.
- Values appended to shared enumerations: `AuditEventType` (`aliasCreation`, `aliasUpdate`,
  `aliasDeletion`, `aliasDomainCreation`, `aliasDomainUpdate`, `aliasDomainDeletion`,
  `resourceCreation`, `resourceUpdate`, `resourceDeletion`, `mailboxSenderSettingsUpdate`),
  `AuditTarget` (`alias`, `aliasDomain`, `resource`, `mailboxSenderSettings`), `KnownProblemType`
  (the two new types) and `ValidationRuleCode` (the formats `aliasAddress`, `emailOrDomain`,
  `senderPermission`, `resourceDescription` and the `notEligible` kinds `resource`,
  `externalDestination`, `relayDomain`, `aliasDomain`, `localDomain`).
- Server setting `RESTV2_ALIAS_DISABLE_EXTERNAL_DOMAINS` (legacy `ALIAS_DISABLE_EXTERNAL_DOMAINS`,
  default `false`).

Contract changes made while implementing feature 004:

- `MailboxSenderPermission.kind` (nullable for stale entries) and
  `MailboxSenderPermissionCandidate.kind` (`MailboxSenderPermissionKind`: `domain`, `aliasDomain`,
  `alias`, `mailbox`, `anyAddress`) (G12).
- Readable forms `Alias.destinationsUnicode`, `AliasCopyOutcome.addressUnicode` and
  `MailboxSenderSettings.externalSenderAddressesUnicode` (G13); `AliasPatch` and
  `MailboxSenderSettingsPatch` accept them as ignored members.
- `MailboxSenderSettingsPatch` names the refusal parameter `kind: localDomain` (G14).

Release checks of feature 004 (quickstart Part C): not run yet.

Contract: the 42 operations of feature 011 (monitoring and operations), administrators only:

- Host and installation: `getHostOverview`, `getMailStorageUsage`, `getPublicAddresses`,
  `getInstallationVersion`, `getUpdateStatus`, `getMonitoringCapabilities`.
- Containers: `listContainers`, `getContainer`, `getContainerResourceUsage`, `startContainer`,
  `stopContainer`, `restartContainer`.
- Logs: `listPostfixLog`, `listDovecotLog`, `listSogoLog`, `listNetfilterLog`,
  `listAutodiscoverLog`, `listWatchdogLog`, `listAcmeLog`, `listCronLog`, `listRateLimitLog`,
  `listLegacyApiRequestLog`, `listLegacyUiActivityLog`, `listLoginLog`.
- Rspamd: `listRspamdHistory`, `getRspamdStatistics`.
- Mail queue: `listMailQueueMessages`, `getMailQueueMessageContent`, `bulkMailQueueMessages`,
  `flushMailQueue`, `purgeMailQueue`.
- Ban service: `getFail2BanSettings`, `updateFail2BanSettings`, `rotateFail2BanBanListId`,
  `getFail2BanRules`, `replaceFail2BanRules`, `resetFail2BanRules`, `listFail2BanActiveBans`,
  `liftFail2BanBan`, `allowlistFail2BanBan`, `denylistFail2BanBan`, `listFail2BanPermanentBans`.
- Shared enumerations: `KnownProblemType` (`container-protected`, `container-not-running`,
  `container-action-failed`, `mail-service-not-running`, `queue-action-failed`,
  `ban-rules-not-restored`, `ip-check-disabled`), 17 `AuditEventType` values, 7 `AuditTarget`
  types, `AuditFailureReason` `serviceFailure` and `rulesNotRestored`, `ValidationRuleCode`
  `missingCaptureGroup`.

Contract changes made while implementing feature 011:

- `LogBefore`: `before` always selects older entries and `order` sorts the selection; with
  `before`, `meta.total` counts the remaining entries (G6, G9).
- `Fail2BanSettingsPatch` declares the parameter ranges as `minimum`/`maximum` (G7).
- The shared `BulkResultResponse` declares the optional `Audit-Recorded: false` header (G8).
- `MonitoringOutcomeUnknownProblem` extends 003's shared `OutcomeUnknownProblem` with the action
  names as `step`; `Fail2BanRulesNotRestored` answers it or `ban-rules-not-restored` (G11).

Release checks of feature 011 (quickstart Part C): not run yet.

Contract: the 9 operations of feature 008 (sync jobs):

- Sync jobs: `listSyncJobs`, `createSyncJob`, `getSyncJob`, `updateSyncJob` (activation and
  deactivation included), `deleteSyncJob`, `getSyncJobLog`, `rescheduleSyncJob`,
  `applySyncJobBulkAction` (activate, deactivate, reschedule, delete) and
  `getSyncJobsCapabilities`.
- Problem type: `sync-job-exists`; the shared `permission-flag-required` (`requiredFlags:
  [syncjobs]`) is reused.
- Values appended to shared enumerations: `AuditEventType` (`syncJobCreation`, `syncJobUpdate`,
  `syncJobReschedule`, `syncJobDeletion`), `AuditTarget` (`syncJob`), `AuditFailureReason`
  (`permissionDenied`, `notFound`), `KnownProblemType` (`sync-job-exists`) and
  `ValidationRuleCode` (`optionNotAllowed`, `optionContainsSpace`, `customParamsNotPermitted`,
  `invalidRegex`, `immutable`, `format: hostName`, the `notEligible` kinds `resource`, `alias` and
  `aliasDomainAddress`).
- `listAuditEvents`: `targetType=syncJob` with `targetId`.
- Server settings `RESTV2_IMAPSYNC_OPTIONS`, `RESTV2_SYNC_JOBS_CUSTOM_PARAMS_ADMIN_ONLY` and
  `RESTV2_SYNC_JOBS_BULK_LIMIT`.

Contract changes made while implementing feature 008:

- `applySyncJobBulkAction`: a `done` item's `version` is the job's new tag quoted, exactly as its
  `ETag` header shows it, like every other bulk action (the first text said unquoted).

Release checks of feature 008 (quickstart Part C): not run yet.

Fixes:

- An empty or blank environment setting now means unset and takes its documented default
  (`App\Support\Config\Env::get`), except `RESTV2_MAILCOW_INC_DIR` (empty: not mounted). The
  deploy example's `NAME=${NAME:-}` lines had turned `RESTV2_BULK_LIMIT` and
  `RESTV2_MAILBOX_CUSTOM_ATTRIBUTE_LIMIT` into 1 (every mailbox bulk action with two targets got
  `422 tooMany`) and `RESTV2_CONTAINER_ROLES` into `""`. `true`/`false` legacy variable settings
  (for example `RESTV2_ALIAS_DISABLE_EXTERNAL_DOMAINS=true`) and `RESTV2_UPDATE_CHECK=false` now
  take effect.
- Template rate limits are stored as legacy's string (`"50"`), and alias comments that were not
  sent as `NULL`, as legacy does; both forms are read.

Contract: the 19 operations of feature 012 (identity providers, single sign-on and OAuth2 clients):

- Identity provider configuration: `getIdentityProviderCapabilities`, `getIdentityProvider`,
  `saveIdentityProvider`, `updateIdentityProvider`, `deleteIdentityProvider`,
  `testIdentityProviderConnection`.
- Single sign-on of mailbox users: `startSingleSignOn`, `cancelSingleSignOn`,
  `completeSingleSignOn`, `reportSingleSignOnProviderError`.
- OAuth2 clients: `getOauth2ClientsCapabilities`, `listOauth2Clients`, `createOauth2Client`,
  `bulkOauth2ClientAction`, `getOauth2Client`, `updateOauth2Client`, `deleteOauth2Client`,
  `regenerateOauth2ClientSecret`, `revokeOauth2ClientTokens`.

Additive changes to feature 001's contract for mailcowui-ng: `createSession` verifies LDAP and
Keycloak (mailpassword flow) passwords and may answer `503 identity-provider-unavailable`;
`AuthMethod` and `Session.authMethod` gain `singleSignOn`, `directoryPassword[AndSecondFactor]` and
`providerPassword[AndSecondFactor]`; `IdentityAuthentication.identityProvider`;
`PublicConfig.externalIdentityProvider.singleSignOnAvailable` is now reported; `Unauthorized`
documents `identity-provider-session-ended`; the shared enumerations gain feature 012's values.

Contract changes made while implementing feature 012:

- `saveIdentityProvider` honours `If-None-Match: *` (create only) and a listed version tag
  (`IdentityProviderIfNoneMatch`, gap G20).
- `bulkOauth2ClientAction` has the action `renewSecret`, which returns each new secret once in its
  item result; the response is `Oauth2ClientBulkResultResponse` (`Oauth2ClientBulkResult`,
  `Oauth2ClientBulkItemResult`), a `BulkResult` whose items may carry `clientSecret` (gap G42).

Release checks of feature 012 (quickstart Part C): not run yet.

Contract: the 46 operations of feature 009 (routing and address rewriting):

- Relayhosts: `listRelayhosts`, `createRelayhost`, `listRelayhostChoices`,
  `applyRelayhostBulkAction`, `getRelayhost`, `updateRelayhost`, `deleteRelayhost`,
  `listRelayhostUsage`, `testRelayhostConnection`.
- Relayhost assignments: `getDomainRelayhostAssignment`, `replaceDomainRelayhostAssignment`,
  `getMailboxRelayhostAssignment`, `replaceMailboxRelayhostAssignment`.
- Transports: `listTransports`, `createTransport`, `applyTransportBulkAction`, `getTransport`,
  `updateTransport`, `deleteTransport`, `testTransportConnection`.
- BCC maps: `listBccMaps`, `createBccMap`, `listBccDestinationChoices`, `applyBccMapBulkAction`,
  `getBccMap`, `updateBccMap`, `deleteBccMap`.
- Recipient maps: `listRecipientMaps`, `createRecipientMap`, `applyRecipientMapBulkAction`,
  `getRecipientMap`, `updateRecipientMap`, `deleteRecipientMap`.
- TLS policy maps: `listTlsPolicyMaps`, `createTlsPolicyMap`, `applyTlsPolicyMapBulkAction`,
  `getTlsPolicyMap`, `updateTlsPolicyMap`, `deleteTlsPolicyMap`.
- Forwarding hosts: `listForwardingHosts`, `createForwardingHost`, `applyForwardingHostBulkAction`,
  `getForwardingHost`, `updateForwardingHost`, `deleteForwardingHost`.
- Capabilities: `getRoutingCapabilities`.
- Problem types: `routing-entry-exists`, `next-hop-credentials-differ` and `next-hop-interferes`;
  the shared `permission-flag-required` and `temporary-failure` are reused (the latter with
  `dependency` `sharedStore`, `dns` or `database`).
- Values appended to shared enumerations: 21 `AuditEventType` values (`relayhost*`,
  `relayhostAssignmentUpdate`, `transport*`, `bccMap*`, `recipientMap*`, `tlsPolicyMap*`,
  `forwardingHost*`), 8 `AuditTarget` types, `KnownProblemType` (the three new types) and
  `ValidationRuleCode` (`invalidCharacter`, `notResolvable`, `required` with `because: password`, and
  the formats `nextHop`, `transportDestination`, `recipientMapDestination`, `tlsPolicyDestination`,
  `tlsPolicyParameters`).
- Server settings `RESTV2_ROUTING_TEST_SENDER`, `RESTV2_ROUTING_TEST_RECIPIENT`,
  `RESTV2_ROUTING_TEST_STEP_TIMEOUT` and `RESTV2_ROUTING_TEST_TOTAL_TIMEOUT`.

Contract changes made while implementing feature 009:

- `RelayhostChoice.username` (`null` without one): the relayhost choices carry the username, as the
  legacy selectors show it (G41).
- `RelayhostPatch` names the rule code `immutable` (G37); the patches of relayhosts, transports, BCC
  maps, recipient maps, TLS policy maps and forwarding hosts accept the representation's read-only
  members (`passwordSet`, `etag`, times, `orphaned`) with their current value and refuse unknown
  members (`immutable`).
- The `nextHop` filter of `listTransports` is normalised like a stored next hop (G35).
- `RoutingCapabilities.administration.maxLengths` gained `forwardingHost`, `testSender` and
  `testRecipient` (G36).
- Refusal records of the routing event types carry `requiredFlags` for `permission-flag-required`
  (`docs/audit-events.md`).

Release checks of feature 009 (quickstart Part C): not run yet.

Contract: the 15 operations of feature 010 (DKIM, MTA-STS and DNS diagnostics):

- DKIM keys: `listDkimKeys`, `generateDkimKey`, `getDkimKey`, `deleteDkimKey`,
  `applyDkimKeyBulkAction`, `importDkimKey`, `copyDkimKey`, `exportDkimPrivateKey`,
  `publishDkimDnsRecord`.
- Capabilities: `getDnsCapabilities`.
- MTA-STS policies: `listMtaStsPolicies`, `createMtaStsPolicy`, `getMtaStsPolicy`,
  `updateMtaStsPolicy`.
- DNS diagnostics: `runDnsDiagnostics`, with `RateLimit-Limit`, `RateLimit-Remaining` and
  `RateLimit-Reset` on every result and on `429 too-many-requests`.
- Problem types: `dkim-key-exists`, `dkim-private-key-export-disabled`,
  `dkim-dns-publication-disabled` and `mta-sts-policy-exists`; `temporary-failure` (`dependency:
  sharedStore`) and `too-many-requests` are reused.
- Values appended to shared enumerations: the `AuditEventType` values `dkimKeyImport`,
  `dkimKeyCopy`, `dkimKeyDeletion`, `dkimPrivateKeyExport`, `dkimDnsPublication`,
  `mtaStsPolicyCreation` and `mtaStsPolicyUpdate` (`dkimKeyGeneration` came with feature 002), the
  `AuditTarget` types `dkimKey` and `mtaStsPolicy`, and the `ValidationRuleCode` values of private
  key imports and copies.
- Server settings `RESTV2_SHOW_DKIM_PRIV_KEYS`, `RESTV2_AUTODISCOVER_CONFIG`,
  `RESTV2_DKIM_BULK_PUBLICATION_BUDGET`, `RESTV2_DNS_*`, `RESTV2_PUBLIC_IPV4`, `RESTV2_PUBLIC_IPV6`,
  `RESTV2_IP_ECHO_URL_*`, `RESTV2_SUGGESTED_SPF_RECORD`, and the `mailcow.conf` port variables.

Contract changes made while implementing feature 010:

- `DnsCapabilities.dkim.bulkLimit` (100), the most targets of one DKIM bulk deletion (G4).
- `listAuditEvents` matches the `targetId` of `dkimKey` and `mtaStsPolicy` records in its
  normalised form (Unicode and letter case), and of `dkimKey` records also by the exact spelling of
  an unused legacy key.

Release checks of feature 010 (quickstart Part C): not run yet; the ISPConfig publication on staging
is skipped by the owner.

Contract: the 51 operations of feature 005 (account self-service):

- Capabilities: `getSelfServiceCapabilities` (also signed out, for the reset availability).
- Own password and second factors (sessions of every role): `changeOwnPassword`,
  `getOwnPasswordPolicy`, `listOwnSecondFactors`, `enrolOwnSecondFactor`, `startOwnTotpEnrolment`,
  `createOwnSecondFactorWebAuthnOptions`, `removeAllOwnSecondFactors`, `getOwnSecondFactor`,
  `deleteOwnSecondFactor`.
- Recovery address and password reset: `getOwnRecoveryEmail`, `replaceOwnRecoveryEmail`,
  `requestPasswordReset`, `checkPasswordResetToken`, `createPasswordResetWebAuthnChallenge`,
  `completePasswordReset`.
- Own mailbox: `getOwnMailboxOverview`, `createWebmailHandOff`, `getOwnClientConfiguration`,
  `getOwnAppleProfile`, `createOwnAppleProfileWithAppPassword`.
- Mailbox self-service objects (the mailbox in the caller's scope): `listAppPasswords`,
  `createAppPassword`, `getAppPassword`, `updateAppPassword`, `deleteAppPassword`,
  `listTemporaryAliases`, `createTemporaryAlias`, `getTemporaryAlias`, `updateTemporaryAlias`,
  `deleteTemporaryAlias`, `listTemporaryAliasDomains`, `getPushNotificationSettings`,
  `replacePushNotificationSettings`, `deletePushNotificationSettings`,
  `verifyPushNotificationSettings`, `getMailboxMailSettings`, `updateMailboxMailSettings`,
  `applyMailboxMailSettingsBulkAction`, `listRecentLogins`, `clearRecentLogins`,
  `resetActiveSyncCache`, `resetGroupwareProfile`.
- Sieve filters: `listSieveFilters`, `validateSieveScript`, `listMailboxSieveFilters`,
  `createSieveFilter`, `getSieveFilter`, `updateSieveFilter`, `deleteSieveFilter`,
  `getActiveSieveScript`.

Problem types: `current-password-incorrect`, `password-managed-externally`,
`password-reset-unavailable`, `invalid-reset-token`, `second-factor-enrolment-expired`,
`second-factor-enrolment-failed`, `last-second-factor`, `second-factor-required-by-policy`,
`push-notifications-not-configured`, `groupware-disabled`. The shared enumerations gain feature
005's audit event types, targets and failure reasons and its rule codes (`preHashedPassword`,
`sieveSyntax`, `secretRequired`, `invalidRegex`, `notInList`).

Contract changes made while implementing feature 005:

- `Mailbox.mailSettingsVersion` (feature 003's representation): the version tag of the mailbox's
  mail settings, sent as a bulk TLS target's `version` (gap G22).
- `GET /sieve-filters` has an `id` filter (gap G23).
- `RecentLogin.service` lists the known codes (`anyOf` an enumeration and any other code, gap G24).
- The `PendingAction` and `pending-action-required` texts point to `PUT /me/password` and
  `POST /me/second-factors` (gap G25); the reset link is `/ng/reset-password#token={token}` by
  default, so the token stays out of server logs (gap G27).
- The `Cache-Control` headers of the TOTP start, the webmail hand-off and the Apple profile contain
  `no-store` (the server sends `no-store, private`) instead of being exactly `no-store`.

Release checks of feature 005 (quickstart Part C): not run yet.

Contract: the 21 operations of feature 007 (administrators, domain administrators, single sign-on
tokens and impersonation):

- Administrators (signed-in administrator session for every change): `listAdmins`, `getAdmin`,
  `createAdmin`, `updateAdmin`, `deleteAdmin`, `suspendAdminSecondFactors`,
  `applyAdminBulkAction`, and the account capabilities `getAccountCapabilities`.
- Domain administrators with their domains and 19 permission flags (session or an administrator's
  read-write key): `listDomainAdmins`, `getDomainAdmin`, `createDomainAdmin`, `updateDomainAdmin`,
  `deleteDomainAdmin`, `suspendDomainAdminSecondFactors`, `applyDomainAdminBulkAction`.
- Single sign-on tokens shared with the legacy domain administrator login:
  `issueDomainAdminSsoToken`, `createSessionWithSsoToken`.
- Impersonation (login-as) and webmail on a user's behalf: `getImpersonation`,
  `startImpersonation`, `endImpersonation`, `createWebmailSignInOnBehalf`.

Additive changes to feature 001's components: `Identity` (`impersonation`,
`webmailOnBehalfEnabled`), `Session` (`impersonation`, `authMethod: ssoToken`), `AuthMethod`
(`ssoToken`), `AuditEvent` (`impersonatedAccount`), `ApiKey` (`revocationReason`), the shared
`Forbidden` response (`impersonation-ended`, `not-allowed-while-impersonating`) and the
`impersonatedAccount` filter of `listAuditEvents`.

Problem types: `account-exists`, `last-active-admin`, `cannot-delete-own-account`,
`already-impersonating`, `impersonation-ended`, `not-allowed-while-impersonating`,
`webmail-on-behalf-disabled`, `account-inactive`. The shared enumerations gain feature 007's audit
event types and targets. New server setting: `ALLOW_ADMIN_EMAIL_LOGIN` (mailcow.conf, default `n`).

Contract changes made while implementing feature 007:

- `DomainAdminCreateRequest` names the alias-domain refusal `notEligible` with `kind: aliasDomain`,
  as `ValidationRuleCode` documents (it said `expected: primaryDomain`).

Behaviour changes of earlier features: the credential operations of features 001 and 005 (own
password, passkeys, second factors, recovery e-mail, own webmail hand-off) answer
`not-allowed-while-impersonating` during an impersonation; a domain deletion that leaves a domain
administrator without a domain deletes it with feature 007's full cascade (`domainAdminDeletion`
record, keys revoked as `ownerDeleted`); sessions and API keys are bound to their account's
creation time, so a later account with the same username never inherits them.

Release checks of feature 007 (quickstart Part C): not run yet.

Contract: the 42 operations of feature 006 (quarantine, spam policy and rate limits):

- Quarantine items: `listQuarantineItems`, `getQuarantineItem`, `deleteQuarantineItem`,
  `releaseQuarantineItem`, `learnQuarantineItemAsSpam`, `downloadQuarantineMessage`,
  `downloadQuarantineAttachment`, `applyQuarantineBulkAction`, `getQuarantineCapabilities`.
- Quarantine settings and the notification template: `getQuarantineSettings`,
  `updateQuarantineSettings` (with `validateOnly`), `previewQuarantineTemplate`.
- Mailbox notification settings: `getMailboxQuarantineNotificationSettings`,
  `updateMailboxQuarantineNotificationSettings`, `applyQuarantineNotificationBulkAction`.
- Spam scores: `getMailboxSpamScore`, `setMailboxSpamScore`, `resetMailboxSpamScore`.
- Allow and block lists of domains, alias domains and mailboxes: `listDomainSpamPolicyEntries`,
  `createDomainSpamPolicyEntry`, `getDomainSpamPolicyEntry`, `deleteDomainSpamPolicyEntry`,
  `listAliasDomainSpamPolicyEntries`, `createAliasDomainSpamPolicyEntry`,
  `getAliasDomainSpamPolicyEntry`, `deleteAliasDomainSpamPolicyEntry`,
  `listMailboxSpamPolicyEntries`, `createMailboxSpamPolicyEntry`, `getMailboxSpamPolicyEntry`,
  `deleteMailboxSpamPolicyEntry`.
- Spam filter statistics: `getSpamFilterActionStatistics`.
- Rate limits: `listRateLimits`, `getDomainRateLimit`, `setDomainRateLimit`,
  `removeDomainRateLimit`, `getAliasDomainRateLimit`, `setAliasDomainRateLimit`,
  `removeAliasDomainRateLimit`, `getMailboxRateLimit`, `setMailboxRateLimit`,
  `removeMailboxRateLimit`, `resetRateLimitBucket`.

Problem types: `quarantine-item-busy`, `quarantine-delivery-refused`,
`quarantine-message-too-large`, `spam-policy-entry-exists`; `temporary-failure` gains the
dependencies `spamFilter` and `mailServer` and, for item actions, the member `step`. The shared
enumerations gain feature 006's audit event types (`quarantineItemRelease` …
`rateLimitBucketReset`), audit targets (`quarantineItem`, `quarantineSettings`,
`quarantineNotificationSettings`, `spamScore`, `spamPolicyEntry`, `rateLimit`, `rateLimitBucket`)
and the rule code `invalidTemplate`; `invalidFormat` uses `format: senderPattern`.

Contract changes made while implementing feature 006:

- `RateLimitLogEntry.rateLimitHash` (feature 011's representation) has the pattern and length of
  `resetRateLimitBucket`'s `bucketId`; another stored text is `null` (gap G10).
- The allow and block list operations state their audit target: the owner (`domain`,
  `aliasDomain` or `mailbox`), with `entryId`, `list` and `pattern` in the details, so that History
  filters one owner's lists (gap G15). The target type `spamPolicyEntry` is not used.

Release checks of feature 006 (quickstart Part C): not run yet. The timing checks (SC-007, SC-008:
`composer test:performance`) are pending an otherwise idle machine.

Contract: the 45 operations of feature 013 (system settings), administrators only unless noted:

- Capabilities: `getSettingsCapabilities`.
- Branding: `getLogoSetting`, `replaceLogo`, `deleteLogo`, `getUiTexts`, `updateUiTexts`,
  `getLoginPageSettings`, `updateLoginPageSettings`, `getAppLinkSettings`, `updateAppLinkSettings`,
  `getBrandColors`, `updateBrandColors`, `getIpCheckSetting`, `updateIpCheckSetting`; the additive
  member `PublicConfig.brandColors` (`getPublicConfig`) carries the brand colours to the web app.
- Passwords and notifications: `updatePasswordPolicy` (the change of feature 003's resource),
  `getPasswordResetNotification`, `updatePasswordResetNotification`,
  `getQuotaNotificationSettings`, `updateQuotaNotificationSettings`,
  `getQuotaNotificationRecipients`, `updateQuotaNotificationRecipients` (also domain
  administrators, for their domains).
- Rspamd: `listRspamdSettingsRules`, `createRspamdSettingsRule`, `getRspamdSettingsRule`,
  `updateRspamdSettingsRule`, `deleteRspamdSettingsRule`, `listRspamdRegexMaps`,
  `getRspamdRegexMap`, `replaceRspamdRegexMap`, `getEffectiveRspamdSettingsMap`,
  `setRspamdUiPassword` (signed-in administrators only).
- Global Sieve filters and presets: `listGlobalSieveFilters`, `getGlobalSieveFilter`,
  `replaceGlobalSieveFilter`, `listPresets` (also domain administrators).
- The legacy API's CORS settings: `getLegacyApiCorsSettings`, `updateLegacyApiCorsSettings`.
- Mass mail: `listMassMailJobs`, `createMassMailJob` and `cancelMassMailJob` (signed-in
  administrators only), `previewMassMailRecipients`, `getMassMailJob`, `listMassMailJobRecipients`.
- License: `getLicenseStatus`, `verifyLicense` (both refused with `feature-disabled` when the
  operator sets `RESTV2_LICENSE_VERIFICATION=false`).

Problem types: `demo-mode`, `feature-disabled`, `regex-map-unavailable`,
`global-sieve-filter-unavailable`, `mass-mail-already-running`,
`mass-mail-recipient-count-changed`; the operations also use `container-action-failed`,
`outcome-unknown` and `temporary-failure` (dependencies `sharedStore` and `settingsMap`). The shared
enumerations gain feature 013's twenty-two audit event types (`logoReplacement` …
`licenseVerification`), its audit targets and its rule codes (`ValidationRuleCode`, "System
settings").

Contract changes made while implementing feature 013:

- `MassMailRecipient.failureCode` (`MassMailRecipientFailureCode`: `overQuota`,
  `mailboxUnavailable`, `rejected`, `temporaryFailurePersisted`, `connectionFailed`,
  `interrupted`) next to the free-text `failureReason` (gap G16).
- `listRspamdRegexMaps` returns `RspamdRegexMapSummary` (with `sizeBytes`, without the content) and
  `listMassMailJobs` returns `MassMailJobSummary` (without the bodies); the single-item reads keep
  the full representations (gap G17).
- `ValidationRuleCode` also names `tooFew` for an empty list of CORS methods.

Development checks of feature 013 passed on 2026-10-19 at `67f2762`: 9,785 tests, 78,684
assertions, all 379 registered operations covered (45 for this feature), contract lint, Pint and
PHPStan. This includes the mass-mail retry timing regression tests.

Release checks of feature 013 (quickstart Part C: SC-001, SC-002, SC-005, SC-007, SC-008): not run
yet. The timing checks (SC-009's 10,000-recipient run and SC-013: `composer test:performance`) are
pending an otherwise idle machine.
