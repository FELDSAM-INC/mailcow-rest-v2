<?php

namespace Tests\Unit\ServiceSettings;

use App\Services\ServiceSettings\ServiceDescription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Feature 015: the description a container publishes in `PM_SERVICES` is parsed as upstream's
 * `Mailcow\ServiceSettings\Description::parse()` parses it. It comes from another container, so a
 * description of another form, too large or too deep does not exist for this API, and the service
 * name it carries is the only source of the container name the process manager is asked in.
 */
class ServiceDescriptionTest extends TestCase
{
    public function test_a_published_description_is_read(): void
    {
        $description = ServiceDescription::parse((string) json_encode([
            'service' => 'acme',
            'settings' => ['ADDITIONAL_SAN' => ['type' => 'hosts'], 'ACME_EAB_HMAC_KEY' => ['type' => 'secret'], 'ACME_KEY_TYPE' => ['type' => 'choice', 'values' => ['ecdsa', 'rsa']]],
            'secrets' => ['ACME_EAB_HMAC_KEY', 'NOT_A_SETTING', 5],
            'info' => ['dns_apis' => ['dns_cf' => ['name' => 'CloudFlare']]],
            'published' => 1797596400,
            'jobs' => ['ignored'],
        ]));

        $this->assertNotNull($description);
        $this->assertSame('acme', $description->service);
        $this->assertSame('acme-mailcow', $description->containerName());
        $this->assertSame(['ADDITIONAL_SAN', 'ACME_EAB_HMAC_KEY', 'ACME_KEY_TYPE'], array_keys($description->settings));
        $this->assertSame(['ACME_EAB_HMAC_KEY'], $description->secrets);
        $this->assertTrue($description->isSecret('ACME_EAB_HMAC_KEY'));
        $this->assertFalse($description->isSecret('ADDITIONAL_SAN'));
        $this->assertSame(['dns_apis' => ['dns_cf' => ['name' => 'CloudFlare']]], $description->info);
        $this->assertSame(1797596400, $description->published);
    }

    public function test_optional_members_have_defaults(): void
    {
        $description = ServiceDescription::parse('{"service": "demo", "settings": {}}');

        $this->assertNotNull($description);
        $this->assertSame([[], [], [], null], [$description->settings, $description->secrets, $description->info, $description->published]);
        $this->assertNull(ServiceDescription::parse('{"service": "demo", "settings": {}, "info": "text", "published": "now"}')?->published);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        $valid = ['service' => 'acme', 'settings' => ['A' => ['type' => 'bool']]];
        $json = fn (array $overrides): array => [(string) json_encode($overrides + $valid)];

        return [
            'not json' => ['{"service": "acme"'],
            'a list' => ['["acme"]'],
            'a string' => ['"acme"'],
            'no service' => [(string) json_encode(['settings' => []])],
            'service not text' => $json(['service' => ['acme']]),
            'upper case service' => $json(['service' => 'Acme']),
            'service with a slash' => $json(['service' => 'acme/../mysql']),
            'service with a space' => $json(['service' => 'acme mysql']),
            'service with a line break' => $json(['service' => "acme\n"]),
            'service starting with a hyphen' => $json(['service' => '-acme']),
            'empty service' => $json(['service' => '']),
            'the global scope' => $json(['service' => 'global']),
            'service longer than the column' => $json(['service' => str_repeat('a', 33)]),
            'no settings' => [(string) json_encode(['service' => 'acme'])],
            'settings not an object' => $json(['settings' => 'A']),
            'secrets not a list' => $json(['secrets' => 'A']),
            'lower case setting' => $json(['settings' => ['a' => ['type' => 'bool']]]),
            'setting with a hyphen' => $json(['settings' => ['A-B' => ['type' => 'bool']]]),
            'setting with a line break' => $json(['settings' => ["A\n" => ['type' => 'bool']]]),
            'definition as a type name' => $json(['settings' => ['A' => 'bool']]),
            'definition without a type' => $json(['settings' => ['A' => ['values' => ['x']]]]),
            'type not text' => $json(['settings' => ['A' => ['type' => ['bool']]]]),
            'too deep' => [str_replace('"X"', str_repeat('[', 70).str_repeat(']', 70), (string) json_encode(['info' => ['deep' => 'X']] + $valid))],
            'too large' => $json(['info' => ['padding' => str_repeat('a', ServiceDescription::MAX_BYTES)]]),
        ];
    }

    #[DataProvider('refused')]
    public function test_a_description_of_another_form_does_not_exist(string $json): void
    {
        $this->assertNull(ServiceDescription::parse($json));
    }

    public function test_the_container_name_is_never_anything_but_the_service_and_the_suffix(): void
    {
        foreach (['acme', 'a', 'dovecot-2', str_repeat('a', 32)] as $service) {
            $description = ServiceDescription::parse((string) json_encode(['service' => $service, 'settings' => [], 'container' => 'mysql-mailcow', 'containerName' => 'mysql-mailcow']));

            $this->assertNotNull($description);
            $this->assertSame($service.'-mailcow', $description->containerName());
            $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]{0,31}-mailcow$/D', $description->containerName());
        }
    }
}
