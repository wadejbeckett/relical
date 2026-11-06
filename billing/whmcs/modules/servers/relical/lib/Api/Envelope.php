<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Api;

use WHMCS\Module\Server\Relical\Api\Exception\InvalidRequestException;
use WHMCS\Module\Server\Relical\Api\Exception\MalformedResponseException;
use WHMCS\Module\Server\Relical\Api\Exception\PermissionDeniedException;
use WHMCS\Module\Server\Relical\Api\Exception\PleskErrorException;

/**
 * The agent.php packet of the control interface, built and read exactly as
 * Plesk exchanged it with an ApiRpc hook (contract 7b.1, the XML task I2b
 * recorded under panels/plesk/tests/fixtures/contract/api/plesk-xml/).
 *
 * Request: <packet><extension><call><relical><OPERATION>flat fields
 * </OPERATION></relical></call></extension></packet>, each field once, its
 * value a non-empty string of printable ASCII. Plesk gives the hook a
 * repeated element as its last value, an empty one as an empty array and a
 * non-ASCII value not as UTF-8 (amendment A8: F46, F50), so such a request is
 * never built.
 *
 * Answer: <result><status>ok</status><relical><OPERATION><json>{...}
 * </json></OPERATION></relical></result>, the whole answer one JSON object in
 * <json>. Plesk's own mapping of nested values loses types (F44, F45), so an
 * answer in that form is refused, never read field by field. Plesk's own
 * errors (<status>error</status>, in the result or at packet level in
 * <system>) become PleskErrorException, 1006 PermissionDeniedException.
 *
 * The answer builders exist for the fake Relical for Plesk of the tests;
 * they write the bytes Plesk wrote (PACKET_VERSION as recorded).
 */
final class Envelope
{
    /** The extension id of Relical for Plesk. */
    public const EXTENSION = 'relical';

    /** The packet version Plesk wrote on its answers in the I2b recording. */
    public const PACKET_VERSION = '1.6.9.1';

    private const OPERATION = '/^[a-z][a-z0-9-]{0,63}$/D';

    private const FIELD = '/^[a-z][a-z0-9_]{0,63}$/D';

    private const VALUE = '/^[\x20-\x7e]+$/D';

    private function __construct()
    {
    }

    /**
     * @param array<string, string> $fields the flat fields of 7b.2, in order
     * @throws InvalidRequestException when the packet would not reach the hook intact
     */
    public static function request(string $operation, array $fields, string $extension = self::EXTENSION): string
    {
        self::checkName($extension, self::OPERATION, 'extension id', false);
        self::checkName($operation, self::OPERATION, 'operation', false);
        $inner = '';
        foreach ($fields as $name => $value) {
            if (!is_string($name)) {
                throw new InvalidRequestException('a field of ' . $operation . ' has no name');
            }
            self::checkName($name, self::FIELD, 'field name', false);
            if (!is_string($value)) {
                throw new InvalidRequestException('field ' . $name . ' of ' . $operation . ' is not a string');
            }
            self::checkValue($name, $value, false);
            $inner .= '<' . $name . '>' . self::escape($value) . '</' . $name . '>';
        }
        $call = $inner === '' ? '<' . $operation . '/>' : '<' . $operation . '>' . $inner . '</' . $operation . '>';

        return '<packet><extension><call><' . $extension . '>' . $call . '</' . $extension . '></call></extension></packet>';
    }

    /**
     * Reads a request packet the way the hook is given it, refusing what
     * request() would refuse to build. For the fake Relical for Plesk and for
     * the round-trip tests.
     *
     * @return array{extension: string, operation: string, fields: array<string, string>}
     * @throws InvalidRequestException
     */
    public static function parseRequest(string $xml): array
    {
        $packet = self::load($xml, false);
        $extensionElement = self::only(self::only(self::only($packet, 'extension', false), 'call', false), null, false);
        $extension = $extensionElement->nodeName;
        self::checkName($extension, self::OPERATION, 'extension id', false);
        $operationElement = self::only($extensionElement, null, false);
        $operation = $operationElement->nodeName;
        self::checkName($operation, self::OPERATION, 'operation', false);

        $fields = [];
        foreach (self::elements($operationElement, false) as $field) {
            $name = $field->nodeName;
            self::checkName($name, self::FIELD, 'field name', false);
            if (self::elements($field, false) !== []) {
                throw new InvalidRequestException('field ' . $name . ' of ' . $operation . ' is nested');
            }
            if (array_key_exists($name, $fields)) {
                throw new InvalidRequestException('field ' . $name . ' of ' . $operation . ' is repeated');
            }
            $value = $field->textContent;
            self::checkValue($name, $value, false);
            $fields[$name] = $value;
        }

        return ['extension' => $extension, 'operation' => $operation, 'fields' => $fields];
    }

