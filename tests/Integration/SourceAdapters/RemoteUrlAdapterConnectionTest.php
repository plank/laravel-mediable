<?php

namespace Plank\Mediable\Tests\Integration\SourceAdapters;

use PHPUnit\Framework\Attributes\DataProvider;
use Plank\Mediable\Exceptions\MediaUpload\ConfigurationException;
use Plank\Mediable\Tests\Mocks\FakeDnsRemoteUrlAdapter;
use Plank\Mediable\Tests\Mocks\RecordingStreamWrapper;
use Plank\Mediable\Tests\TestCase;

class RemoteUrlAdapterConnectionTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        config()->set('mediable.allowed_remote_hosts', []);
        config()->set('mediable.allowed_remote_schemes', ['https', 'http']);
        // the fake stream has no headers
        config()->set('mediable.validate_remote_url_redirects', false);
        RecordingStreamWrapper::register();
    }

    public function tearDown(): void
    {
        RecordingStreamWrapper::restore();
        FakeDnsRemoteUrlAdapter::$records = [];
        parent::tearDown();
    }

    public function test_it_connects_to_ipv6_only_hosts(): void
    {
        $request = $this->request(
            'https://example.com/image.jpg',
            [['type' => 'AAAA', 'ipv6' => '2606:4700:4700::1111']]
        );

        $this->assertConnectedTo('2606:4700:4700::1111', $request['url']);
        $this->assertSame("Host: example.com\r\n", $request['options']['http']['header']);
        $this->assertSame('example.com', $request['options']['ssl']['peer_name']);
    }

    public function test_it_connects_to_ipv6_literals(): void
    {
        $request = $this->request('https://[2606:4700:4700::1111]/image.jpg', []);

        $this->assertConnectedTo('2606:4700:4700::1111', $request['url']);
    }

    public function test_it_connects_to_public_hosts_behind_nat64(): void
    {
        // this is 8.8.8.8
        $request = $this->request(
            'https://example.com/image.jpg',
            [['type' => 'AAAA', 'ipv6' => '64:ff9b::808:808']]
        );

        $this->assertConnectedTo('64:ff9b::808:808', $request['url']);
    }

    public function test_it_preserves_custom_ports(): void
    {
        $request = $this->request(
            'https://example.com:8443/image.jpg',
            [['type' => 'A', 'ip' => '93.184.216.34']]
        );

        $this->assertSame('https://93.184.216.34:8443/image.jpg', $request['url']);
        $this->assertSame("Host: example.com:8443\r\n", $request['options']['http']['header']);
    }

    public function test_it_verifies_certificates_against_the_hostname_without_the_port(): void
    {
        $request = $this->request(
            'https://example.com:8443/image.jpg',
            [['type' => 'A', 'ip' => '93.184.216.34']]
        );

        $this->assertSame('example.com', $request['options']['ssl']['peer_name']);
    }

    public static function nonPublicIpv6Provider(): array
    {
        return [
            'loopback' => ['::1'],
            'unique local' => ['fc00::1'],
            'link local' => ['fe80::1'],
            'site local' => ['fec0::1'],
            'multicast' => ['ff02::1'],
            'IPv4-mapped loopback' => ['::ffff:127.0.0.1'],
            'NAT64 loopback' => ['64:ff9b::7f00:1'],
            'NAT64 cloud metadata' => ['64:ff9b::a9fe:a9fe'],
            'NAT64 local use' => ['64:ff9b:1::1'],
            '6to4 loopback' => ['2002:7f00:1::'],
        ];
    }

    #[DataProvider('nonPublicIpv6Provider')]
    public function test_it_rejects_hosts_resolving_to_non_public_ipv6(string $ip): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Private IP ranges are not permitted for remote URLs.');

        $this->request('https://example.com/image.jpg', [['type' => 'AAAA', 'ipv6' => $ip]]);
    }

    #[DataProvider('nonPublicIpv6Provider')]
    public function test_it_rejects_non_public_ipv6_literals(string $ip): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Private IP ranges are not permitted for remote URLs.');

        $this->request("https://[$ip]/image.jpg", []);
    }

    /**
     * @param list<array<string, string>> $records
     * @return array{url: string, options: array<string, array<string, mixed>>}
     */
    private function request(string $url, array $records): array
    {
        FakeDnsRemoteUrlAdapter::$records = $records;
        new FakeDnsRemoteUrlAdapter($url);
        $this->assertCount(1, RecordingStreamWrapper::$requests);

        return RecordingStreamWrapper::$requests[0];
    }

    private function assertConnectedTo(string $ip, string $url): void
    {
        $host = trim((string)parse_url($url, PHP_URL_HOST), '[]');
        $this->assertSame(inet_pton($ip), inet_pton($host));
    }
}
