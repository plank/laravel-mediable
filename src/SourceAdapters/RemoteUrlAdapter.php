<?php
declare(strict_types=1);

namespace Plank\Mediable\SourceAdapters;

use GuzzleHttp\Psr7\Utils;
use Plank\Mediable\Exceptions\MediaUpload\ConfigurationException;
use Plank\Mediable\Helpers\Stream;
use Psr\Http\Message\StreamInterface;
use Uri\Rfc3986\Uri;

/**
 * URL Adapter.
 *
 * Adapts a string representing a URL
 */
class RemoteUrlAdapter extends StreamAdapter
{
    protected string $url;

    public function __construct(string $source)
    {
        $this->url = $source;
        try {
            $stream = $this->connect($source, config('mediable.max_remote_url_redirects'));
        } catch (\RuntimeException $e) {
            throw ConfigurationException::invalidSource(
                "Failed to connect to URL: {$e->getMessage()}",
                $e
            );
        }
        parent::__construct(
            $stream
        );
    }

    private function connect(string $url, int $maxRedirects): StreamInterface
    {
        $uri = new Uri($url);
        if (config('mediable.validate_remote_url_redirects', true)) {
            return $this->walkRedirects($uri, $maxRedirects);
        }

        // validate initial URL then blindly follow redirects (not recommended)
        [$resolved, $host] = $this->validateUrl($uri);
        $options = [
            'http' => [
                'method' => 'GET'
            ]
        ];
        return Utils::streamFor($this->openRemoteStream($resolved, $host, $options));
    }

    private function walkRedirects(Uri $uri, int $maxRedirects): StreamInterface
    {
        [$resolved, $host] = $this->validateUrl($uri);

        $options = [
            'http' => [
                'method' => 'GET',
                'max_redirects' => 0,     // Stop PHP from following Location headers
                'ignore_errors' => true,  // Keep the stream open on 3xx/4xx/5xx responses
            ],
        ];
        $handle = $this->openRemoteStream($resolved, $host, $options);
        // Inspect response headers (including the 'Location' header if redirected)
        $headers = stream_get_meta_data($handle)['wrapper_data'] ?? [];

        // extract status code
        preg_match('/HTTP\/\S+\s+(\d{3})/', $headers[0] ?? '', $matches);
        $statusCode = isset($matches[1]) ? (int)$matches[1] : null;

        // handle error codes
        if ($statusCode >= 400) {
            fclose($handle);
            throw ConfigurationException::invalidSource(
                "Failed to connect to URL: received $statusCode response code."
            );
        }

        // Handle redirect codes (301, 302, 303, 307, 308)
        if ($statusCode >= 300) {
            fclose($handle);
            // 2. Find the Location header (case-insensitive)
            $redirectUrl = null;
            foreach ($headers as $header) {
                if (stripos($header, 'Location:') === 0) {
                    $redirectUrl = trim(substr($header, 9));
                    break;
                }
            }
            if (empty($redirectUrl)) {
                throw ConfigurationException::invalidSource(
                    "Failed to connect to URL: remote URL received $statusCode response code, but no Location header."
                );
            }
            if ($maxRedirects < 1) {
                throw ConfigurationException::invalidSource(
                    'Too many redirects for a remote URL.'
                );
            }
            // Resolve relative paths if the redirect header isn't an absolute URL
            $redirectUri = $uri->resolve($redirectUrl);
            return $this->walkRedirects($redirectUri, $maxRedirects - 1);
        }

        return Utils::streamFor($handle);
    }

    /**
     * @param string $url
     * @return array{Uri, ?string} [resolved URI, extracted hostname]
     * @throws ConfigurationException
     */
    private function validateUrl(Uri $uri): array
    {
        $allowedSchemes = (array) config('mediable.allowed_remote_schemes', ['https']);
        $scheme = $uri->getScheme();
        $host = $uri->getHost();
        if (empty($host) || empty($scheme)) {
            throw ConfigurationException::invalidSource(
                'Remote URL must include a valid scheme and host.'
            );
        }

        if (!empty($allowedSchemes) && !in_array($scheme, $allowedSchemes, true)) {
            throw ConfigurationException::invalidSource(
                "Remote URL scheme '$scheme' is not allowed."
            );
        }

        $allowedHosts = (array) config('mediable.allowed_remote_hosts', []);
        if (!empty($allowedHosts)) {
            $matched = false;
            foreach ($allowedHosts as $allowedHost) {
                if (fnmatch(strtolower($allowedHost), strtolower($host))) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                throw ConfigurationException::invalidSource(
                    'Remote URL host is not in the allowlist.'
                );
            }
            return [$uri, null];
        } else {
            // If no allowed hosts are specified, automatically prevent private IPs
            return $this->validateIpForHost($uri);
        }
    }

