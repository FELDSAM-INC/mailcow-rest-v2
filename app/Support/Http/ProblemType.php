<?php

namespace App\Support\Http;

/**
 * The documented problem types (docs/problems.md, contract `KnownProblemType`). Each case is one
 * `## <name>` section; its URI is `/api/v2/problems/<name>`. Later features append their cases.
 */
enum ProblemType: string
{
    case ValidationFailed = 'validation-failed';
    case Unauthenticated = 'unauthenticated';
    case Forbidden = 'forbidden';
    case CsrfTokenMismatch = 'csrf-token-mismatch';
    case SessionRequired = 'session-required';
    case PendingActionRequired = 'pending-action-required';
    case TooManyRequests = 'too-many-requests';
    case SignInFailed = 'sign-in-failed';
    case SignInExpired = 'sign-in-expired';
    case SecondFactorRequired = 'second-factor-required';
    case SecondFactorFailed = 'second-factor-failed';
    case SecondFactorUnavailable = 'second-factor-unavailable';
    case TemporaryVerificationFailure = 'temporary-verification-failure';
    case PasskeyRegistrationFailed = 'passkey-registration-failed';
    case ApiKeyInvalid = 'api-key-invalid';
    case ApiKeyExpired = 'api-key-expired';
    case ApiKeyRevoked = 'api-key-revoked';
    case ApiKeySourceNotAllowed = 'api-key-source-not-allowed';
    case InsufficientKeyScope = 'insufficient-key-scope';
    case ServiceUnavailable = 'service-unavailable';

    // Feature 002 (attribute-not-permitted, temporary-failure and permission-flag-required are
    // shared by every later feature).
    case DomainExists = 'domain-exists';
    case DomainNotEmpty = 'domain-not-empty';
    case DomainTemplateNameExists = 'domain-template-name-exists';
    case DomainTemplateProtected = 'domain-template-protected';
    case AttributeNotPermitted = 'attribute-not-permitted';
    case TemporaryFailure = 'temporary-failure';
    case PermissionFlagRequired = 'permission-flag-required';

    // Feature 010 (DKIM core delivered with feature 002).
    case DkimKeyExists = 'dkim-key-exists';
    case DkimPrivateKeyExportDisabled = 'dkim-private-key-export-disabled';
    case DkimDnsPublicationDisabled = 'dkim-dns-publication-disabled';
    case MtaStsPolicyExists = 'mta-sts-policy-exists';

    // Feature 003 (outcome-unknown and address-in-use are shared with later features;
    // domain-alias-limit-reached is feature 004's type, used first by the mailbox rename).
    case AddressInUse = 'address-in-use';
    case MailboxLimitReached = 'mailbox-limit-reached';
    case MailboxNotRenamable = 'mailbox-not-renamable';
    case MailboxRenameIncomplete = 'mailbox-rename-incomplete';
    case OutcomeUnknown = 'outcome-unknown';
    case MailboxTemplateNameExists = 'mailbox-template-name-exists';
    case MailboxTemplateProtected = 'mailbox-template-protected';
    case DomainAliasLimitReached = 'domain-alias-limit-reached';

    // Feature 004.
    case AliasDomainAlreadyExists = 'alias-domain-already-exists';
    case NotPrimaryDomainAlias = 'not-primary-domain-alias';

    // Feature 011: monitoring and operations (temporary-failure and outcome-unknown are shared).
    case ContainerProtected = 'container-protected';
    case ContainerNotRunning = 'container-not-running';
    case ContainerActionFailed = 'container-action-failed';
    case MailServiceNotRunning = 'mail-service-not-running';
    case QueueActionFailed = 'queue-action-failed';
    case BanRulesNotRestored = 'ban-rules-not-restored';
    case IpCheckDisabled = 'ip-check-disabled';

    // Feature 009 (permission-flag-required and temporary-failure are feature 002's).
    case RoutingEntryExists = 'routing-entry-exists';
    case NextHopCredentialsDiffer = 'next-hop-credentials-differ';
    case NextHopInterferes = 'next-hop-interferes';

