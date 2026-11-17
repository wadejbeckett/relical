<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\Command;
use Noiz\Relical\Paths;
use Noiz\Relical\RootArgs;
use PHPUnit\Framework\TestCase;

/**
 * Plesk's setuid mod_wrapper, through which the screens run every root
 * script, refuses any argument holding a byte that is not printable
 * ASCII ("Command line argument number 15 contains unprintable
 * characters"), whatever the locale. Free text (a mail folder, a path)
 * therefore crosses it encoded, and the root script decodes it before its
 * own validation, which applies to the decoded value in full.
 */
final class RootArgsTest extends TestCase
{
    private const RESTORE_ID = '20261029120000-0123456789abcdef01234567';

    /** What mod_wrapper lets through. */
    private static function assertPrintableAscii(array $argv): void
    {
        foreach ($argv as $i => $word) {
            self::assertMatchesRegularExpression('/^[\x20-\x7e]*$/D', $word, "argument $i");
        }
    }

    /** @return list<string> a mail restore of one folder, as the screens send it */
    private static function mailRestore(string $folder): array
    {
        return [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test',
            '--mailbox', 'alice', '--snapshot', 'abcdef12', '--folder', $folder];
    }

    /** @return iterable<string, array{string}> */
    public static function freeText(): iterable
    {
        yield 'umlaut' => ['INBOX.Träger'];
        yield 'nested' => ['INBOX.Projekte.Übersicht'];
        yield 'accents, a space and a quote' => ["Envoyés d'été"];
        yield 'not Latin' => ['INBOX.日本語'];
        yield 'a path' => ['httpdocs/fotos/año/Bücher.txt'];
        yield 'right-to-left text with its marks and a joiner' => ["INBOX.\u{05E9}\u{05DC}\u{05D5}\u{05DD}\u{200F} \u{1F468}\u{200D}\u{1F469}"];
        yield 'the longest path' => [str_repeat('ä', 2048)];
    }

    /** @dataProvider freeText */
    public function testFreeTextCrossesTheWrapperEncodedAndComesBackByteForByte(string $value): void
    {
        $encoded = RootArgs::encode(['--folder', $value]);
        self::assertSame('--folder', $encoded[0]);
        self::assertStringStartsWith(RootArgs::MARKER, $encoded[1]);
        self::assertPrintableAscii($encoded);
        self::assertSame(['--folder', $value], RootArgs::decode($encoded));
    }

    public function testPrintableAsciiIsNeverEncoded(): void
    {
        $args = self::mailRestore('INBOX.Plain Folder & R&D');
        self::assertSame($args, RootArgs::encode($args));
        self::assertSame($args, RootArgs::decode($args));
        // Raw UTF-8 that reached the script another way (run as root by
        // hand) is left as it is, for the validation that follows.
        self::assertSame(['INBOX.Träger'], RootArgs::decode(['INBOX.Träger']));
    }

    public function testTheScreensSendOnlyWhatTheWrapperAccepts(): void
    {
        $argv = Command::rootArgv('restore-run.php', self::mailRestore('INBOX.Träger'));
        self::assertPrintableAscii($argv);
        $prefix = array_merge(Paths::rootCommand(), ['restore-run.php']);
        self::assertSame($prefix, array_slice($argv, 0, count($prefix)));
        $args = array_slice($argv, count($prefix));
        self::assertSame(self::mailRestore('INBOX.Träger'), RootArgs::decode($args));
        self::assertSame(self::mailRestore('INBOX.Träger'), Command::scriptArgs('restore-run.php', RootArgs::decode($args)));

        $ls = Command::rootArgv('restore-read.php', ['ls', 'example.test', 'abcdef12', 'httpdocs/año']);
        self::assertPrintableAscii($ls);
        self::assertSame(['ls', 'example.test', 'abcdef12', 'httpdocs/año'], RootArgs::decode(array_slice($ls, count($prefix))));

        $files = Command::rootArgv('restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--snapshot', 'abcdef12', '--path', 'httpdocs/Bücher']);
        self::assertPrintableAscii($files);