    /**
     * The answer to $operation, decoded with its types.
     *
     * @return array<string, mixed>
     * @throws PleskErrorException|MalformedResponseException
     */
    public static function parseResponse(string $xml, string $operation, string $extension = self::EXTENSION): array
    {
        $json = self::parseResponseJson($xml, $operation, $extension);
        $first = ltrim($json, " \t\r\n");
        try {
            $answer = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new MalformedResponseException('the answer to ' . $operation . ' is not valid JSON: ' . $e->getMessage());
        }
        if (!is_array($answer) || !str_starts_with($first, '{')) {
            throw new MalformedResponseException('the answer to ' . $operation . ' is not a JSON object');
        }

        /** @var array<string, mixed> $answer */
        return $answer;
    }

    /**
     * The JSON string in <json>, exactly as sent.
     *
     * @throws PleskErrorException|MalformedResponseException
     */
    public static function parseResponseJson(string $xml, string $operation, string $extension = self::EXTENSION): string
    {
        self::checkName($extension, self::OPERATION, 'extension id', false);
        self::checkName($operation, self::OPERATION, 'operation', false);

        $packet = self::load($xml, true);
        $top = self::only($packet, null, true);
        if ($top->nodeName === 'system') {
            throw self::error($top);
        }
        if ($top->nodeName !== 'extension') {
            throw new MalformedResponseException('the answer is not an extension call');
        }
        $result = self::only(self::only($top, 'call', true), 'result', true);
        $parts = self::elements($result, true);
        if ($parts === [] || $parts[0]->nodeName !== 'status') {
            throw new MalformedResponseException('the answer to ' . $operation . ' has no status');
        }
        $status = self::text($parts[0], true);
        if ($status === 'error') {
            throw self::error($result);
        }
        if ($status !== 'ok') {
            throw new MalformedResponseException('the answer to ' . $operation . ' has an unknown status');
        }
        if (count($parts) !== 2 || $parts[1]->nodeName !== $extension) {
            throw new MalformedResponseException('the answer to ' . $operation . ' is not from the extension ' . $extension);
        }
        $answer = self::only($parts[1], null, true);
        if ($answer->nodeName !== $operation) {
            throw new MalformedResponseException('the answer is not for the operation ' . $operation);
        }
        $json = self::only($answer, null, true);
        if ($json->nodeName !== 'json') {
            throw new MalformedResponseException('the answer to ' . $operation . ' has no json element');
        }
        $text = self::text($json, true);
        if (trim($text) === '') {
            throw new MalformedResponseException('the answer to ' . $operation . ' has an empty json element');
        }

        return $text;
    }

    /** An answer as Plesk wrote it around the hook's ['json' => $json]. */
    public static function response(string $operation, string $json, string $extension = self::EXTENSION): string
    {
        self::checkName($extension, self::OPERATION, 'extension id', false);
        self::checkName($operation, self::OPERATION, 'operation', false);

        return self::answer(
            '<status>ok</status><' . $extension . '><' . $operation . '><json>' . self::escape($json)
            . '</json></' . $operation . '></' . $extension . '>'
        );
    }

    /** A Plesk error in the call's result, as Plesk wrote it (for example 1006). */
    public static function errorResponse(int $code, string $text): string
    {
        return self::answer('<status>error</status><errcode>' . $code . '</errcode><errtext>' . self::escape($text) . '</errtext>');
    }

    /** A Plesk error before any hook ran (1001, 11003), with Plesk's own layout. */
    public static function systemErrorResponse(int $code, string $text): string
    {
        return '<?xml version="1.0"?>' . "\n\t" . '<packet version="' . self::PACKET_VERSION . '">' . "\n\t\t<system>\n\t\t\t"
            . "<status>error</status>\n\t\t\t<errcode>" . $code . "</errcode>\n\t\t\t<errtext>" . self::escape($text)
            . "</errtext>\n\t\t</system>\t</packet>";
    }

