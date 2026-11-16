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
     * The page script of the element with $id: the first script after it
     * that reads it (getElementById('$id')), else the first script after
     * it; without its comment lines and with its runs of white space made
     * one space, so a test can pin what the script does with the lists of
     * its data-config.
     */
    public static function script(string $html, string $id): string
    {
        $at = strpos($html, 'id="' . $id . '"');
        if ($at === false || preg_match_all('#<script[^>]*>(.*?)</script>#s', $html, $m, PREG_PATTERN_ORDER, $at) < 1) {
            return '';
        }
        $body = $m[1][0];
        foreach ($m[1] as $candidate) {
            if (str_contains($candidate, "getElementById('" . $id . "')")) {
                $body = $candidate;
                break;
            }
        }

        $code = (string) preg_replace('#^\s*//.*$#m', '', $body);

        return (string) preg_replace('/\s+/', ' ', $code);
    }

    /**
     * The ids a page script looks up while it runs, before the element
     * with that id stands in the page: a browser runs a script as it
     * reaches it, so such a lookup finds nothing (seen on 16 November
     * 2026: Add a job's result line never changed, because the Runs
     * script took #relical-keep-result before the element was drawn).
     *
     * Only the lookups that run when the script runs count: those in the
     * script's own code, in the callbacks it calls at once (forEach) and
     * in the functions it calls; a function handed to addEventListener,
     * setTimeout or an on... property, or a named function the running
     * code never calls, looks up later, once the page is there. An id is
     * a literal (getElementById('x')) or a path of the data-config the
     * script reads (getElementById(cfg.lines.result); cfg.units[tier]
     * stands for every id of that list). An id no element carries is left
     * to the script's own null check.
     *
     * @return list<string> "id (script n)" for each lookup made too early
     */
    public static function idsLookedUpBeforeTheyStand(string $html): array
    {
        preg_match_all('#<script[^>]*>(.*?)</script>#s', $html, $m, PREG_OFFSET_CAPTURE);
        $early = [];
        foreach ($m[1] as $n => [$body, $at]) {
            if (str_contains($body, 'Jsw.CommandButton')) {
                continue; // Plesk's own, inside its form.
            }
            $code = self::runningCode($body);
            $config = [];
            if (preg_match_all("/getElementById\\('([\\w-]+)'\\)/", $code, $boxes) > 0) {
                foreach ($boxes[1] as $box) {
                    if (str_contains($html, 'id="' . $box . '" data-config="')) {
                        $config = self::config($html, $box);
                        break;
                    }
                }
            }
            preg_match_all('/getElementById\(([^()]*)\)/', $code, $calls);
            foreach ($calls[1] as $argument) {
                foreach (self::idsOf(trim($argument), $config) as $id) {
                    $where = strpos($html, 'id="' . $id . '"');
                    if ($where !== false && $where > $at) {
                        $early[] = $id . ' (script ' . ($n + 1) . ')';
                    }
                }
            }
        }

        return array_values(array_unique($early));
    }

    /**
     * The ids a getElementById argument names: a literal, or a path of
     * the script's data-config ($config); [name] at the end stands for
     * every value of that list. Any other argument names none here.
     *
     * @param array<mixed> $config
     * @return list<string>
     */
    private static function idsOf(string $argument, array $config): array
    {
        if (preg_match("/^'([\\w-]+)'$/", $argument, $literal) === 1) {
            return [$literal[1]];
        }
        if (preg_match('/^cfg((?:\.\w+)+)(\[\w+\])?$/', $argument, $path) !== 1) {
            return [];
        }
        $value = $config;
        foreach (explode('.', ltrim($path[1], '.')) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return [];
            }
            $value = $value[$key];
        }
        $values = ($path[2] ?? '') !== '' && is_array($value) ? array_values($value) : [$value];

        return array_values(array_filter($values, 'is_string'));
    }

    /**
     * The code of $script that runs when the script runs (see
     * idsLookedUpBeforeTheyStand()): the script without the bodies of the
     * functions that run later.
     */
    private static function runningCode(string $script): string
    {
        $script = (string) preg_replace('#^\s*//.*$#m', '', $script);
        // Every function literal: where its body opens and closes, its name.
        $functions = [];
        preg_match_all('/function\s*(\w*)\s*\([^)]*\)\s*\{/', $script, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as $i => [$head, $start]) {
            $open = $start + strlen($head) - 1;
            $close = self::closingBrace($script, $open);
            $before = rtrim(substr($script, 0, $start));
            $functions[] = [
                'name' => $found[1][$i][0],
                'open' => $open,
                'close' => $close,
                'later' => preg_match("/(addEventListener\\(\\s*'[^']*',|setTimeout\\(|\\.on\\w+\\s*=)$/", $before) === 1,
            ];
        }
        $called = [];
        do {
            $code = '';
            $from = 0;
            $skip = [];
            foreach ($functions as $function) {
                $runs = !$function['later'] && ($function['name'] === '' || isset($called[$function['name']]));
                if (!$runs) {
                    $skip[] = [$function['open'], $function['close']];
                }
            }
            usort($skip, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            foreach ($skip as [$open, $close]) {
                if ($open < $from) {
                    continue; // inside a body already left out
                }
                $code .= substr($script, $from, $open + 1 - $from);
                $from = $close;
            }
            $code .= substr($script, $from);
            $before = count($called);
            foreach ($functions as $function) {
                $name = $function['name'];
                if ($name !== '' && preg_match('/(?<![\w.])(?<!function )' . $name . '\(/', $code) === 1) {
                    $called[$name] = true;
                }
            }
        } while (count($called) > $before);

        return $code;
    }

    /** The offset of the brace that closes the one at $open, strings skipped. */
    private static function closingBrace(string $code, int $open): int
    {
        $depth = 0;
        $length = strlen($code);
        for ($i = $open; $i < $length; $i++) {
            $c = $code[$i];
            if ($c === "'" || $c === '"') {
                for ($i++; $i < $length && $code[$i] !== $c; $i++) {
                    if ($code[$i] === '\\') {
                        $i++;
                    }
                }
                continue;
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}' && --$depth === 0) {
                return $i;
            }
        }

        return $length;
    }
}
