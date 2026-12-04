<?php

declare(strict_types=1);

namespace App\Support\Olt;

use App\Support\App;
use App\Support\Db;
use App\Support\Secrets;
use App\Support\Snmp;
use Illuminate\Support\Facades\DB as Database;
use RuntimeException;
use Throwable;

/**
 * The portal's SNMP trap receiver (radiusone-olt-traps.service, UDP 2162 by default). An OLT that is told to send its
 * traps here says at once when an ONU goes offline or comes back; the portal then reads that OLT's ONU list right away
 * instead of at the next five-minute read, so the list and the PON outage alert follow within seconds.
 *
 * A trap is only a signal to read: nothing in it is believed or stored, and nothing is sent back. It is accepted from an
 * OLT's own address, or (an OLT behind NAT) when it carries that OLT's read community. SNMP v1 and v2c traps only.
 */
final class OltTraps
{
    public const PORT = 2162;

    /** After the first trap of a burst the OLT is given this long to finish changing, then it is read once. */
    public static int $settleSeconds = 3;

    /** An OLT that keeps sending traps is read at most this often. */
    public static int $everySeconds = 20;

    public static function port(): int
    {
        $port = (int) App::env('OLT_TRAP_PORT', self::PORT);
        return $port >= 1 && $port <= 65535 ? $port : self::PORT;
    }

    /**
     * The community of an SNMP v1 or v2c trap or inform, or null for anything else.
     */
    public static function community(string $packet): ?string
    {
        try {
            $o = 0;
            [$tag, $message] = Snmp::readTlv($packet, $o);
            $m = 0;
            $version = Snmp::decodeInt(Snmp::readTlv($message, $m)[1]);
            $community = Snmp::readTlv($message, $m)[1];
            [$pdu] = Snmp::readTlv($message, $m);
            // v1 trap, v2c trap, inform.
            return $tag === 0x30 && in_array($version, [0, 1], true) && in_array($pdu, [0xA4, 0xA7, 0xA6], true) ? $community : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Which OLT a packet is from, if it is a trap from one the portal reads.
     *
     * @return ?int the OLT's id
     */
    public static function from(string $packet, string $ip): ?int
    {
        $community = self::community($packet);
        if ($community === null) {
            return null;
        }
        $matched = null;
        foreach (Db::select('SELECT id,host,snmp_version,snmp_community FROM olts WHERE enabled=1 ORDER BY id') as $olt) {
            if ($olt['host'] === $ip) {
                return (int) $olt['id'];
            }
            if ($community !== '' && $olt['snmp_version'] !== '3' && hash_equals(Secrets::reveal($olt['snmp_community'] ?? ''), $community)) {
                $matched ??= (int) $olt['id'];
            }
        }
        return $matched;
    }

    /** Reads the OLT's ONU list now, or leaves it to the poller when that is reading at this moment. */
    public static function readNow(int $oltId): bool
    {
        $olt = Olts::find($oltId);
        if ($olt === null || !$olt['enabled']) {
            return false;
        }
        $lock = 'radiusone:poll-olts:' . substr(hash('sha256', (string) Db::value('SELECT DATABASE()')), 0, 30);
        if ((int) Db::value('SELECT GET_LOCK(?,0)', [$lock]) !== 1) {
            Db::exec('UPDATE olts SET sync_requested_at=NOW() WHERE id=?', [$oltId]);
            return false;
        }
        try {
            return OltSync::readList($olt);
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * Listens until $continue says stop.
     *
     * @param  resource  $socket  a bound UDP socket
     * @param  callable(): bool  $continue
     */
    public static function serve($socket, callable $continue): void
    {
        $pending = [];
        $lastRead = [];
        $lastDb = time();
        while ($continue()) {
            $read = [$socket];
            $none = null;
            $ready = @stream_select($read, $none, $none, 1);
            try {
                // A connection left idle for hours is closed by the database: a fresh one is taken.
                if (($ready || $pending) && time() - $lastDb > 300) {
                    Database::reconnect();
                }
                if ($ready) {
                    $packet = (string) stream_socket_recvfrom($socket, 65535, 0, $peer);
                    $ip = (string) preg_replace('/^\[?(.*?)\]?:\d+$/', '$1', (string) $peer);
                    $oltId = self::from($packet, $ip);
                    $lastDb = time();
                    if ($oltId !== null) {
                        $pending[$oltId] ??= time();
                        Db::exec('UPDATE olts SET last_trap_at=NOW() WHERE id=? AND (last_trap_at IS NULL OR last_trap_at<NOW()-INTERVAL 10 SECOND)', [$oltId]);
                    }
                }
                foreach ($pending as $oltId => $since) {
                    if (time() - $since >= self::$settleSeconds && time() - ($lastRead[$oltId] ?? 0) >= self::$everySeconds) {
                        unset($pending[$oltId]);
                        $lastRead[$oltId] = time();
                        $lastDb = time();
                        self::readNow($oltId);
                    }
                }
            } catch (Throwable $e) {
                // One bad packet or a database hiccup must not stop the service.
                report($e);
                $pending = [];
            }
        }
    }

    /** @return resource */
    public static function listen(int $port, string $address = '0.0.0.0')
    {
        $socket = @stream_socket_server('udp://' . $address . ':' . $port, $errno, $error, STREAM_SERVER_BIND);
        if (!$socket) {
            throw new RuntimeException('Cannot listen for SNMP traps on UDP ' . $port . ': ' . $error);
        }
        return $socket;
    }
}