    // Feature 008.
    case SyncJobExists = 'sync-job-exists';

    // Feature 012 (identity providers and single sign-on).
    case IdentityProviderNotConfigured = 'identity-provider-not-configured';
    case IdentityProviderInUse = 'identity-provider-in-use';
    case SingleSignOnNotAvailable = 'single-sign-on-not-available';
    case SignInStateInvalid = 'sign-in-state-invalid';
    case IdentityProviderUnavailable = 'identity-provider-unavailable';
    case IdentityProviderSessionEnded = 'identity-provider-session-ended';
    // Feature 005 (account self-service).
    case CurrentPasswordIncorrect = 'current-password-incorrect';
    case PasswordManagedExternally = 'password-managed-externally';
    case PasswordResetUnavailable = 'password-reset-unavailable';
    case InvalidResetToken = 'invalid-reset-token';
    case SecondFactorEnrolmentExpired = 'second-factor-enrolment-expired';
    case SecondFactorEnrolmentFailed = 'second-factor-enrolment-failed';
    case LastSecondFactor = 'last-second-factor';
    case SecondFactorRequiredByPolicy = 'second-factor-required-by-policy';
    case PushNotificationsNotConfigured = 'push-notifications-not-configured';
    case GroupwareDisabled = 'groupware-disabled';

    // Feature 007.
    case AccountExists = 'account-exists';
    case LastActiveAdmin = 'last-active-admin';
    case CannotDeleteOwnAccount = 'cannot-delete-own-account';
    case AlreadyImpersonating = 'already-impersonating';
    case ImpersonationEnded = 'impersonation-ended';
    case NotAllowedWhileImpersonating = 'not-allowed-while-impersonating';
    case WebmailOnBehalfDisabled = 'webmail-on-behalf-disabled';
    case AccountInactive = 'account-inactive';
    // Feature 006 (quarantine, spam policy and rate limits; permission-flag-required,
    // attribute-not-permitted and temporary-failure are feature 002's).
    case QuarantineItemBusy = 'quarantine-item-busy';
    case QuarantineDeliveryRefused = 'quarantine-delivery-refused';
    case QuarantineMessageTooLarge = 'quarantine-message-too-large';
    case QuarantineMessageTooComplex = 'quarantine-message-too-complex';
    case SpamPolicyEntryExists = 'spam-policy-entry-exists';

    // Feature 013 (system settings; temporary-failure, container-action-failed and
    // outcome-unknown are earlier features' types).
    case DemoMode = 'demo-mode';
    case FeatureDisabled = 'feature-disabled';
    case RegexMapUnavailable = 'regex-map-unavailable';
    case GlobalSieveFilterUnavailable = 'global-sieve-filter-unavailable';
    case MassMailAlreadyRunning = 'mass-mail-already-running';
    case MassMailRecipientCountChanged = 'mass-mail-recipient-count-changed';

    // Feature 015 (service settings of mailcow 2026-12; temporary-failure and outcome-unknown are
    // earlier features' types).
    case ServiceContainerUnreachable = 'service-container-unreachable';

    public function uri(): string
    {
        return '/api/v2/problems/'.$this->value;
    }

