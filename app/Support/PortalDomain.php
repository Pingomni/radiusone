<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * Settings → Address & SSL: the portal's own address and its certificate. The portal only leaves a request in
 * /var/lib/radiusone/portal-domain; radiusone-portal-domain.path starts ops/radiusone-portal-domain as root, which
 * checks it again, gets or installs the certificate, changes the nginx site and APP_URL, and puts everything back if
 * the portal does not answer on the new address. Its progress is in /var/lib/radiusone/portal-domain-status.
 */
final class PortalDomain
{
    /** A helper that said nothing for this long is gone. */
    private const STALE_SECONDS = 900;

    /** Tests point these at a temporary directory. */
    public static ?string $requestDir = null;

    public static ?string $statusDir = null;

    /** Where the certificate in use is read from; tests turn it off with ''. */
    public static string $endpoint = '127.0.0.1:443';

    private static function requestDir(): string
    {
        return self::$requestDir ?? Paths::data('portal-domain');
    }

    private static function statusDir(): string
    {
        return self::$statusDir ?? Paths::data('portal-domain-status');
    }

    public static function host(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    /** Why the address cannot be changed from the portal; '' when it can. */
    public static function problem(): string
    {
        if (!is_dir(self::requestDir()) || !is_writable(self::requestDir())) {
            return 'Not set up on this server yet. Run sudo radiusone-update once on it.';
        }
        $host = self::readJson('host.json');
        if (empty($host['supported'])) {
            return 'This server is set up differently, so its address cannot be changed from here. ' . (is_string($host['reason'] ?? null) ? $host['reason'] : '');
        }

        return '';
    }

    /** @return array{state:string,message:string,host:string} state none, running, done or failed */
    public static function status(): array
    {
        $saved = self::readJson('status.json');
        $state = in_array($saved['state'] ?? '', ['running', 'done', 'failed'], true) ? (string) $saved['state'] : 'none';
        $message = is_string($saved['message'] ?? null) ? $saved['message'] : '';
        $host = is_string($saved['host'] ?? null) ? $saved['host'] : '';
        if (is_file(self::requestDir() . '/request')) {
            return ['state' => 'running', 'message' => 'Waiting for the server to start.', 'host' => $host];
        }
        if ($state === 'running' && (int) ($saved['at'] ?? 0) < time() - self::STALE_SECONDS) {
            return ['state' => 'failed', 'message' => 'The change stopped without a result. See journalctl -u radiusone-portal-domain on the server.', 'host' => $host];
        }

        return ['state' => $state, 'message' => $message, 'host' => $host];
    }

    /**
     * The certificate nginx serves for the portal's address now.
     *
     * @return array{issuer:string,expires:string,days:int,covers:bool}|null
     */
    public static function certificate(): ?array
    {
        $host = self::host();
        if (self::$endpoint === '' || $host === '') {
            return null;
        }
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $socket = @stream_socket_client('ssl://' . self::$endpoint, $code, $error, 3, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            return null;
        }
        $peer = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        $cert = $peer ? openssl_x509_parse($peer) : false;
        if (!$cert) {
            return null;
        }
        $issuer = $cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? '';
        $issuer = is_array($issuer) ? (string) reset($issuer) : (string) $issuer;
        $until = (int) $cert['validTo_time_t'];

        return [
            'issuer' => ($cert['issuer'] ?? null) === ($cert['subject'] ?? null) ? 'Self-signed' : $issuer,
            'expires' => date('Y-m-d', $until),
            'days' => (int) floor(($until - time()) / 86400),
            'covers' => self::covers((string) ($cert['extensions']['subjectAltName'] ?? ''), $host),
        ];
    }

    private static function covers(string $names, string $host): bool
    {
        foreach (explode(',', strtolower($names)) as $entry) {
            $name = preg_replace('/^(dns|ip address):/', '', trim($entry));
            if ($name === $host || (str_starts_with((string) $name, '*.') && substr((string) strstr($host, '.'), 1) === substr((string) $name, 2))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return string the address asked for
     */
    public static function request(array $input): string
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $host = strtolower($text('host'));
        if (!preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)) {
            throw new InvalidArgumentException('Address: enter a domain name such as radius.example.com, without https://.');
        }
        if (PayPage::isPayHost($host)) {
            throw new InvalidArgumentException('Address: the pay page uses this name; the portal needs its own.');
        }
        $request = ['host' => $host, 'method' => $text('method'), 'redirect' => !empty($input['redirect'])];
        if ($request['method'] === 'own') {
            $request['certificate'] = $text('certificate');
            $request['key'] = $text('key');
            if (strlen($request['certificate']) > 100000 || strlen($request['key']) > 20000) {
                throw new InvalidArgumentException('The certificate or key is too long.');
            }
            $cert = $request['certificate'] === '' ? false : @openssl_x509_read($request['certificate']);
            if (!$cert) {
                throw new InvalidArgumentException('Certificate: paste it in PEM form, the server certificate first.');
            }
            $key = $request['key'] === '' ? false : @openssl_pkey_get_private($request['key'], '');
            if (!$key || !openssl_x509_check_private_key($cert, $key)) {
                throw new InvalidArgumentException('Private key: paste the certificate\'s own key in PEM form, without a passphrase.');
            }
            $parsed = openssl_x509_parse($cert);
            if (!$parsed || (int) $parsed['validTo_time_t'] <= time()) {
                throw new InvalidArgumentException('Certificate: it has expired.');
            }
            if (!self::covers((string) ($parsed['extensions']['subjectAltName'] ?? ''), $host)) {
                throw new InvalidArgumentException('Certificate: it is not for ' . $host . '.');
            }
        } elseif ($request['method'] !== 'letsencrypt') {
            throw new InvalidArgumentException('Choose where the certificate comes from.');
        }
        $problem = self::problem();
        if ($problem !== '') {
            throw new RuntimeException($problem);
        }
        if (self::status()['state'] === 'running') {
            throw new InvalidArgumentException('A change is already running.');
        }
        // It may hold a private key: readable by the web user and root only, and removed as soon as root has read it.
        $file = self::requestDir() . '/request';
        $body = json_encode($request, JSON_THROW_ON_ERROR);
        @unlink($file . '.new');
        $mask = umask(0077);
        $written = @file_put_contents($file . '.new', $body);
        umask($mask);
        if ($written !== strlen($body) || !@rename($file . '.new', $file)) {
            @unlink($file . '.new');
            throw new RuntimeException('The request could not be written in ' . self::requestDir() . '.');
        }

        return $host;
    }

    /** @return array<string, mixed> */
    private static function readJson(string $file): array
    {
        $path = self::statusDir() . '/' . $file;
        $data = is_readable($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }
}
