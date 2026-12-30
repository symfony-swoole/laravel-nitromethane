<?php

declare(strict_types=1);

namespace Nitromethane\Pool;

/**
 * Which mail transports and disks are pooled, and the pool each configuration of one belongs to.
 *
 * A client is only handed to a coroutine that would have built the very same one: the pool's name carries a
 * fingerprint of the configuration, so an application that configures a mailer or a disk for each tenant never
 * sends one tenant's mail, or file, through another's connection. Every configuration would keep a pool of its own
 * for the worker's life, so past LIMIT of them for one mailer or disk, further ones are not pooled.
 */
final class SharedClients
{
    private const int LIMIT = 32;

    /**
     * @var list<string>
     */
    private static array $mailTransports = ['smtp', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend'];

    /**
     * @var list<string>
     */
    private static array $diskDrivers = ['s3', 'ftp', 'sftp'];

    /**
     * The configurations seen, by "kind.name" and fingerprint. They are kept so that an object in one stays alive:
     * its id is part of the fingerprint.
     *
     * @var array<string, array<string, array<array-key, mixed>>>
     */
    private static array $seen = [];

    /**
     * @param array{mail_transports?: list<string>, disk_drivers?: list<string>} $config config/nitro.php's "pools"
     */
    public static function configure(array $config): void
    {
        self::$mailTransports = $config['mail_transports'] ?? self::$mailTransports;
        self::$diskDrivers = $config['disk_drivers'] ?? self::$diskDrivers;
    }

    public static function poolsMail(string $transport): bool
    {
        return in_array($transport, self::$mailTransports, true);
    }

    public static function poolsDisk(string $driver): bool
    {
        return in_array($driver, self::$diskDrivers, true);
    }

    /**
     * The name of the pool for this configuration, such as "mail.smtp.0f3a…", or null when it is not to be pooled.
     *
     * @param array<array-key, mixed> $config everything the client is built from
     */
    public static function poolName(string $kind, string $name, array $config): ?string
    {
        $comparable = $config;
        array_walk_recursive($comparable, static function (mixed &$value): void {
            if (is_object($value)) {
                $value = [$value::class, spl_object_id($value)];
            } elseif (is_resource($value)) {
                $value = get_resource_id($value);
            }
        });
        $fingerprint = hash('xxh128', serialize($comparable));
        $owner = $kind . '.' . $name;

        if (!isset(self::$seen[$owner][$fingerprint])) {
            if (count(self::$seen[$owner] ?? []) >= self::LIMIT) {
                return null;
            }

            self::$seen[$owner][$fingerprint] = $config;
        }

        return $owner . '.' . $fingerprint;
    }

    public static function reset(): void
    {
        self::$mailTransports = ['smtp', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend'];
        self::$diskDrivers = ['s3', 'ftp', 'sftp'];
        self::$seen = [];
    }
}
