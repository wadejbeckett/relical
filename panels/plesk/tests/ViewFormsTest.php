<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use PHPUnit\Framework\TestCase;

/**
 * One Plesk form on a page. Plesk gives every pm_Form_Simple the same
 * element ids (btn-send, btn-cancel, the forgery token), and each form's
 * own script finds its button by the id btn-send: with two forms on a
 * page the second script dresses the first form's button, so one button
 * reads the other's title and the other is an empty stub.
 */
final class ViewFormsTest extends TestCase
{
    private const VIEWS = __DIR__ . '/../plib/views/scripts/';

    /**
     * The pages that keep two Plesk forms, each with the reason. Both are
     * 0.3.0 pages that this build does not change; they are replaced in a
     * later slice.
     */
    private const AS_BUILT = [
        // The 0.3.0 settings page as built: its settings form and its
        // archive form. Replaced in slice 7.
        'index/settings.phtml' => ['settingsForm', 'archiveForm'],
        // The 0.3.0 page of one subscription, unchanged since 0.3.0: its
        // switches and its settings form.
        'index/subscription.phtml' => ['switchesForm', 'settingsForm'],
    ];

    /**
     * The view properties a script echoes that hold a Plesk form: every
     * `echo $this->...Form` or `echo $this->form`, each name once.
     *
     * @return list<string>
     */
    private static function echoedForms(string $source): array
    {
        preg_match_all('/echo\s+\$this->(\w*[Ff]orm)\b/', $source, $m);

        return array_values(array_unique($m[1]));
    }

    /** @return array<string, string> path below views/scripts => source */
    private static function scripts(): array
    {
        $out = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::VIEWS, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'phtml') {
                $out[substr($file->getPathname(), strlen(self::VIEWS))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($out);

        return $out;
    }

    public function testNoViewScriptEchoesMoreThanOnePleskForm(): void
    {
        $scripts = self::scripts();
        self::assertArrayHasKey('jobs/edit.phtml', $scripts, 'the scan reads the view scripts');
        foreach ($scripts as $path => $source) {
            $forms = self::echoedForms($source);
            if (isset(self::AS_BUILT[$path])) {
                self::assertSame(self::AS_BUILT[$path], $forms, $path . ' is kept as built');
                continue;
            }
            self::assertLessThanOrEqual(1, count($forms), $path . ' echoes the Plesk forms ' . implode(', ', $forms));
        }
    }
}
