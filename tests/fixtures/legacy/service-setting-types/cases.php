<?php

/*
 * Inputs of the parity table for mailcow's service setting types (feature 015). Each case is a
 * definition as a service publishes it, a value as a client may send it, and for access data the
 * published information and the selected entry.
 *
 * scripts/legacy/generate-service-setting-type-goldens.sh <tag> runs upstream's own Types.php and
 * mailcow-pm's Types.py over this table and writes <tag>.json next to this file;
 * tests/Unit/ServiceSettings/SettingTypesParityTest.php feeds the same table to the API's port.
 * Add cases here, never results: regenerate instead. Case ids are stable.
 *
 * The two certificates are throwaway self-signed test certificates without a kept key.
 */

$certA = trim((string) file_get_contents(__DIR__.'/cert-a.pem'));
$certB = trim((string) file_get_contents(__DIR__.'/cert-b.pem'));
// Written in two parts so that no scanner takes the table for key material.
$keyBlock = '-----BEGIN '."PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END ".'PRIVATE KEY-----';

$dnsApis = ['dns_apis' => [
    'dns_cf' => ['name' => 'CloudFlare', 'fields' => ['CF_Token' => 'secret', 'CF_Email' => 'text', 'CF_Api' => 'url']],
    'dns_he' => ['name' => 'Hurricane Electric', 'fields' => ['HE_Username' => 'text', 'HE_Password' => 'secret']],
    'dns_nofields' => ['name' => 'No fields'],
    'bad value' => ['name' => 'Not a choice', 'fields' => ['X' => 'text']],
]];
$credentials = ['type' => 'credentials', 'names_from' => 'dns_apis', 'selected_by' => 'ACME_DNS_PROVIDER'];
$keyType = ['type' => 'choice', 'values' => ['ecdsa', 'rsa']];
$provider = ['type' => 'choice', 'values_from' => 'dns_apis'];

$cases = [];
$add = function (string $id, array $definition, mixed $value, array $info = [], ?string $selected = null) use (&$cases): void {
    $cases[] = ['id' => $id, 'definition' => $definition, 'value' => $value, 'info' => $info, 'selected' => $selected];
};

// bool
foreach ([
    'true' => true, 'false' => false, 'y' => 'y', 'upper-y' => 'Y', 'yes' => 'yes', 'upper-yes' => 'YES', 'one' => '1', 'word-true' => 'true',
    'n' => 'n', 'no' => 'no', 'zero' => '0', 'word-false' => 'false', 'empty' => '', 'maybe' => 'maybe', 'padded' => ' y ', 'newline' => "y\n",
    'int-1' => 1, 'int-0' => 0, 'int-2' => 2, 'float-1' => 1.0, 'null' => null, 'list' => ['y'], 'on' => 'on', 'yy' => 'yy',
] as $name => $value) {
    $add("bool-{$name}", ['type' => 'bool'], $value);
}

// hosts
foreach ([
    'list' => ['smtp.example.org', 'IMAP.Example.org'], 'string' => 'smtp.example.org, imap.example.org', 'wildcard' => '*.example.org',
    'every-domain' => 'imap.*', 'star-star' => '*.*', 'wildcard-tld' => '*.com', 'double-dot' => 'a..example.org', 'leading-hyphen' => '-a.example.org',
    'trailing-hyphen' => 'a-.example.org', 'underscore' => 'a_b.example.org', 'punycode' => 'xn--mnchen-3ya.de', 'idn' => 'münchen.de',
    'ipv6-literal' => '[::1]', 'ipv4' => '192.0.2.1', 'single-label' => 'mail', 'empty' => '', 'empty-list' => [], 'nested-list' => ['a.example.org', ['b.example.org']],
    'empty-entries' => 'a.example.org,,b.example.org', 'newline' => "a.example.org\nb.example.org", 'trailing-dot' => 'a.example.org.',
    'upper-every-domain' => 'A.EXAMPLE.ORG.*', 'star-inside' => 'x.*.y', 'space-inside' => 'a b.example.org', 'semicolon' => 'a.example.org;b.example.org',
    'label-63' => str_repeat('a', 63).'.example.org', 'label-64' => str_repeat('a', 64).'.example.org',
    'host-253' => implode('.', array_fill(0, 4, str_repeat('a', 62))).'.a', 'host-254' => implode('.', array_fill(0, 4, str_repeat('a', 62))).'.aa',
    'total-2048' => implode(',', array_fill(0, 128, str_repeat('a', 11).'.org')).'a', 'total-2049' => implode(',', array_fill(0, 128, str_repeat('a', 11).'.org')).'aa',
    'command' => '$(id).example.org', 'quote' => "a'.example.org", 'nul' => "a.example.org\0", 'list-with-int' => ['a.example.org', 5], 'bool' => true,
    'wildcard-and-name' => ['*.example.org', 'example.org'], 'comma-in-entry' => ['a.example.org,b.example.org'], 'tab' => "a.example.org\tb.example.org",
] as $name => $value) {
    $add("hosts-{$name}", ['type' => 'hosts'], $value);
}