    /**
     * @param Uri $uri
     * @return array{Uri, ?string} [resolved IP-based URI, extracted hostname]
     * @throws ConfigurationException
     */
    private function validateIpForHost(Uri $uri): array
    {
        $host = $uri->getHost();

        // dns_get_record() won't resolve hostnames from /etc/host.
        // Block common ones manually so they don't hit the
        if (in_array(strtolower($host), ['localhost', 'localhost.localdomain'], true)) {
            throw ConfigurationException::invalidSource(
                'Private IP ranges are not permitted for remote URLs.'
            );
        }

        $literalIp = trim($host, '[]');
        if (filter_var($literalIp, FILTER_VALIDATE_IP) !== false) {
            // URI host is already in IP format
            $this->validateIp($literalIp);
            return [$uri, null];
        }

        // resolve and validate all possible DNS A and AAAA records to ensure none
        // are private or reserved
        $dns = $this->resolveDnsRecords($host);
        $ip = null;
        foreach ($dns as $record) {
            $type = $record['type'] ?? null;
            if ($type === 'A' && isset($record['ip'])) {
                $this->validateIp($record['ip']);
                $ip ??= $record['ip'];
                continue;
            }
            if ($type === 'AAAA' && isset($record['ipv6'])) {
                $this->validateIp($record['ipv6']);
                $ip ??= "[{$record['ipv6']}]";
            }
        }
        if (!$ip) {
            throw ConfigurationException::invalidSource('Failed to resolve DNS for remote URL.');
        }

        return [$uri->withHost($ip), $host];
    }

    /**
     * Get the DNS A and AAAA records of a host.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function resolveDnsRecords(string $host): array
    {
        return dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        $bytes = inet_pton($ip);

        // NAT64, the last 4 bytes are an IPv4 address
        if (str_starts_with($bytes, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
            return $this->isPublicIp(inet_ntop(substr($bytes, 12)));
        }

        // PHP doesn't block these: ff00::/8, fec0::/10 and 64:ff9b:1::/48
        if ($bytes[0] === "\xff"
            || ($bytes[0] === "\xfe" && ord($bytes[1]) >= 0xc0)
            || str_starts_with($bytes, "\x00\x64\xff\x9b\x00\x01")
        ) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    private function validateIp(string $ip): void
    {
        if (!$this->isPublicIp($ip)) {
            throw ConfigurationException::invalidSource(
                'Private IP ranges are not permitted for remote URLs.'
            );
        }
    }

    private function openRemoteStream(Uri $uri, ?string $host, array $options)
    {
        $timeout = config('mediable.remote_url_timeout');
        if ($timeout !== null) {
            $options['http']['timeout'] = (float) $timeout;
        }

        if ($host) {
            // connect to IP directly, with hostname in a header
            $port = $uri->getPort();
            $scheme = $uri->getScheme();
            // non-standard ports must be appended to the host header
            $isDefaultPort = !$port
                || ($scheme === 'https' && $port === 443)
                || ($scheme === 'http' && $port === 80);
            $hostHeader = $isDefaultPort ? $host : "$host:$port";
            $options['http']['header'] = "Host: $hostHeader\r\n";

            // validate HTTPS against the hostname, not the raw IP
            if ($scheme === 'https') {
                $options['ssl'] = [
                    'peer_name' => $host,
                    'SNI_enabled' => true,
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ];
            }
        }
        $context = stream_context_create($options);
        $handle = Stream::tryFopen($uri->toString(), 'rb', false, $context);

        if (!$handle) {
            throw ConfigurationException::invalidSource(
                "Failed to connect to URL: failed to connect to remote resource."
            );
        }

        return $handle;
    }

    /**
     * {@inheritdoc}
     */
    public function path(): ?string
    {
        return $this->url;
    }

    /**
     * {@inheritdoc}
     */
    public function filename(): ?string
    {
        return pathinfo(
            parse_url($this->url, PHP_URL_PATH),
            PATHINFO_FILENAME
        ) ?: null;
    }

    /**
     * {@inheritdoc}
     */
    public function extension(): ?string
    {
        return pathinfo(
            parse_url($this->url, PHP_URL_PATH),
            PATHINFO_EXTENSION
        ) ?: null;
    }
}
