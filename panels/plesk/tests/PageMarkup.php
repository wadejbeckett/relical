<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

/**
 * What a browser sees of a page that the view tests render: the form as
 * pm_Form_Simple draws it, with the element ids Plesk gives every such
 * form, the ids of a page and the place of its scripts.
 */
final class PageMarkup
{
    /** Plesk's forgery token in the test forms. */
    public const TOKEN = '0123456789abcdef0123456789abcdef';

    /**
     * pm_Form_Simple's frame around $rows: every such form carries the same
     * ids (the token, btn-send, btn-cancel) and a script that finds its
     * button by the id btn-send, as Plesk draws it.
     */
    public static function pleskForm(string $rows, string $send = 'Save'): string
    {
        return '<form id="plesk-form" method="post" action="">'
            . '<input type="hidden" name="forgery_protection_token" id="forgery_protection_token" value="' . self::TOKEN . '">'
            . $rows
            . '<div class="btns-box"><button type="submit" id="btn-send"></button> <a id="btn-cancel">Cancel</a></div>'
            . '<script type="text/javascript">new Jsw.CommandButton({applyTo: "btn-send", title: "' . $send . '"});</script>'
            . '</form>';
    }

    /**
     * The ids that more than one element of $html carries.
     *
     * @return list<string>
     */
    public static function duplicateIds(string $html): array
    {
        preg_match_all('/<[a-zA-Z][^>]*\sid="([^"]*)"/', $html, $m);
        $counts = array_count_values($m[1]);

        return array_keys(array_filter($counts, static fn (int $n): bool => $n > 1));
    }

    /**
     * The scripts of $html that look up the page's markup and run before
     * the form's end: a script that stands before `</form>` and does not
     * wait for DOMContentLoaded finds no field of the form.
     *
     * @return list<string> the scripts that run too early
     */
    public static function scriptsBeforeForm(string $html): array
    {
        $formEnd = strrpos($html, '</form>');
        if ($formEnd === false) {
            return ['(no form on the page)'];
        }
        preg_match_all('#<script[^>]*>(.*?)</script>#s', $html, $m, PREG_OFFSET_CAPTURE);
        $early = [];
        foreach ($m[1] as [$body, $at]) {
            if (str_contains($body, 'Jsw.CommandButton')) {
                continue; // Plesk's own, inside its form.
            }
            $looksUp = preg_match('/querySelector|getElementById|getElementsBy/', $body) === 1;
            if ($looksUp && $at < $formEnd && !str_contains($body, 'DOMContentLoaded')) {
                $early[] = substr(trim($body), 0, 80);
            }
        }

        return $early;
    }

    /** The JSON of a page script's data-config attribute on the element with $id. */
    public static function config(string $html, string $id): array
    {
        if (preg_match('/<div\b[^>]*\sid="' . preg_quote($id, '/') . '" data-config="([^"]*)"/', $html, $m) !== 1) {
            return [];
        }

        return (array) json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    /**
     * The "#id" parts of the order list of the element with $box whose
     * markup does not stand before the page script that reads that element
     * (getElementById('$box')): a browser runs the script as it reaches
     * it, so getElementById finds nothing for such a part and the row is
     * left where it stands.
     *
     * @return list<string> the parts the script cannot find
     */
    public static function orderedIdsAfterScript(string $html, string $box): array
    {
        $scriptAt = false;
        preg_match_all('#<script[^>]*>(.*?)</script>#s', $html, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as $i => [, $at]) {
            if (str_contains($m[1][$i][0], "getElementById('" . $box . "')")) {
                $scriptAt = $at;
                break;
            }
        }
        if ($scriptAt === false) {
            return ['(no script reads #' . $box . ')'];
        }
        $late = [];
        foreach ((array) (self::config($html, $box)['order'] ?? []) as $part) {
            if (!is_string($part) || $part === '' || $part[0] !== '#') {
                continue;
            }
            $at = strpos($html, 'id="' . substr($part, 1) . '"');
            if ($at === false || $at > $scriptAt) {
                $late[] = $part;
            }
        }

        return $late;
    }

    /**
     * The elements of $receivers (ids of the page's own markup that a page
     * script fills with rows of Plesk's form) that would stay outside the
     * form: neither inside the form nor inside a row that the order list
     * of the script box $box moves into it. A field moved there is no
     * longer part of the form, and Plesk's submit leaves it out.
     *
     * @param list<string> $receivers
     * @return list<string> the receivers left outside the form, each with why
     */
    public static function receiversOutsideForm(string $html, string $box, array $receivers): array
    {
        $ordered = [];
        foreach ((array) (self::config($html, $box)['order'] ?? []) as $part) {
            if (is_string($part) && $part !== '' && $part[0] === '#') {
                $ordered[substr($part, 1)] = true;
            }
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($dom);
        $outside = [];
        foreach ($receivers as $id) {
            $found = $xpath->query('//*[@id="' . $id . '"]');
            if ($found === false || $found->length !== 1) {
                $outside[] = $id . ' (not on the page once)';
                continue;
            }
            $inside = false;
            for ($node = $found->item(0); $node instanceof \DOMElement; $node = $node->parentNode) {
                $pleskForm = $node->tagName === 'form' && !str_contains($node->getAttribute('class'), 'relical-run-now');
                if ($pleskForm || isset($ordered[$node->getAttribute('id')])) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                $outside[] = $id;
            }
        }

        return $outside;
    }

    /**
     * The page script that follows the element with $id, without its
     * comment lines and with its runs of white space made one space, so a
     * test can pin what the script does with the lists of its data-config.
     */
    public static function script(string $html, string $id): string
    {
        $at = strpos($html, 'id="' . $id . '"');
        if ($at === false || preg_match('#<script[^>]*>(.*?)</script>#s', $html, $m, 0, $at) !== 1) {
            return '';
        }

        $code = (string) preg_replace('#^\s*//.*$#m', '', $m[1]);

        return (string) preg_replace('/\s+/', ' ', $code);
    }
}