        // coverage.php: one lower-case GUID per argument, never encoded.
        $coverage = ['count', 'plans', '--plan', '7d1eb050-d9e7-11f1-9a94-063fd813c4b4', '--client', 'c5c5c5c5-0000-4000-8000-000000000005', '--subscription', '00000001-0000-4000-8000-000000000001', '--except', '00000002-0000-4000-8000-000000000002'];
        $argv = Command::rootArgv('coverage.php', $coverage);
        self::assertPrintableAscii($argv);
        self::assertSame(array_merge(Paths::rootCommand(), ['coverage.php'], $coverage), $argv);
    }

    /** @return iterable<string, array{string}> */
    public static function badEncodings(): iterable
    {
        $b64 = static fn (string $s): string => RootArgs::MARKER . rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        yield 'nothing after the marker' => [RootArgs::MARKER];
        yield 'not base64url' => [RootArgs::MARKER . 'w6Q+'];
        yield 'padding' => [RootArgs::MARKER . 'w6Q='];
        yield 'a space' => [RootArgs::MARKER . 'w6Q 1'];
        yield 'not canonical' => [RootArgs::MARKER . 'w6R'];
        yield 'not UTF-8' => [$b64("\xff\xfeabc")];
        yield 'a control character' => [$b64("Tr\x01äger")];
        yield 'a new line' => [$b64("INBOX.Tr\näger")];
        yield 'NUL' => [$b64("Träger\0--admin")];
        yield 'plain ASCII encoded (an option in disguise)' => [$b64('--admin')];
        yield 'plain ASCII encoded (a name)' => [$b64('INBOX')];
        yield 'over 4096 bytes' => [$b64(str_repeat('ä', 2049))];
    }

    /** @dataProvider badEncodings */
    public function testBadEncodingsAreRefusedBeforeAnythingElse(string $word): void
    {
        $this->expectException(InvalidArgumentException::class);
        RootArgs::decode([self::RESTORE_ID, 'restore', '--folder', $word]);
    }

    /**
     * Decoding is not a way around the validation: the decoded value goes
     * through the same checks as one that came plain.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function decodedButRefused(): iterable
    {
        yield 'a folder that looks like an option' => ['restore-run.php', self::mailRestore('-é')];
        yield 'a folder over 255 bytes' => ['restore-run.php', self::mailRestore('INBOX.' . str_repeat('ä', 200))];
        yield 'a path that climbs' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--path', 'httpdocs/../../ä']];
        yield 'a path that looks like an option' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', '-ä']];
        yield 'an absolute path' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', '/etc/ä']];
        yield 'a subscription' => ['restore-running.php', ['exämple.test']];
        yield 'a folder with a right-to-left override' => ['restore-run.php', self::mailRestore("INBOX.\u{202E}txt.exe")];
        yield 'a folder with a line separator' => ['restore-run.php', self::mailRestore("INBOX.Tr\u{2028}äger")];
        yield 'a path with a bidi isolate' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--path', "httpdocs/\u{2066}ä"]];
        yield 'a path with a paragraph separator' => ['restore-read.php', ['ls', 'example.test', 'abcdef12', "httpdocs/\u{2029}ä"]];
        yield 'a mailbox' => ['restore-run.php', [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'mail', '--domain', 'example.test', '--mailbox', 'älice']];
    }

    /**
     * @dataProvider decodedButRefused
     * @param list<string> $args
     */
    public function testDecodedValuesAreValidatedInFull(string $script, array $args): void
    {
        $encoded = RootArgs::encode($args);
        self::assertPrintableAscii($encoded);
        $this->expectException(InvalidArgumentException::class);
        Command::scriptArgs($script, RootArgs::decode($encoded));
    }

    /**
     * Right-to-left text keeps its marks (U+200F) and an emoji its joiner
     * (U+200D): only the characters that reorder or break what follows
     * them are refused (see Command::text), raw or decoded alike.
     */
    public function testRealFolderAndFileNamesAreAccepted(): void
    {
        $folder = "INBOX.\u{05E9}\u{05DC}\u{05D5}\u{05DD}\u{200F} \u{1F468}\u{200D}\u{1F469}";
        $files = [self::RESTORE_ID, 'restore', '--subscription', 'example.test', '--unit', 'files', '--path', "httpdocs/\u{00AD}Bücher/\u{FEFF}a.txt"];
        foreach ([self::mailRestore($folder), $files] as $args) {
            self::assertSame($args, Command::scriptArgs('restore-run.php', $args));
            self::assertSame($args, Command::scriptArgs('restore-run.php', RootArgs::decode(RootArgs::encode($args))));
        }
        foreach (["INBOX.\u{202E}a", "INBOX.a\u{2028}b"] as $bad) {
            try {
                Command::scriptArgs('restore-run.php', self::mailRestore($bad));
                self::fail('a raw folder with a bidi override or line separator was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('folder', $e->getMessage());
            }
        }
    }

    public function testEveryRootScriptThatTakesFreeTextDecodesBeforeItValidates(): void
    {
        foreach (['cli.php' => 'Command::parse(RootArgs::decode(', 'restore-run.php' => "Command::scriptArgs('restore-run.php', RootArgs::decode(", 'restore-read.php' => "Command::scriptArgs('restore-read.php', RootArgs::decode("] as $script => $call) {
            $source = (string) file_get_contents(__DIR__ . '/../plib/scripts/' . $script);
            self::assertStringContainsString($call . 'array_slice($argv, 1))', $source, $script);
        }
        // A script that hands itself to relical-root passes its arguments encoded.
        $io = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/ScriptIO.php');
        self::assertStringContainsString('[$script], RootArgs::encode($args))', $io);
    }
}