// url
foreach ([
    'https' => 'https://acme.example.org/directory', 'upper-scheme' => 'HTTPS://ACME.example.org/dir', 'http' => 'http://acme.example.org/directory',
    'ftp' => 'ftp://acme.example.org/', 'scheme-only' => 'https://', 'no-host' => 'https:///path', 'space-in-host' => 'https://exa mple.org',
    'space-in-path' => 'https://example.org/a b', 'double-quote' => 'https://example.org/"', 'single-quote' => "https://example.org/'",
    'backtick' => 'https://example.org/`id`', 'backslash' => 'https://example.org/\\x', 'dot-dot' => 'https://example.org/../x', 'dot' => 'https://example.org/./x',
    'dot-dot-end' => 'https://example.org/..', 'dot-dot-query' => 'https://example.org/a/..?x', 'dot-dot-fragment' => 'https://example.org/a/.#x',
    'encoded-dots' => 'https://example.org/%2e%2e/x', 'encoded-dot-upper' => 'https://example.org/%2E', 'dots-in-name' => 'https://example.org/a..b',
    'userinfo' => 'https://user:pass@example.org/', 'ipv6' => 'https://[::1]/dir', 'ipv6-port' => 'https://[2001:db8::1]:8443/dir',
    'ipv6-unclosed' => 'https://[::1/dir', 'ipv6-zone' => 'https://[fe80::1%25eth0]/', 'ipv4' => 'https://192.0.2.1/dir', 'idn' => 'https://münchen.de/',
    'punycode' => 'https://xn--mnchen-3ya.de/', 'port-too-large' => 'https://example.org:99999/', 'port-empty' => 'https://example.org:/',
    'query-fragment' => 'https://example.org:8443/dir?x=1#frag', 'empty' => '', 'padded' => ' https://example.org/ ', 'trailing-newline' => "https://example.org/\n",
    'inner-newline' => "https://example.org/a\nb", 'length-2048' => 'https://example.org/'.str_repeat('a', 2028), 'length-2049' => 'https://example.org/'.str_repeat('a', 2029),
    'underscore-host' => 'https://exa_mple.org/', 'hyphen-host' => 'https://-example.org/', 'trailing-dot-host' => 'https://example.org./',
    'javascript' => 'javascript:alert(1)', 'angle-brackets' => 'https://example.org/<x>', 'localhost' => 'https://localhost/', 'single-label' => 'https://a',
    'del' => "https://example.org/\x7f", 'not-utf8' => "https://example.org/\xff", 'nbsp' => "https://example.org/a\u{a0}b", 'scheme-relative' => '//example.org/',
    'double-scheme' => 'https://https://example.org/', 'at-in-path' => 'https://example.org/@evil.example', 'encoded-newline' => 'https://example.org/%0a',
    'int' => 5, 'list' => ['https://example.org/'], 'bool' => true, 'tab' => "https://example.org/\ta", 'question-only' => 'https://example.org?x',
    'file' => 'file:///etc/passwd', 'data' => 'data:text/plain,x', 'upper-encoded-dots' => 'https://example.org/a/%2E%2E/b', 'semicolon-dots' => 'https://example.org/..;/x',
] as $name => $value) {
    $add("url-{$name}", ['type' => 'url'], $value);
}

// email
foreach ([
    'plain' => 'admin@example.org', 'plus' => 'a+b@example.org', 'apostrophe' => "a'b@example.org", 'localhost' => 'admin@localhost', 'idn' => 'admin@münchen.de',
    'ip-literal' => 'admin@[192.0.2.1]', 'empty' => '', 'padded' => ' admin@example.org ', 'short' => 'a@b', 'mixed-case' => 'Admin@Example.ORG',
    'trailing-newline' => "a@example.org\n", 'double-at' => 'a@@example.org', 'space' => 'a b@example.org', 'percent' => 'a%b@example.org',
    'no-at' => 'example.org', 'comma' => 'a@example.org,b@example.org', 'angle' => '<a@example.org>', 'dot-start' => '.a@example.org',
    'underscore-domain' => 'a@exa_mple.org', 'hyphen-tld' => 'a@example.-org', 'punycode' => 'a@xn--mnchen-3ya.de', 'inner-newline' => "a@example.org\nBcc: x@example.org",
] as $name => $value) {
    $add("email-{$name}", ['type' => 'email'], $value);
}