    public function status(): int
    {
        return match ($this) {
            self::ValidationFailed => 422,
            self::Unauthenticated, self::SignInFailed, self::SignInExpired, self::SecondFactorRequired,
            self::SecondFactorFailed, self::ApiKeyInvalid, self::ApiKeyExpired, self::ApiKeyRevoked,
            self::SignInStateInvalid, self::IdentityProviderSessionEnded => 401,
            self::IdentityProviderNotConfigured => 404,
            self::IdentityProviderInUse, self::SingleSignOnNotAvailable => 409,
            self::IdentityProviderUnavailable => 503,
            self::Forbidden, self::CsrfTokenMismatch, self::SessionRequired, self::PendingActionRequired,
            self::SecondFactorUnavailable, self::ApiKeySourceNotAllowed, self::InsufficientKeyScope => 403,
            self::TooManyRequests => 429,
            self::PasskeyRegistrationFailed, self::InvalidResetToken, self::SecondFactorEnrolmentExpired,
            self::SecondFactorEnrolmentFailed => 400,
            self::TemporaryVerificationFailure, self::ServiceUnavailable, self::TemporaryFailure => 503,
            self::DomainExists, self::DomainNotEmpty, self::DomainTemplateNameExists, self::DomainTemplateProtected,
            self::DkimKeyExists, self::MtaStsPolicyExists, self::AddressInUse, self::MailboxLimitReached,
            self::MailboxNotRenamable, self::MailboxTemplateNameExists, self::MailboxTemplateProtected,
            self::DomainAliasLimitReached, self::AliasDomainAlreadyExists, self::NotPrimaryDomainAlias => 409,
            self::ContainerProtected, self::ContainerNotRunning, self::MailServiceNotRunning, self::IpCheckDisabled => 409,
            self::ContainerActionFailed, self::QueueActionFailed => 502,
            self::BanRulesNotRestored => 504,
            self::SyncJobExists => 409,
            self::RoutingEntryExists, self::NextHopCredentialsDiffer, self::NextHopInterferes => 409,
            self::LastSecondFactor, self::PushNotificationsNotConfigured => 409,
            self::QuarantineItemBusy, self::QuarantineDeliveryRefused, self::QuarantineMessageTooLarge, self::QuarantineMessageTooComplex, self::SpamPolicyEntryExists => 409,
            self::MailboxRenameIncomplete => 500,
            self::OutcomeUnknown => 504,
            self::AttributeNotPermitted, self::PermissionFlagRequired, self::DkimPrivateKeyExportDisabled,
            self::DkimDnsPublicationDisabled, self::CurrentPasswordIncorrect, self::PasswordManagedExternally,
            self::PasswordResetUnavailable, self::SecondFactorRequiredByPolicy, self::GroupwareDisabled => 403,
            self::AccountExists, self::LastActiveAdmin, self::CannotDeleteOwnAccount, self::AlreadyImpersonating,
            self::AccountInactive => 409,
            self::ImpersonationEnded, self::NotAllowedWhileImpersonating, self::WebmailOnBehalfDisabled => 403,
            self::DemoMode, self::FeatureDisabled => 403,
            self::RegexMapUnavailable, self::GlobalSieveFilterUnavailable, self::MassMailAlreadyRunning,
            self::MassMailRecipientCountChanged => 409,
            self::ServiceContainerUnreachable => 409,
        };
    }

