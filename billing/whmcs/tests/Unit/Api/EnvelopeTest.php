<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WHMCS\Module\Server\Relical\Api\Envelope;
use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;
use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;
use WHMCS\Module\Server\Relical\Api\Exception\PermissionDeniedException;
use WHMCS\Module\Server\Relical\Api\Exception\PleskErrorException;

/**
 * The agent.php exchange against what Plesk really sent and answered (the
 * exact XML task I2b recorded under F/plesk-xml/) and against the shared
 * contract fixtures (F/*.json), both read in place.
 *
 * The I2b packets were exchanged with a throwaway extension whose id is
 * "relicalfacts"; the real extension's id is "relical", and task I4
 * recorded the relical-info exchanges with the real extension. Envelope
 * takes the id as a parameter so the recorded bytes can be compared
 * exactly.
 */
final class EnvelopeTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../../../../panels/plesk/tests/fixtures/contract/api';

    private const FACTS_EXTENSION = 'relicalfacts';

    /**
     * What each recorded exchange must do. Every file under plesk-xml/
     * matches exactly one pattern, so a new recording fails this test until
     * it is classified.
     *
     * request: "round-trip" (parsed, rebuilt byte for byte), "same-call"
     * (parsed, and the module's own packet for it is the same call: run.sh
     * of the extension's Docker test writes an operation without fields as
     * <info></info> where the module writes <info/>, a form the I2b recordings
     * such as extension-admin-check-admin show Plesk passes on alike) or
     * "refused" (not a flat, printable-ASCII extension call: the module never
     * sends it).
     * response: "json" (the one JSON string in <json>), "no-json" (an
     * answer in Plesk's nested mapping, which loses types (F44, F45), so it
     * is refused rather than read field by field), "error" (a result-level
     * Plesk error), "system" (a packet-level error before the hook), or
     * "not-extension" (another part of the XML API). extension: the id the
     * exchange was made with, "relicalfacts" unless named.
     *
     * @var array<string, array{request: string, response: string, code?: int, extension?: string}>
     */
    private const CLASSES = [
        '/^extension-json$/' => ['request' => 'round-trip', 'response' => 'json'],
        '/^extension-admin-check-admin(-key)?$/' => ['request' => 'round-trip', 'response' => 'no-json'],
        '/^extension-admin-check-cust(-key)?$/' => ['request' => 'round-trip', 'response' => 'error', 'code' => 1006],
        '/^extension-echo-(admin|admin-key|cust|cust-key|after-upgrade)$/' => ['request' => 'round-trip', 'response' => 'no-json'],
        '/^extension-echo-far-key$/' => ['request' => 'round-trip', 'response' => 'system', 'code' => 11003],
        '/^extension-echo-wrong-password$/' => ['request' => 'round-trip', 'response' => 'system', 'code' => 1001],
        '/^extension-echo-nested-request$/' => ['request' => 'refused', 'response' => 'no-json'],
        '/^extension-echo-non-ascii$/' => ['request' => 'refused', 'response' => 'no-json'],
        '/^extension-unknown-op$/' => ['request' => 'round-trip', 'response' => 'error', 'code' => 1014],
        '/^(webspace|site|service-plan|service-plan-addon)-get(-[a-z-]+)?$/' => ['request' => 'refused', 'response' => 'not-extension'],
        // The bulk reads Relical for Plesk's inventory makes: other parts of
        // the XML API, never sent by this module.
        '/^inventory-(webspace|site|service-plan|service-plan-addon)-get(-[a-z-]+)?$/' => ['request' => 'refused', 'response' => 'not-extension'],
        '/^inventory-mail-get-prefs$/' => ['request' => 'refused', 'response' => 'not-extension'],
        // Task I4, through the real extension: info with the
        // administrator's key, and with a customer's login (1006).
        '/^relical-info$/' => ['request' => 'same-call', 'response' => 'json', 'extension' => 'relical'],
        '/^relical-info-customer$/' => ['request' => 'same-call', 'response' => 'error', 'code' => 1006, 'extension' => 'relical'],
    ];

    private static function read(string $path): string
    {
        $bytes = file_get_contents($path);
        self::assertIsString($bytes, $path);

        return $bytes;
    }

    /** @return array{request: string, response: string, code?: int, extension?: string} */
    private static function classOf(string $name): array
    {
        $found = [];
        foreach (self::CLASSES as $pattern => $class) {
            if (preg_match($pattern, $name) === 1) {
                $found[] = $class;
            }
        }
        self::assertCount(1, $found, 'plesk-xml/' . $name . ' must match exactly one class');

        return $found[0];
    }

    /** @return iterable<string, array{string}> */
    public static function recordedExchanges(): iterable
    {
        $requests = glob(self::FIXTURES . '/plesk-xml/*-request.xml');
        if ($requests === false || $requests === []) {
            throw new \RuntimeException('no recorded exchanges under ' . self::FIXTURES . '/plesk-xml');
        }
        foreach ($requests as $request) {
            $name = substr(basename($request), 0, -strlen('-request.xml'));
            yield $name => [$name];
        }
    }

    public function testEveryRecordedFileIsHalfOfAnExchange(): void
    {
        $files = glob(self::FIXTURES . '/plesk-xml/*');
        self::assertIsArray($files);
        self::assertGreaterThan(50, count($files));
        foreach ($files as $file) {
            self::assertMatchesRegularExpression('/-(request|response)\.xml$/', basename($file));
            $other = preg_replace('/-(request|response)\.xml$/', '', $file);
            self::assertFileExists($other . '-request.xml');
            self::assertFileExists($other . '-response.xml');
        }
    }

    #[DataProvider('recordedExchanges')]
    public function testEveryRecordedRequestRoundTripsOrIsRefused(string $name): void
    {
        $class = self::classOf($name);
        $bytes = self::read(self::FIXTURES . '/plesk-xml/' . $name . '-request.xml');

        if ($class['request'] === 'refused') {
            $this->expectException(InvalidRequestException::class);
            Envelope::parseRequest($bytes);

            return;
        }

        $parsed = Envelope::parseRequest($bytes);
        self::assertSame($class['extension'] ?? self::FACTS_EXTENSION, $parsed['extension']);
        $rebuilt = Envelope::request($parsed['operation'], $parsed['fields'], $parsed['extension']);
        if ($class['request'] === 'same-call') {
            self::assertSame($parsed, Envelope::parseRequest($rebuilt));
            $recorded = new \DOMDocument();
            $built = new \DOMDocument();
            self::assertTrue($recorded->loadXML($bytes) && $built->loadXML($rebuilt));
            self::assertSame($recorded->C14N(), $built->C14N());

            return;
        }
        self::assertSame($bytes, $rebuilt);
    }

    #[DataProvider('recordedExchanges')]
    public function testEveryRecordedResponseIsReadAsPleskMeantIt(string $name): void
    {
        $class = self::classOf($name);
        $extension = $class['extension'] ?? self::FACTS_EXTENSION;
        $bytes = self::read(self::FIXTURES . '/plesk-xml/' . $name . '-response.xml');
        $request = self::read(self::FIXTURES . '/plesk-xml/' . $name . '-request.xml');
        $operation = $class['request'] !== 'refused'
            ? Envelope::parseRequest($request)['operation']
            : 'echo';

        switch ($class['response']) {
            case 'json':
                $json = Envelope::parseResponseJson($bytes, $operation, $extension);
                self::assertSame($bytes, Envelope::response($operation, $json, $extension));
                self::assertSame(
                    json_decode($json, true, 512, JSON_THROW_ON_ERROR),
                    Envelope::parseResponse($bytes, $operation, $extension)
                );
                break;
            case 'no-json':
            case 'not-extension':
                try {
                    Envelope::parseResponse($bytes, $operation, $extension);
                    self::fail($name . ' was read as an answer');
                } catch (MalformedResponseException $e) {
                    self::assertStringNotContainsString('<', $e->getMessage());
                }
                break;
            case 'error':
            case 'system':
                try {
                    Envelope::parseResponse($bytes, $operation, $extension);
                    self::fail($name . ' was read as an answer');
                } catch (PleskErrorException $e) {
                    self::assertSame($class['code'] ?? 0, $e->pleskCode());
                    self::assertSame($e->pleskCode() === 1006, $e instanceof PermissionDeniedException);
                    $rebuilt = $class['response'] === 'error'
                        ? Envelope::errorResponse($e->pleskCode(), $e->pleskText())
                        : Envelope::systemErrorResponse($e->pleskCode(), $e->pleskText());
                    self::assertSame($bytes, $rebuilt);
                }
                break;
            default:
                self::fail('unknown class ' . $class['response']);
        }
    }

    public function testTheJsonRecordingKeepsEveryTypeAndCharacter(): void
    {
        $answer = Envelope::parseResponse(
            self::read(self::FIXTURES . '/plesk-xml/extension-json-response.xml'),
            'json',
            self::FACTS_EXTENSION
        );

        self::assertTrue($answer['ok']);
        self::assertSame(['login' => 'admin', 'id' => '1', 'is_admin' => true, 'is_reseller' => false, 'is_client' => false], $answer['caller']);
        self::assertSame(['list' => ['first', 'second'], 'map' => ['a' => '1']], $answer['nested']);
        self::assertSame("a<b & \"c\" 'd' \u{00dc} \u{2028}", $answer['text']);
    }

    public function testPermissionDeniedIsItsOwnException(): void
    {
        try {
            Envelope::parseResponse(
                self::read(self::FIXTURES . '/plesk-xml/extension-admin-check-cust-key-response.xml'),
                'admin',
                self::FACTS_EXTENSION
            );
            self::fail('1006 was read as an answer');
        } catch (PermissionDeniedException $e) {
            self::assertSame(1006, $e->pleskCode());
            self::assertSame('Permission denied', $e->pleskText());
            self::assertSame(1006, PermissionDeniedException::CODE);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function contractCalls(): iterable
    {
        $files = glob(self::FIXTURES . '/*.json');
        if ($files === false || $files === []) {
            throw new \RuntimeException('no contract fixtures under ' . self::FIXTURES);
        }
        foreach ($files as $file) {
            yield basename($file, '.json') => [$file];
        }
    }

    /**
     * The shapes of 7b.1 with the real extension id, for every call of the
     * shared contract: the request's flat fields survive the packet, and the
     * answer survives <json> with its types.
     */
    #[DataProvider('contractCalls')]
    public function testEveryContractCallRoundTripsThroughThePacket(string $file): void
    {
        $call = json_decode(self::read($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($call);
        self::assertIsString($call['operation']);
        self::assertIsArray($call['request']);
        self::assertIsArray($call['response']);
        /** @var array<string, string> $fields */
        $fields = $call['request'];

        $packet = Envelope::request($call['operation'], $fields);
        $prefix = '<packet><extension><call><relical><' . $call['operation'];
        self::assertStringStartsWith($prefix, $packet);
        self::assertSame(
            ['extension' => 'relical', 'operation' => $call['operation'], 'fields' => $fields],
            Envelope::parseRequest($packet)
        );

        $json = json_encode($call['response'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $answer = Envelope::response($call['operation'], $json);
        self::assertSame($call['response'], Envelope::parseResponse($answer, $call['operation']));
    }

    public function testARequestWithoutFieldsIsAnEmptyElement(): void
    {
        self::assertSame(
            '<packet><extension><call><relical><info/></relical></call></extension></packet>',
            Envelope::request('info', [])
        );
        self::assertSame(
            '<packet><extension><call><relical><archive-get><subscription_id>17</subscription_id><domain_id>23</domain_id></archive-get></relical></call></extension></packet>',
            Envelope::request('archive-get', ['subscription_id' => '17', 'domain_id' => '23'])
        );
    }

    public function testMarkupInAFieldValueIsEscapedAndStaysOneField(): void
    {
        $value = 'x</domain_name><subscription_id>1</subscription_id><domain_name>y&amp;"\'';
        $packet = Envelope::request('archive-get', ['subscription_id' => '17', 'domain_name' => $value]);

        self::assertStringNotContainsString('</domain_name><subscription_id>', $packet);
        self::assertStringContainsString('x&lt;/domain_name&gt;', $packet);
        self::assertSame(
            ['subscription_id' => '17', 'domain_name' => $value],
            Envelope::parseRequest($packet)['fields']
        );

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($packet));
        $operation = $document->getElementsByTagName('archive-get')->item(0);
        self::assertNotNull($operation);
        self::assertSame(2, $operation->childNodes->length);
    }

    /** @return iterable<string, array{string, array<mixed>}> */
    public static function refusedRequests(): iterable
    {
        yield 'operation with markup' => ['info><x', []];
        yield 'operation upper case' => ['Info', []];
        yield 'operation empty' => ['', []];
        yield 'field with markup' => ['archive-get', ['a><b' => '1']];
        yield 'field upper case' => ['archive-get', ['Domain_id' => '1']];
        yield 'field numeric' => ['archive-get', [0 => '1']];
        yield 'value empty: Plesk gives the hook an empty array (F46)' => ['archive-get', ['domain_id' => '']];
        yield 'value an integer' => ['archive-get', ['domain_id' => 17]];
        yield 'value an array' => ['archive-get', ['domain_id' => ['17']]];
        yield 'value null' => ['archive-get', ['domain_id' => null]];
        yield 'value non-ascii: not passed as UTF-8 (F50)' => ['archive-get', ['domain_name' => "b\xc3\xbccher.example.test"]];
        yield 'value with a new line' => ['archive-get', ['domain_name' => "a\nb"]];
        yield 'value with a nul' => ['archive-get', ['domain_name' => "a\x00b"]];
        yield 'value with a tab' => ['archive-get', ['domain_name' => "a\tb"]];
        yield 'value with a trailing new line' => ['archive-get', ['domain_name' => "example.test\n"]];
        yield 'operation with a trailing new line' => ["info\n", []];
        yield 'field with a trailing new line' => ['archive-get', ["domain_id\n" => '1']];
    }

    /** @param array<mixed> $fields */
    #[DataProvider('refusedRequests')]
    public function testARequestThatPleskWouldNotPassIntactIsNeverBuilt(string $operation, array $fields): void
    {
        $this->expectException(InvalidRequestException::class);
        Envelope::request($operation, $fields);
    }

    public function testAnEmptyValueIsRefusedForWhatPleskWouldMakeOfIt(): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionMessage('field domain_id is empty, which Plesk passes on as an empty array');
        Envelope::request('archive-get', ['subscription_id' => '17', 'domain_id' => '']);
    }

    public function testAnExtensionIdWithMarkupIsRefused(): void
    {
        $this->expectException(InvalidRequestException::class);
        Envelope::request('info', [], 'relical><x');
    }

    /** @return iterable<string, array{string}> */
    public static function malformedResponses(): iterable
    {
        $ok = static fn (string $inside): string => '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<packet version="1.6.9.1"><extension><call><result><status>ok</status>' . $inside . '</result></call></extension></packet>';

        yield 'empty' => [''];
        yield 'not xml' => ['HTTP/1.1 502 Bad Gateway'];
        yield 'html' => ['<html><body>502</body></html>'];
        yield 'truncated' => [substr($ok('<relical><info><json>{}</json></info></relical>'), 0, 120)];
        yield 'other extension' => [$ok('<other><info><json>{}</json></info></other>')];
        yield 'other operation' => [$ok('<relical><usage><json>{}</json></usage></relical>')];
        yield 'two operations' => [$ok('<relical><info><json>{}</json></info><info><json>{}</json></info></relical>')];
        yield 'two json' => [$ok('<relical><info><json>{}</json><json>{}</json></info></relical>')];
        yield 'nested mapping' => [$ok('<relical><info><ok>1</ok></info></relical>')];
        yield 'json not json' => [$ok('<relical><info><json>{ok: true}</json></info></relical>')];
        yield 'json a list' => [$ok('<relical><info><json>[1,2]</json></info></relical>')];
        yield 'json a string' => [$ok('<relical><info><json>"ok"</json></info></relical>')];
        yield 'json empty' => [$ok('<relical><info><json></json></info></relical>')];
        yield 'json with markup inside' => [$ok('<relical><info><json>{"a":<b/>1}</json></info></relical>')];
        yield 'no status' => ['<packet><extension><call><result><relical><info><json>{}</json></info></relical></result></call></extension></packet>'];
        yield 'unknown status' => ['<packet><extension><call><result><status>maybe</status><relical><info><json>{}</json></info></relical></result></call></extension></packet>'];
        yield 'two results' => ['<packet><extension><call><result><status>ok</status><relical><info><json>{}</json></info></relical></result><result><status>ok</status></result></call></extension></packet>'];
        yield 'error without code' => ['<packet><extension><call><result><status>error</status><errtext>x</errtext></result></call></extension></packet>'];
        yield 'error code not a number' => ['<packet><extension><call><result><status>error</status><errcode>x</errcode><errtext>x</errtext></result></call></extension></packet>'];
        yield 'error code with a trailing new line' => ["<packet><extension><call><result><status>error</status><errcode>1013\n</errcode><errtext>x</errtext></result></call></extension></packet>"];
        yield 'other root' => ['<answer><status>ok</status></answer>'];
        yield 'doctype' => ['<?xml version="1.0"?><!DOCTYPE packet [<!ENTITY a "{}">]><packet><extension><call><result><status>ok</status><relical><info><json>&a;</json></info></relical></result></call></extension></packet>'];
        yield 'external entity' => ['<?xml version="1.0"?><!DOCTYPE packet SYSTEM "file:///etc/passwd"><packet/>'];
        yield 'text beside elements' => [$ok('<relical>stray<info><json>{}</json></info></relical>')];
    }

    #[DataProvider('malformedResponses')]
    public function testAMalformedAnswerIsRefused(string $xml): void
    {
        $this->expectException(MalformedResponseException::class);
        Envelope::parseResponse($xml, 'info');
    }

    /**
     * Answers that are valid in every way but their DTD. The DTD refusal is
     * what makes LIBXML_PARSEHUGE safe, so each must be refused for it, not
     * for anything else.
     *
     * @return iterable<string, array{string}>
     */
    public static function answersWithADtd(): iterable
    {
        $answer = '<packet version="1.6.9.1"><extension><call><result><status>ok</status>'
            . '<relical><info><json>{"ok":true}</json></info></relical></result></call></extension></packet>';

        yield 'doctype alone' => ['<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!DOCTYPE packet>' . $answer];
        yield 'entity in an attribute only' => ['<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE packet [<!ENTITY v "1.6.9.1">]>' . str_replace('"1.6.9.1"', '"&v;"', $answer)];
    }

    public function testTheAnswerWithoutItsDtdIsRead(): void
    {
        $answer = '<packet version="1.6.9.1"><extension><call><result><status>ok</status>'
            . '<relical><info><json>{"ok":true}</json></info></relical></result></call></extension></packet>';

        self::assertSame(['ok' => true], Envelope::parseResponse($answer, 'info'));
    }

    #[DataProvider('answersWithADtd')]
    public function testAnAnswerWithADtdIsRefusedForIt(string $xml): void
    {
        $this->expectException(MalformedResponseException::class);
        $this->expectExceptionMessage('the packet declares a DOCTYPE');
        Envelope::parseResponse($xml, 'info');
    }

    public function testAnErrorAnswerCarriesPleskCodeAndText(): void
    {
        try {
            Envelope::parseResponse(Envelope::errorResponse(1014, 'unknown operation: archive-get'), 'archive-get');
            self::fail('an error was read as an answer');
        } catch (PleskErrorException $e) {
            self::assertNotInstanceOf(PermissionDeniedException::class, $e);
            self::assertSame(1014, $e->pleskCode());
            self::assertSame('unknown operation: archive-get', $e->pleskText());
            self::assertStringContainsString('1014', $e->getMessage());
        }
    }

    public function testAnAnswerAboveTenMegabytesWithinTheCapIsRead(): void
    {
        // libxml refuses a text node above 10,000,000 bytes unless it is
        // told otherwise; the transport allows 16 MiB, so the envelope must
        // read anything the transport lets through.
        $text = str_repeat('m', 11 * 1024 * 1024);
        $json = json_encode(['ok' => true, 'text' => $text], JSON_THROW_ON_ERROR);
        $answer = Envelope::parseResponse(Envelope::response('usage', $json), 'usage');

        self::assertSame($text, $answer['text']);
    }

    public function testAnErrorTextWithMarkupIsEscapedInTheBuiltAnswer(): void
    {
        $xml = Envelope::errorResponse(1014, 'unknown operation: <a&b>');
        self::assertStringContainsString('<errtext>unknown operation: &lt;a&amp;b&gt;</errtext>', $xml);

        try {
            Envelope::parseResponse($xml, 'info');
            self::fail('an error was read as an answer');
        } catch (PleskErrorException $e) {
            self::assertSame('unknown operation: <a&b>', $e->pleskText());
        }
    }
}
