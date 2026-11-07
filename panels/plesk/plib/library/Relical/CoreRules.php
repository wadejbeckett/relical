<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * The core's own validation rules, mirrored so the extension can leave out
 * (and report) an entry the core would refuse, instead of handing the core
 * an inventory it refuses or skips. Every check here must be at least as
 * strict as the core's.
 *
 * Source: core/internal/config/config.go (ValidDomain, CleanAbs, Under,
 * ValidSftpHost, ValidSftpUser, plainComponents, reservedComponents and the
 * escrow recipients' age.ParseX25519Recipient) and
 * core/internal/inventory/inventory.go (sysUserRE, dbNameRE, dbTypeRE, idRE,
 * guidRE, panelIDRE, loginRE, reservedDatabases, isWebspaceOf, and the
 * rule that an archived domain is one of its subscription's mail
 * domains), including the 29 October 2026 change that lets a system user
 * contain ".".
 *
 * tests/fixtures/core-rules.json lists the cases both sides must accept or
 * refuse; CoreRulesTest runs them here, and the core's tests are meant to
 * read the same file.
 */
final class CoreRules
{
    public const DOMAIN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D';
    public const SYS_USER = '/^[a-z_][a-z0-9_.-]{0,31}$/D';
    /** Never a leading "-" or "$": mysqldump would read an option. */
    public const DB_NAME = '/^[A-Za-z0-9_][A-Za-z0-9_$-]{0,63}$/D';

    /**
     * MySQL's and Plesk's own databases, compared case-insensitively; any
     * name starting with RESERVED_DB_PREFIX is reserved too.
     *
     * @var list<string>
     */
    public const RESERVED_DB = [
        'mysql', 'information_schema', 'performance_schema', 'sys',
        'psa', 'apsc', 'horde', 'roundcubemail', 'atmail', 'sitebuilder5',
    ];
    public const RESERVED_DB_PREFIX = 'phpmyadmin';
    public const DB_TYPE = '/^[a-z0-9]{1,16}$/D';
    public const ID = '/^[A-Za-z0-9_-]{1,64}$/D';
    /** A domain GUID (archive.domains[].guid, domains_off, skipped[].guids): lower case, as Plesk prints it. */
    public const GUID = '/^[0-9a-f][0-9a-f-]{7,63}$/D';
    /** A Plesk object id (archive.domains[].id, owner.id): no leading 0. */
    public const PANEL_ID = '/^[1-9][0-9]{0,9}$/D';
    /** owner.login, the panel account's login. */
    public const LOGIN = '/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$/D';
    /** @var list<string> owner.type */
    public const OWNER_TYPES = ['admin', 'reseller', 'customer'];

    /**
     * config.ValidSftpHost: lower-case labels of letters, digits and inner
     * hyphens (an IPv4 literal matches too). No trailing dot, no label that
     * starts or ends with "-", nothing ssh could read as an option.
     */
    public const SFTP_HOST = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/D';
    /** config.ValidSftpUser; ConfigWriter::user() is stricter (no "."). */
    public const SFTP_USER = '/^[a-z0-9_][a-z0-9_.-]{0,63}$/D';

    /**
     * Path components no repository may have (config.Validate): an
     * expansion of the repository could otherwise reach an archive
     * repository or the key escrow.
     *
     * @var list<string>
     */
    public const RESERVED_COMPONENTS = ['_archive', '_escrow'];

    /** config.MaxEscrowRecipients. */
    public const MAX_ESCROW_RECIPIENTS = 10;

    private const BECH32_CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    private const BECH32_GENERATOR = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];

    public static function validSftpHost(string $host): bool
    {
        return preg_match(self::SFTP_HOST, $host) === 1;
    }

    public static function validSftpUser(string $user): bool
    {
        return preg_match(self::SFTP_USER, $user) === 1;
    }

    /**
     * The path rule of every repository (config.plainComponents and the
     * reserved components): no empty, ".", ".." or reserved component.
     * Leading slashes (an absolute path) and one trailing slash are allowed.
     */
    public static function plainRepositoryPath(string $path): bool
    {
        $inner = ltrim($path, '/');
        if (str_ends_with($inner, '/')) {
            $inner = substr($inner, 0, -1);
        }
        if ($inner === '') {
            return true;
        }
        foreach (explode('/', $inner) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || in_array($part, self::RESERVED_COMPONENTS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * age.ParseX25519Recipient, at least as strict: lower-case "age1"
     * followed by the bech32 encoding of a 32-byte key, with a valid
     * checksum and zero padding bits. (The core also takes an all
     * upper-case string as bech32, but then its type is "AGE" and it
     * refuses it, so lower case is the only form either side accepts.)
     */
    public static function validAgeRecipient(string $recipient): bool
    {
        if (preg_match('/^age1[' . self::BECH32_CHARSET . ']{58}$/D', $recipient) !== 1) {
            return false;
        }
        $data = [];
        foreach (str_split(substr($recipient, 4)) as $char) {
            $data[] = (int) strpos(self::BECH32_CHARSET, $char);
        }
        if (self::bech32Polymod(array_merge(self::bech32HrpExpand('age'), $data)) !== 1) {
            return false;
        }
        // 52 groups of 5 bits hold the 256 bits of the key and 4 bits of
        // padding, which must be zero (age's convertBits without padding).
        $acc = 0;
        $bits = 0;
        $bytes = 0;
        foreach (array_slice($data, 0, -6) as $value) {
            $acc = (($acc << 5) | $value) & 0xfff;
            $bits += 5;
            while ($bits >= 8) {
                $bits -= 8;
                $bytes++;
            }
        }

        return $bytes === 32 && $bits < 5 && ($acc & ((1 << $bits) - 1)) === 0;
    }

    /** @param list<int> $values */
    private static function bech32Polymod(array $values): int
    {
        $chk = 1;
        foreach ($values as $value) {
            $top = $chk >> 25;
            $chk = (($chk & 0x1ffffff) << 5) ^ $value;
            foreach (self::BECH32_GENERATOR as $i => $generator) {
                if ((($top >> $i) & 1) === 1) {
                    $chk ^= $generator;
                }
            }
        }

        return $chk;
    }

    /** @return list<int> */
    private static function bech32HrpExpand(string $hrp): array
    {
        $high = [];
        $low = [];
        foreach (str_split($hrp) as $char) {
            $high[] = ord($char) >> 5;
            $low[] = ord($char) & 31;
        }

        return array_merge($high, [0], $low);
    }

    /** config.ValidDomain: lower-case punycode, at least one dot. */
    public static function validDomain(string $name): bool
    {
        return strlen($name) <= 253 && preg_match(self::DOMAIN, $name) === 1;
    }

    public static function validSysUser(string $user): bool
    {
        return preg_match(self::SYS_USER, $user) === 1;
    }

    /** The name's characters only; see validDatabase() for the full rule. */
    public static function validDbName(string $name): bool
    {
        return preg_match(self::DB_NAME, $name) === 1;
    }

    /** inventory.reservedDB: a server or panel database, never a subscription's. */
    public static function reservedDb(string $name): bool
    {
        $lower = strtolower($name);

        return in_array($lower, self::RESERVED_DB, true) || str_starts_with($lower, self::RESERVED_DB_PREFIX);
    }

    /** inventory.ValidDatabaseName: valid characters and not reserved. */
    public static function validDatabase(string $name): bool
    {
        return self::validDbName($name) && !self::reservedDb($name);
    }

    public static function validDbType(string $type): bool
    {
        return preg_match(self::DB_TYPE, $type) === 1;
    }

    public static function validId(string $id): bool
    {
        return preg_match(self::ID, $id) === 1;
    }

    public static function validGuid(string $guid): bool
    {
        return preg_match(self::GUID, $guid) === 1;
    }

    public static function validPanelId(string $id): bool
    {
        return preg_match(self::PANEL_ID, $id) === 1;
    }

    public static function validLogin(string $login): bool
    {
        return preg_match(self::LOGIN, $login) === 1;
    }

    /**
     * An archived domain must be one of its subscription's mail domains
     * (exactly, as the core compares them).
     *
     * @param list<string> $mailDomains
     */
    public static function archiveDomainName(string $name, array $mailDomains): bool
    {
        return in_array($name, $mailDomains, true);
    }

    /**
     * config.CleanAbs: absolute and equal to Go's filepath.Clean of itself
     * (no "//", no trailing "/", no "." or ".." segments).
     */
    public static function cleanAbs(string $path): bool
    {
        if ($path === '/') {
            return true;
        }
        if ($path === '' || $path[0] !== '/' || str_ends_with($path, '/') || str_contains($path, "\0")) {
            return false;
        }
        foreach (explode('/', substr($path, 1)) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * inventory.isWebspaceOf: the home is exactly <files root>/<name> for one
     * of the roots.
     *
     * @param list<string> $roots
     */
    public static function webspaceOf(string $home, string $name, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($home === $root . '/' . $name) {
                return true;
            }
        }

        return false;
    }
}