    private static function answer(string $result): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<packet version="' . self::PACKET_VERSION . '">'
            . '<extension><call><result>' . $result . '</result></call></extension></packet>' . "\n";
    }

    private static function escape(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            throw new InvalidRequestException('a packet can carry only UTF-8 text');
        }

        return htmlspecialchars($text, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }

    private static function checkName(string $name, string $pattern, string $what, bool $response): void
    {
        if (preg_match($pattern, $name) !== 1) {
            self::fail($response, 'the ' . $what . ' is not one the packet can carry');
        }
    }

    private static function checkValue(string $name, string $value, bool $response): void
    {
        if ($value === '') {
            self::fail($response, 'field ' . $name . ' is empty, which Plesk passes on as an empty array');
        }
        if (preg_match(self::VALUE, $value) !== 1) {
            self::fail($response, 'field ' . $name . ' holds characters other than printable ASCII, which Plesk does not pass on intact');
        }
    }

    private static function load(string $xml, bool $response): \DOMElement
    {
        if (trim($xml) === '') {
            self::fail($response, 'the packet is empty');
        }
        // Entities can only be declared in a DOCTYPE; refusing it before
        // parsing rules out entity expansion and external entities, which is
        // what makes LIBXML_PARSEHUGE safe (a <json> text node may pass
        // libxml's default 10 MB limit within the transport's 16 MiB cap).
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            self::fail($response, 'the packet declares a DOCTYPE');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }
        if ($loaded !== true) {
            self::fail($response, 'the packet is not well-formed XML');
        }
        if ($document->doctype !== null) {
            self::fail($response, 'the packet declares a DOCTYPE');
        }
        $root = $document->documentElement;
        if ($root === null || $root->nodeName !== 'packet') {
            self::fail($response, 'the packet has no packet element');
        }

        return $root;
    }

    /**
     * The one child element of $parent, which must be named $name when given.
     */
    private static function only(\DOMElement $parent, ?string $name, bool $response): \DOMElement
    {
        $children = self::elements($parent, $response);
        if (count($children) !== 1) {
            self::fail($response, 'element ' . $parent->nodeName . ' must hold exactly one element');
        }
        if ($name !== null && $children[0]->nodeName !== $name) {
            self::fail($response, 'element ' . $parent->nodeName . ' holds ' . $children[0]->nodeName . ' where ' . $name . ' belongs');
        }

        return $children[0];
    }

    /**
     * The child elements of $parent. Whitespace between them is ignored;
     * text, comments or instructions beside elements are refused.
     *
     * @return list<\DOMElement>
     */
    private static function elements(\DOMElement $parent, bool $response): array
    {
        $elements = [];
        $text = false;
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            } elseif ($node instanceof \DOMText) {
                $text = $text || trim($node->data) !== '';
            } else {
                self::fail($response, 'element ' . $parent->nodeName . ' holds something other than elements and text');
            }
        }
        if ($elements !== [] && $text) {
            self::fail($response, 'element ' . $parent->nodeName . ' mixes text and elements');
        }

        return $elements;
    }

    /** The text of an element that holds no elements. */
    private static function text(\DOMElement $element, bool $response): string
    {
        if (self::elements($element, $response) !== []) {
            self::fail($response, 'element ' . $element->nodeName . ' must hold text only');
        }

        return $element->textContent;
    }

    /** A PleskErrorException from an element holding status, errcode and errtext. */
    private static function error(\DOMElement $holder): PleskErrorException|MalformedResponseException
    {
        $values = [];
        foreach (self::elements($holder, true) as $part) {
            if (array_key_exists($part->nodeName, $values)) {
                return new MalformedResponseException('the error answer repeats ' . $part->nodeName);
            }
            $values[$part->nodeName] = self::text($part, true);
        }
        if (($values['status'] ?? null) !== 'error') {
            return new MalformedResponseException('the error answer has no error status');
        }
        $code = $values['errcode'] ?? '';
        if (preg_match('/^[0-9]{1,9}$/D', $code) !== 1) {
            return new MalformedResponseException('the error answer has no numeric error code');
        }
        $text = $values['errtext'] ?? '';

        return (int) $code === PermissionDeniedException::CODE
            ? new PermissionDeniedException((int) $code, $text)
            : new PleskErrorException((int) $code, $text);
    }

    private static function fail(bool $response, string $message): never
    {
        throw $response ? new MalformedResponseException($message) : new InvalidRequestException($message);
    }
}