    /**
     * Short English summary of the type (never localised, FR-055).
     */
    public function title(): string
    {
        return match ($this) {
            self::ValidationFailed => 'Validation failed',
            self::Unauthenticated => 'Authentication required',
            self::Forbidden => 'Forbidden',
            self::CsrfTokenMismatch => 'CSRF token mismatch',
            self::SessionRequired => 'Session required',
            self::PendingActionRequired => 'Pending action required',
            self::TooManyRequests => 'Too many requests',
            self::SignInFailed => 'Sign-in failed',
            self::SignInExpired => 'Sign-in expired',
            self::SecondFactorRequired => 'Second factor required',
            self::SecondFactorFailed => 'Second factor failed',
            self::SecondFactorUnavailable => 'Second factor unavailable',
            self::TemporaryVerificationFailure => 'Temporary verification failure',
            self::PasskeyRegistrationFailed => 'Passkey registration failed',
            self::ApiKeyInvalid => 'API key invalid',
            self::ApiKeyExpired => 'API key expired',
            self::ApiKeyRevoked => 'API key revoked',
            self::ApiKeySourceNotAllowed => 'API key source not allowed',
            self::InsufficientKeyScope => 'Insufficient key scope',
            self::ServiceUnavailable => 'Service unavailable',
            self::DomainExists => 'Domain exists',
            self::DomainNotEmpty => 'Domain not empty',
            self::DomainTemplateNameExists => 'Domain template name exists',
            self::DomainTemplateProtected => 'Domain template protected',
            self::AttributeNotPermitted => 'Attribute not permitted',
            self::TemporaryFailure => 'Temporary failure',
            self::PermissionFlagRequired => 'Permission flag required',
            self::DkimKeyExists => 'DKIM key exists',
            self::DkimPrivateKeyExportDisabled => 'DKIM private key export disabled',
            self::DkimDnsPublicationDisabled => 'DKIM DNS publication disabled',
            self::MtaStsPolicyExists => 'MTA-STS policy exists',
            self::AddressInUse => 'Address in use',
            self::MailboxLimitReached => 'Mailbox limit reached',
            self::MailboxNotRenamable => 'Mailbox not renamable',
            self::MailboxRenameIncomplete => 'Mailbox rename incomplete',
            self::OutcomeUnknown => 'Outcome unknown',
            self::MailboxTemplateNameExists => 'Mailbox template name exists',
            self::MailboxTemplateProtected => 'Mailbox template protected',
            self::DomainAliasLimitReached => 'Domain alias limit reached',
            self::AliasDomainAlreadyExists => 'Alias domain already exists',
            self::NotPrimaryDomainAlias => 'Not a primary-domain alias',
            self::ContainerProtected => 'Container protected',
            self::ContainerNotRunning => 'Container not running',
            self::ContainerActionFailed => 'Container action failed',
            self::MailServiceNotRunning => 'Mail service not running',
            self::QueueActionFailed => 'Queue action failed',
            self::BanRulesNotRestored => 'Ban rules not restored',
            self::IpCheckDisabled => 'IP check disabled',
            self::SyncJobExists => 'Sync job already exists',
            self::IdentityProviderNotConfigured => 'Identity provider not configured',
            self::IdentityProviderInUse => 'Identity provider in use',
            self::SingleSignOnNotAvailable => 'Single sign-on not available',
            self::SignInStateInvalid => 'Sign-in state invalid',
            self::IdentityProviderUnavailable => 'Identity provider unavailable',
            self::IdentityProviderSessionEnded => 'Identity provider session ended',
            self::RoutingEntryExists => 'Entry already exists',
            self::NextHopCredentialsDiffer => 'Next hop has different credentials',
            self::NextHopInterferes => 'Next hop interferes',
            self::CurrentPasswordIncorrect => 'Current password incorrect',
            self::PasswordManagedExternally => 'Password managed externally',
            self::PasswordResetUnavailable => 'Password reset unavailable',
            self::InvalidResetToken => 'Invalid reset token',
            self::SecondFactorEnrolmentExpired => 'Second-factor enrolment expired',
            self::SecondFactorEnrolmentFailed => 'Second-factor enrolment failed',
            self::LastSecondFactor => 'Last second factor',
            self::SecondFactorRequiredByPolicy => 'Second factor required by policy',
            self::PushNotificationsNotConfigured => 'Push notifications not configured',
            self::GroupwareDisabled => 'Groupware disabled',
            self::AccountExists => 'Account exists',
            self::LastActiveAdmin => 'Last active administrator',
            self::CannotDeleteOwnAccount => 'Cannot delete own account',
            self::AlreadyImpersonating => 'Already impersonating',
            self::ImpersonationEnded => 'Impersonation ended',
            self::NotAllowedWhileImpersonating => 'Not allowed while impersonating',
            self::WebmailOnBehalfDisabled => 'Webmail login on behalf disabled',
            self::AccountInactive => 'Account inactive',
            self::QuarantineItemBusy => 'Quarantine item is being processed',
            self::QuarantineDeliveryRefused => 'Delivery refused',
            self::QuarantineMessageTooLarge => 'Quarantine message too large',
            self::QuarantineMessageTooComplex => 'Quarantine message too complex',
            self::SpamPolicyEntryExists => 'List entry already exists',
            self::DemoMode => 'Demo mode',
            self::FeatureDisabled => 'Feature disabled',
            self::RegexMapUnavailable => 'Regex map unavailable',
            self::GlobalSieveFilterUnavailable => 'Global Sieve filter unavailable',
            self::MassMailAlreadyRunning => 'Mass mail already running',
            self::MassMailRecipientCountChanged => 'Mass mail recipient count changed',
            self::ServiceContainerUnreachable => 'Service container unreachable',
        };
    }

