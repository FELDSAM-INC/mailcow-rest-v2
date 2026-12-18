<?php

namespace Tests\Unit\Clients;

use App\Clients\PublicAddress\HttpPublicAddressLookup;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Feature 011 T100 (research R11): mailcow's IP check service, both families in parallel.
 */
class HttpPublicAddressLookupTest extends TestCase
{
    public function test_both_families_are_asked_with_the_timeouts(): void
    {
        $options = [];
        Http::fake(function (Request $request, array $o) use (&$options) {
            $options[$request->url()] = $o;

            return Http::response(str_contains($request->url(), 'ipv4') ? "198.51.100.7\n" : '2001:db8::7');
        });

        $this->assertSame(['ipv4' => '198.51.100.7', 'ipv6' => '2001:db8::7'], (new HttpPublicAddressLookup)->lookup());

        Http::assertSent(fn (Request $r): bool => $r->url() === 'http://ipv4.mailcow.email');
        Http::assertSent(fn (Request $r): bool => $r->url() === 'http://ipv6.mailcow.email');
        $this->assertEquals(10, $options['http://ipv4.mailcow.email']['connect_timeout']);
        $this->assertEquals(15, $options['http://ipv6.mailcow.email']['timeout']);
    }

    /**
     * The check service is asked over plain HTTP, as mailcow asks it. Whoever answers in its place
     * must not be able to send the API to an address of its choice: a redirect is not followed,
     * as legacy's request does not follow one, and the address is unknown.
     */
    public function test_a_redirect_from_the_check_service_is_not_followed(): void
    {
        $sent = [];
        Http::fake(function (Request $request, array $options) use (&$sent) {
            $sent[$request->url()] = $options;

            return match (true) {
                str_contains($request->url(), 'ipv4.mailcow.email') => Http::response('', 302, ['Location' => 'http://rspamd:11334/stat']),
                str_contains($request->url(), 'ipv6.mailcow.email') => Http::response('', 301, ['Location' => 'http://ipv4.mailcow.email/again']),
                default => Http::response('198.51.100.99'),
            };
        });

        $this->assertSame(['ipv4' => null, 'ipv6' => null], (new HttpPublicAddressLookup)->lookup());

        $this->assertSame(['http://ipv4.mailcow.email', 'http://ipv6.mailcow.email'], array_keys($sent));
        foreach ($sent as $options) {
            $this->assertFalse($options['allow_redirects']);
        }
    }

    public function test_invalid_or_failed_answers_are_null(): void
    {
        Http::fake([
            'ipv4.mailcow.email*' => Http::response('2001:db8::1'),
            'ipv6.mailcow.email*' => Http::response('', 502),
        ]);

        $this->assertSame(['ipv4' => null, 'ipv6' => null], (new HttpPublicAddressLookup)->lookup());
    }

    public function test_a_connection_failure_of_one_family_keeps_the_other(): void
    {
        Http::fake(fn (Request $request) => str_contains($request->url(), 'ipv6') ? Http::failedConnection('timed out') : Http::response('198.51.100.7'));

        $this->assertSame(['ipv4' => '198.51.100.7', 'ipv6' => null], (new HttpPublicAddressLookup)->lookup());
    }
}
