<?php

declare(strict_types=1);

/*
 * The Plesk SDK's exception, for tests that throw what the SDK throws: a
 * pm_Exception whose only parent is Exception (as the Docker image showed
 * for pm_Domain::getByDomainId of a missing id).
 */
if (!class_exists('pm_Exception', false)) {
    class pm_Exception extends Exception
    {
    }
}
