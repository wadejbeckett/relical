<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Admin;

/**
 * The HTML of the module page (plan D6), in WHMCS's admin markup
 * (Bootstrap classes). Every text and attribute passes through e(); the
 * only markup that is not escaped is markup these methods build, so no
 * value from Plesk, WHMCS or the module's tables reaches the page raw.
 * A form is always a POST and always carries WHMCS's CSRF token.
 */
final class Html
{
    private function __construct()
    {
    }

    /** $text escaped for an HTML text node or a quoted attribute. */
    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A link; $text is escaped. */
    public static function link(string $url, string $text): string
    {
        return '<a href="' . self::e($url) . '">' . self::e($text) . '</a>';
    }

    /** A notice: $kind is success, info, warning or danger. */
    public static function notice(string $kind, string $text): string
    {
        $kind = in_array($kind, ['success', 'info', 'warning', 'danger'], true) ? $kind : 'info';

        return '<div class="alert alert-' . $kind . '">' . self::e($text) . '</div>';
    }

    /**
     * A table: $head are header texts, each row a list of cells already
     * built with cell(); $attributes of a row (id, class) are escaped.
     *
     * @param list<string> $head
     * @param list<array{cells: list<string>, attributes?: array<string, string>}> $rows
     */
    public static function table(array $head, array $rows, string $empty): string
    {
        if ($rows === []) {
            return '<p>' . self::e($empty) . '</p>';
        }
        $html = '<div class="table-responsive"><table class="table table-condensed table-striped"><thead><tr>';
        foreach ($head as $title) {
            $html .= '<th>' . self::e($title) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr' . self::attributes($row['attributes'] ?? []) . '>' . implode('', $row['cells']) . '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    /**
     * One cell: $html is markup built by this class (link(), form() ...),
     * or use text() for plain text.
     *
     * @param array<string, string> $attributes
     */
    public static function cell(string $html, array $attributes = []): string
    {
        return '<td' . self::attributes($attributes) . '>' . $html . '</td>';
    }

    /**
     * One cell of plain text.
     *
     * @param array<string, string> $attributes
     */
    public static function text(string $text, array $attributes = []): string
    {
        return self::cell(self::e($text), $attributes);
    }

    /**
     * A POST form of one button, with WHMCS's CSRF token and the hidden
     * $fields; $inputs is markup of input() fields shown before the button.
     *
     * @param array<string, string> $fields
     */
    public static function form(string $action, string $token, array $fields, string $button, string $inputs = ''): string
    {
        $html = '<form method="post" action="' . self::e($action) . '" class="form-inline" style="display:inline-block">'
            . '<input type="hidden" name="token" value="' . self::e($token) . '">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }

        return $html . $inputs . ' <button type="submit" class="btn btn-default btn-sm">' . self::e($button) . '</button></form>';
    }

    /** A text input for form(). */
    public static function input(string $name, string $placeholder, int $maxLength): string
    {
        return '<input type="text" class="form-control input-sm" name="' . self::e($name) . '" placeholder="' . self::e($placeholder)
            . '" maxlength="' . $maxLength . '">';
    }

    /**
     * The tabs: label by key, the current one marked.
     *
     * @param array<string, array{label: string, url: string}> $tabs
     */
    public static function tabs(array $tabs, string $current): string
    {
        $html = '<ul class="nav nav-tabs" role="tablist">';
        foreach ($tabs as $key => $tab) {
            $html .= '<li' . ($key === $current ? ' class="active"' : '') . '>' . self::link($tab['url'], $tab['label']) . '</li>';
        }

        return $html . '</ul>';
    }

    /** @param array<string, string> $attributes */
    private static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            if (preg_match('/^[a-z][a-z0-9-]*$/D', $name) !== 1) {
                throw new \InvalidArgumentException('not an attribute name: ' . $name);
            }
            $html .= ' ' . $name . '="' . self::e($value) . '"';
        }

        return $html;
    }
}
