<?php
/**
 * Record the golden corpus.
 *
 *   php tests/generate-golden.php            # every entry
 *   php tests/generate-golden.php echo.basic # one entry
 *
 * Only run this when a behaviour change is intended. The goldens are committed,
 * so regenerating is how a deliberate change is declared.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Clarity\Tests\Engine\GoldenCorpus;
use Clarity\Tests\Engine\GoldenCorpusRunner;
use Clarity\Tests\Engine\GoldenCorpusTest;

$only    = $argv[1] ?? null;
$corpus  = GoldenCorpus::all();
$written = 0;
$failed  = 0;

foreach ($corpus as $name => $definition) {
    if ($only !== null && $name !== $only) {
        continue;
    }

    $record = GoldenCorpusRunner::run($definition);

    // A recorded EXCEPTION for an entry that is not marked `errors` almost always
    // means the corpus definition is wrong (a typo in a filter name, a variable
    // left out of `vars`). Refuse rather than bake the mistake into a golden.
    if ($record['error'] !== null && empty($definition['errors'])) {
        \fwrite(\STDERR, "REFUSED {$name}: unexpected error — {$record['error']['class']}: {$record['error']['message']}\n");
        $failed++;
        continue;
    }

    GoldenCorpusTest::writeGolden($name, $record);
    $written++;

    $status = $record['error'] !== null ? 'error' : ($record['output'] !== null ? 'ok' : 'compiled-only');
    echo "  {$status}\t{$name}\n";
}

echo "\nWrote {$written} golden(s).";
if ($failed > 0) {
    echo " {$failed} refused.";
}
echo "\n";

exit($failed > 0 ? 1 : 0);
