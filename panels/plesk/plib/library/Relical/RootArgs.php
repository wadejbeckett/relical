<?php

declare(strict_types=1);

namespace Noiz\Relical;

use InvalidArgumentException;

/**
 * How a root script's arguments cross Plesk's mod_wrapper.
 *
 * The screens run every root script through mod_wrapper (the
 * relical-root link, Paths::rootCommand()), which refuses any argument
 * holding a byte that is not printable ASCII ("Command line argument
 * number N contains unprintable characters"), whatever the locale. So a
 * mail folder or a path with an umlaut never reached the script. An
 * argument that is not printable ASCII is therefore sent as MARKER and its
 * bytes in base64url (RFC 4648 section 5, no padding), and the script
 * decodes it before its own validation (Command::scriptArgs or
 * Command::parse), which then applies to the decoded value in full.
 *
 * No real value can be mistaken for an encoded one: every value the
 * scripts accept is refused when it starts with "-" (Command::flags,
 * Command::folder, Command::path), and MARKER does. Only free text is ever
 * encoded: an encoded value must decode to valid UTF-8 that is not
 * printable ASCII, holds no control character and is at most MAX_BYTES
 * long, and must be written exactly as encode() writes it.
 */
final class RootArgs
{
    public const MARKER = '-b64:';

    /** The longest value the scripts accept (Command::path). */
    public const MAX_BYTES = 4096;

    /**
     * @param list<string> $args
     * @return list<string> each argument as it is, or encoded when it is not printable ASCII
     */
    public static function encode(array $args): array
    {
        return array_map(
            static fn (string $arg): string => self::printable($arg) ? $arg : self::MARKER . self::base64url($arg),
            array_values(array_map('strval', $args))
        );
    }

    /**
     * @param list<string> $args a root script's arguments, as it received them
     * @return list<string> the arguments with each encoded one decoded
     * @throws InvalidArgumentException for an encoding that encode() would not have written
     */
    public static function decode(array $args): array
    {
        $out = [];
        foreach (array_values(array_map('strval', $args)) as $i => $arg) {
            $out[] = str_starts_with($arg, self::MARKER) ? self::decodeOne(substr($arg, strlen(self::MARKER)), $i + 1) : $arg;
        }

        return $out;
    }

    private static function decodeOne(string $payload, int $n): string
    {
        $refused = static fn (string $why): InvalidArgumentException
            => new InvalidArgumentException(sprintf('argument %d is not a valid encoded value: %s', $n, $why));
        if ($payload === '' || strlen($payload) > (int) ceil(self::MAX_BYTES * 4 / 3) + 4) {
            throw $refused('empty or too long');
        }
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $payload) !== 1) {
            throw $refused('not base64url');
        }
        $value = base64_decode(strtr($payload, '-_', '+/'), true);
        if ($value === false || self::base64url($value) !== $payload) {
            throw $refused('not written as the screens write it');
        }
        if (strlen($value) > self::MAX_BYTES) {
            throw $refused(sprintf('longer than %d bytes', self::MAX_BYTES));
        }
        if (preg_match('//u', $value) !== 1) {
            throw $refused('not UTF-8');
        }
        if (preg_match('/\p{Cc}/u', $value) === 1) {
            throw $refused('a control character');
        }
        if (self::printable($value)) {
            throw $refused('plain text is never encoded');
        }

        return $value;
    }

    private static function printable(string $value): bool
    {
        return preg_match('/^[\x20-\x7e]*$/D', $value) === 1;
    }

    private static function base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
