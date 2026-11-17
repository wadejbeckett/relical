<?php

declare(strict_types=1);

namespace Noiz\Relical;

/**
 * The one "Not available yet" pattern (SCREENS-3.md, Shared patterns): a
 * part this version does not build is shown, greyed, and says so in the
 * same words everywhere; it is never left out and never shown as working.
 * Four forms:
 *
 * - a tab whose page is not built: its page holds the one line TAB_LINE,
 *   id relical-not-available;
 * - a choice in a drop-down: the option is disabled, its label followed by
 *   SUFFIX (label());
 * - a radio, a tick or a field: shown disabled and grey, its label
 *   followed by SUFFIX (label()); a disabled button or box on the same
 *   line carries no second note;
 * - a button on its own: shown disabled, then the grey NOTE on the same
 *   line (button()).
 *
 * A greyed control is never posted as a value. The style of the grey note,
 * the disabled button and the pill relical-pill-off is the partial
 * views/scripts/index/_not-available-style.phtml, which any page includes.
 */
final class NotAvailable
{
    /** The one line of a tab page that is not built. */
    public const TAB_LINE = 'Not available yet in this version.';

    /** After the label of a disabled option, radio, tick or field. */
    public const SUFFIX = ' (not yet available)';

    /** The grey note after a disabled button, and the word of a step's pill. */
    public const NOTE = 'Not available yet';

    /** The class of the grey note after a disabled button. */
    public const NOTE_CLASS = 'relical-not-available';

    /** The class of the span that holds a disabled button and its grey note. */
    public const GREYED_CLASS = 'relical-greyed';

    /** "S3-compatible storage (not yet available)". */
    public static function label(string $label): string
    {
        return $label . self::SUFFIX;
    }

    /**
     * A disabled button of our own markup: a span with its text (never
     * empty), then the grey note on the same line, the two in one span of
     * GREYED_CLASS, so the note stands 12 px after the button whatever
     * holds the pair (SCREENS-4 X12; the rule is in
     * _not-available-style.phtml). $note is NOTE for a part
     * that is not built, or the reason a built button cannot be used yet
     * ("Add a destination first"). An empty $note prints no note: a row
     * whose pill says "Not available yet" already says it once (SCREENS-4
     * V11). The markup is escaped.
     */
    public static function button(string $text, string $id, string $note = self::NOTE): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $button = sprintf('<span class="relical-button" aria-disabled="true" id="%s">%s</span>', $e($id), $e($text));

        return $note === '' ? $button : sprintf('<span class="%s">%s <span class="%s">%s</span></span>', self::GREYED_CLASS, $button, self::NOTE_CLASS, $e($note));
    }
}