// text
foreach ([
    'plain' => 'kid_123', 'all-punctuation' => 'a.b_c~d:e+f/g=h-i', 'space' => 'a b', 'empty' => '', 'length-256' => str_repeat('a', 256), 'length-257' => str_repeat('a', 257),
    'tab' => "a\tb", 'umlaut' => 'ä', 'semicolon' => 'a;b', 'dollar' => 'a$b', 'trailing-newline' => "a\n", 'nul' => "a\0b", 'at' => 'a@b', 'comma' => 'a,b',
    'quote' => "a'b", 'backslash' => 'a\\b', 'int' => 42, 'padded' => '  kid  ', 'inner-newline' => "a\nb", 'not-utf8' => "a\xffb", 'hash' => 'a#b',
] as $name => $value) {
    $add("text-{$name}", ['type' => 'text'], $value);
}

// choice
foreach (['listed' => 'ecdsa', 'other-case' => 'RSA', 'unlisted' => 'ed25519', 'empty' => '', 'padded' => ' rsa ', 'int' => 1, 'list' => ['rsa']] as $name => $value) {
    $add("choice-values-{$name}", $keyType, $value);
}
foreach (['listed' => 'dns_cf', 'other-case' => 'DNS_HE', 'unlisted' => 'dns_route53', 'bad-key' => 'bad value', 'without-fields' => 'dns_nofields', 'empty' => ''] as $name => $value) {
    $add("choice-from-map-{$name}", $provider, $value, $dnsApis);
}
$add('choice-from-list-listed', ['type' => 'choice', 'values_from' => 'modes'], 'b', ['modes' => ['a', 'b']]);
$add('choice-from-list-unlisted', ['type' => 'choice', 'values_from' => 'modes'], 'c', ['modes' => ['a', 'b']]);
$add('choice-from-missing', ['type' => 'choice', 'values_from' => 'modes'], 'a', []);
$add('choice-from-scalar', ['type' => 'choice', 'values_from' => 'modes'], 'a', ['modes' => 'a']);
$add('choice-no-values', ['type' => 'choice'], 'a');
$add('choice-values-win-over-from', ['type' => 'choice', 'values' => ['x'], 'values_from' => 'modes'], 'a', ['modes' => ['a']]);
$add('choice-int-values', ['type' => 'choice', 'values' => [1, 2]], '1');
$add('choice-bool-values', ['type' => 'choice', 'values' => [true, false]], '1');
$add('choice-bool-values-word', ['type' => 'choice', 'values' => [true, false]], 'True');
$add('choice-float-values', ['type' => 'choice', 'values' => [1.5]], '1.5');
$add('choice-invalid-values', ['type' => 'choice', 'values' => ['bad value', '-x', 'ok', ['nested'], null]], 'ok');
$add('choice-invalid-value-chosen', ['type' => 'choice', 'values' => ['bad value', 'ok']], 'bad value');
$add('choice-leading-hyphen', ['type' => 'choice', 'values' => ['-x']], '-x');

// secret
foreach ([
    'length-8' => 'abcdefgh', 'length-7' => 'abcdefg', 'length-512' => str_repeat('a', 512), 'length-513' => str_repeat('a', 513), 'space' => 'abc def gh',
    'dollar' => 'abcd$efgh', 'empty' => '', 'all-punctuation' => 'ab+/=_-cd', 'trailing-newline' => "abcdefgh\n", 'umlaut' => 'pässwörd1', 'quote' => "abcdefg'h",
    'backslash' => 'abcdefg\\h', 'padded' => '  abcdefgh  ', 'inner-newline' => "abcdefgh\nijklmnop", 'int' => 12345678, 'dot' => 'abcdefg.h', 'not-utf8' => "abcdefg\xff",
] as $name => $value) {
    $add("secret-{$name}", ['type' => 'secret'], $value);
}

// pem
foreach ([
    'one' => $certA, 'two' => $certA."\n".$certB, 'two-blank-line' => $certA."\n\n".$certB."\n", 'crlf' => str_replace("\n", "\r\n", $certA), 'with-key' => $certA."\n".$keyBlock,
    'key-only' => $keyBlock, 'leading-text' => "CA of example\n".$certA, 'trailing-text' => $certA."\ntrailing", 'not-a-certificate' => "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----",
    'eleven' => implode("\n", array_fill(0, 11, $certA)), 'ten' => implode("\n", array_fill(0, 10, $certA)), 'empty' => '', 'whitespace' => " \n\t ", 'padded' => "\n\n".$certA."\n  ",
    'too-long' => "-----BEGIN CERTIFICATE-----\n".str_repeat('A', 65536)."\n-----END CERTIFICATE-----", 'one-line' => str_replace("\n", '', $certA), 'trusted-certificate' => str_replace('CERTIFICATE', 'TRUSTED CERTIFICATE', $certA),
    'space-in-body' => str_replace("\nMIIB", "\n MIIB", $certA), 'int' => 5, 'list' => [$certA], 'nul' => $certA."\0",
] as $name => $value) {
    $add("pem-{$name}", ['type' => 'pem'], $value);
}