    /**
     * Default English detail of an occurrence.
     */
    public function detail(): string
    {
        return match ($this) {
            self::ValidationFailed => 'The request contains invalid fields.',
            self::Unauthenticated => 'Sign in or send a valid API key.',
            self::Forbidden => 'The caller may not perform this operation.',
            self::CsrfTokenMismatch => 'The X-CSRF-Token header is missing or does not match the session.',
            self::SessionRequired => 'This operation is only available to a signed-in browser session.',
            self::PendingActionRequired => 'Complete the pending actions before using this operation.',
            self::TooManyRequests => 'Too many failed attempts. Try again later.',
            self::SignInFailed => 'The sign-in failed.',
            self::SignInExpired => 'The pending sign-in or challenge is missing, used or expired. Start again.',
            self::SecondFactorRequired => 'The sign-in awaits a second factor.',
            self::SecondFactorFailed => 'The second factor could not be verified.',
            self::SecondFactorUnavailable => 'The account has no second factor this API can verify.',
            self::TemporaryVerificationFailure => 'The verification service is temporarily unavailable. Try again later.',
            self::PasskeyRegistrationFailed => 'The authenticator response was rejected.',
            self::ApiKeyInvalid => 'The API key is not valid.',
            self::ApiKeyExpired => 'The API key has expired.',
            self::ApiKeyRevoked => 'The API key was revoked and can no longer be used.',
            self::ApiKeySourceNotAllowed => 'The API key may not be used from this address.',
            self::InsufficientKeyScope => 'The read-only API key may not change state.',
            self::ServiceUnavailable => 'The service is not ready.',
            self::DomainExists => 'The name already exists as a domain or alias domain.',
            self::DomainNotEmpty => 'The domain still has mailboxes or resources.',
            self::DomainTemplateNameExists => 'Another domain template already has this name.',
            self::DomainTemplateProtected => 'The Default domain template cannot be renamed or deleted.',
            self::AttributeNotPermitted => 'Your role or permission flags do not allow changing these attributes.',
            self::TemporaryFailure => 'A service that the change needs is temporarily unavailable. Nothing was changed; retry later.',
            self::PermissionFlagRequired => 'The operation needs a permission flag that this account does not hold.',
            self::DkimKeyExists => 'The name already has a DKIM key.',
            self::DkimPrivateKeyExportDisabled => 'The export of DKIM private keys is disabled on this server.',
            self::DkimDnsPublicationDisabled => 'The DKIM DNS publication is disabled on this server.',
            self::MtaStsPolicyExists => 'The domain already has an MTA-STS policy.',
            self::AddressInUse => 'The address is already used by another object.',
            self::MailboxLimitReached => 'The domain already has as many mailboxes as its limit allows.',
            self::MailboxNotRenamable => 'Only active and login-disabled mailboxes can be renamed.',
            self::MailboxRenameIncomplete => 'A rename step failed and undoing the steps already done failed as well.',
            self::OutcomeUnknown => 'mailcow\'s container service did not answer in time; the outcome of a step is unknown.',
            self::MailboxTemplateNameExists => 'Another mailbox template already has this name.',
            self::MailboxTemplateProtected => 'The Default mailbox template cannot be renamed or deleted.',
            self::DomainAliasLimitReached => 'The domain has no room for more aliases.',
            self::AliasDomainAlreadyExists => 'The name already exists as a domain or alias domain.',
            self::NotPrimaryDomainAlias => 'Only aliases of a primary domain can be copied over its alias domains.',
            self::ContainerProtected => 'The container is protected; the action is not allowed. Nothing was done.',
            self::ContainerNotRunning => 'The container is not running.',
            self::ContainerActionFailed => 'mailcow\'s container service reported a failure.',
            self::MailServiceNotRunning => 'The Postfix container is not running. Nothing was changed.',
            self::QueueActionFailed => 'Postfix reported a failure.',
            self::BanRulesNotRestored => 'The ban service did not store mailcow\'s default rules within 10 seconds of its restart; it stores them with the next log line it receives.',
            self::IpCheckDisabled => 'The IP check is disabled in the customisation settings; no outbound request was made.',
            self::SyncJobExists => 'A sync job for this mailbox, remote user and remote host already exists.',
            self::IdentityProviderNotConfigured => 'No external identity provider is configured on this server.',
            self::IdentityProviderInUse => 'Mailboxes still authenticate against an external identity provider that the request would remove.',
            self::SingleSignOnNotAvailable => 'No complete Keycloak or generic OIDC identity provider is configured on this server.',
            self::SignInStateInvalid => 'The single sign-on state is unknown, expired, already used or belongs to another browser session. Start again.',
            self::IdentityProviderUnavailable => 'The identity provider could not be reached. Try again later.',
            self::IdentityProviderSessionEnded => 'The single sign-on session ended. Sign in again.',
            self::RoutingEntryExists => 'An entry with this unique value already exists.',
            self::NextHopCredentialsDiffer => 'Transports with this next hop use a different username; they share one set of credentials.',
            self::NextHopInterferes => 'The next hop interferes with the next hop of other transports.',
            self::CurrentPasswordIncorrect => 'The current password is incorrect.',
            self::PasswordManagedExternally => 'The password of this account is managed by an external identity provider.',
            self::PasswordResetUnavailable => 'Password reset is not available on this server.',
            self::InvalidResetToken => 'The reset token is unknown, expired or already used.',
            self::SecondFactorEnrolmentExpired => 'The enrolment is missing, used up or expired. Start it again.',
            self::SecondFactorEnrolmentFailed => 'The second factor could not be verified. Nothing was stored.',
            self::LastSecondFactor => 'The only active second factor cannot be removed on its own.',
            self::SecondFactorRequiredByPolicy => 'An administrator requires this account to keep a second factor.',
            self::PushNotificationsNotConfigured => 'The mailbox has no stored push notification credentials.',
            self::GroupwareDisabled => 'The groupware (webmail) is disabled on this server.',
            self::AccountExists => 'An administrator or domain administrator already uses this username.',
            self::LastActiveAdmin => 'The server must keep at least one active administrator.',
            self::CannotDeleteOwnAccount => 'Administrators cannot delete their own account.',
            self::AlreadyImpersonating => 'The session is already impersonating an account. End it first.',
            self::ImpersonationEnded => 'The impersonation ended because it is no longer valid. The request was not carried out; the session acts as the impersonator again.',
            self::NotAllowedWhileImpersonating => 'This operation is not available while impersonating another account.',
            self::WebmailOnBehalfDisabled => 'Opening a mailbox\'s webmail on the user\'s behalf is disabled on this server.',
            self::AccountInactive => 'The account is inactive.',
            self::QuarantineItemBusy => 'Another request is processing this quarantine item. Nothing was changed.',
            self::QuarantineDeliveryRefused => 'The mail server refused the released message. The item was kept and nothing was learned.',
            self::QuarantineMessageTooLarge => 'The stored message is larger than the content size limit.',
            self::QuarantineMessageTooComplex => 'The message exceeds the MIME parsing complexity limit. Its original message can still be downloaded if permitted.',
            self::SpamPolicyEntryExists => 'The owner already has this pattern on its allow or block list.',
            self::DemoMode => 'Customisation changes are disabled in demo mode.',
            self::FeatureDisabled => 'This operation is disabled on this server.',
            self::RegexMapUnavailable => 'The map file does not exist on this server. Nothing was written.',
            self::GlobalSieveFilterUnavailable => 'The filter file does not exist on this server. Nothing was written and Dovecot was not restarted.',
            self::MassMailAlreadyRunning => 'Another mass mail job is running. Nothing was sent.',
            self::MassMailRecipientCountChanged => 'The selection now yields another number of recipients than the confirmed count. Nothing was sent.',
            self::ServiceContainerUnreachable => 'The process manager of the service did not answer. Nothing was started.',
        };
    }

    public static function fromUri(string $uri): ?self
    {
        return str_starts_with($uri, '/api/v2/problems/') ? self::tryFrom(substr($uri, 17)) : null;
    }
}
