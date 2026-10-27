<?php

use App\Support\Testing\FallenTests;

/**
 * P-511: reads a test run's output on stdin and prints the eleventh field of the run-log line -
 * the names of the tests that fell, or nothing at all when none did.
 *
 * A thin wrapper on purpose: the parsing lives in App\Support\Testing\FallenTests, where the
 * suite can measure it. Run inside the `app` container by tools/test-parallel.sh.
 */
require __DIR__.'/../vendor/autoload.php';

echo FallenTests::logField((string) stream_get_contents(STDIN));