// credentials: the lines
foreach ([
    'one' => 'CF_Token=abc123', 'spaces-around-equals' => 'CF_Token = abc123', 'comment-and-blank' => "# comment\nCF_Token=1\n\nCF_Email=2", 'crlf' => "CF_Token=1\r\nCF_Email=2",
    'space-in-value' => 'CF_Token=has space', 'single-quotes' => "CF_Token='quoted'", 'double-quotes' => 'CF_Token="quoted"', 'backslash' => 'CF_Token=back\\slash',
    'digit-first' => '1A=x', 'no-equals' => 'CF_Token', 'empty-value' => 'CF_Token=', 'name-64' => str_repeat('A', 64).'=x', 'name-65' => str_repeat('A', 65).'=x',
    'value-1024' => 'A='.str_repeat('x', 1024), 'value-1025' => 'A='.str_repeat('x', 1025), 'lines-50' => implode("\n", array_map(fn (int $i): string => "K{$i}=v", range(1, 50))),
    'lines-51' => implode("\n", array_map(fn (int $i): string => "K{$i}=v", range(1, 51))), 'duplicate-name' => "A=1\nA=2", 'tab' => "A=x\ty", 'umlaut' => 'A=ä',
    'not-utf8' => "A=\xff", 'command-substitution' => 'A=$(id)', 'backticks' => 'A=`id`', 'semicolon' => 'A=a;b', 'del' => "A=x\x7f", 'export' => 'export A=1',
    'trailing-comment' => 'A=1 # c', 'list' => ['A=1'], 'nul' => "A=x\0y", 'empty' => '', 'only-comment' => '# nothing', 'indented' => "  A=1  \n\tB=2", 'lone-cr' => "A=1\rB=2",
    'equals-in-value' => 'A=b=c', 'hyphen-name' => 'A-B=1', 'dot-name' => 'A.B=1', 'unicode-name' => 'Ä=1', 'nbsp-in-value' => "A=x\u{a0}y", 'line-separator' => "A=x\u{2028}B=y",
    'newline-then-key' => "A=x\nLD_PRELOAD=/tmp/x", 'int' => 5, 'pipe' => 'A=a|b', 'ampersand' => 'A=a&b', 'redirect' => 'A=a>b', 'brace' => 'A=${HOME}',
] as $name => $value) {
    $add("credentials-{$name}", ['type' => 'credentials'], $value);
}

// credentials: the names and values the selected entry takes
foreach ([
    'known' => ['CF_Token=abc', 'dns_cf'], 'unknown-name' => ["CF_Token=abc\nOther=1\nAnother=2", 'dns_cf'], 'nothing-selected' => ["CF_Token=abc\nOther=1", null],
    'unlisted-entry' => ['CF_Token=abc', 'dns_route53'], 'entry-without-fields' => ['CF_Token=abc', 'dns_nofields'], 'name-of-other-entry' => ['HE_Username=x', 'dns_cf'],
    'url-http' => ['CF_Api=http://api.example.org', 'dns_cf'], 'url-https' => ['CF_Api=https://api.example.org/v1', 'dns_cf'], 'url-empty' => ['CF_Api=', 'dns_cf'],
    'url-dot-dot' => ['CF_Api=https://api.example.org/../x', 'dns_cf'], 'text-leading-hyphen' => ['CF_Email=-bad', 'dns_cf'], 'text-address' => ['CF_Email=a@b.c,d', 'dns_cf'],
    'text-slash' => ['CF_Email=a/b', 'dns_cf'], 'text-empty' => ['CF_Email=', 'dns_cf'], 'secret-anything' => ['CF_Token=$(id);`x`|"y"', 'dns_cf'],
    'case-differs' => ['cf_token=abc', 'dns_cf'], 'selected-case-differs' => ['CF_Token=abc', 'DNS_CF'], 'text-and-url-misfit' => ["CF_Email=a b\nCF_Api=ftp://x", 'dns_cf'],
] as $name => [$value, $selected]) {
    $add("credentials-fields-{$name}", $credentials, $value, $dnsApis, $selected);
}
$add('credentials-fields-no-names-from', ['type' => 'credentials'], "Anything=1", $dnsApis, 'dns_cf');
$add('credentials-fields-list-is-missing', $credentials, "Anything=1", [], 'dns_cf');

// types and definitions this code does not know
$add('unknown-type', ['type' => 'number'], '5');
$add('missing-type', [], 'x');

return $cases;
