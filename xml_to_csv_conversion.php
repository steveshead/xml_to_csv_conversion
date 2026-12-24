<?php
/**
 * Streams any XML file and converts each repeating record element it finds
 * into its own CSV file (one CSV per distinct record tag, since different
 * record types typically have different field sets).
 *
 * "Record elements" are auto-detected: a tag qualifies if some single parent
 * element contains two or more of it as direct children (e.g. <item> repeated
 * inside one <items>). When repeating tags are nested, only the innermost
 * level is used: a repeating container around other records is ignored.
 *
 * Usage:
 *   php xml_to_csv_conversion.php [options] [input.xml | input_dir] [out_dir]
 *
 * With no input, converts every *.xml next to this script. Output: one CSV
 * per record tag, named <input>.<tag>.csv, written next to each input file
 * unless <out_dir> is given. Run with --help to list the options.
 *
 * For a drag-and-drop browser interface instead, run ./serve.sh.
 */

require __DIR__ . '/lib/converter.php';

const USAGE = <<<'TXT'
Usage: php xml_to_csv_conversion.php [options] [input.xml | input_dir] [out_dir]

Converts each repeating record type in the XML to its own CSV, named
<input>.<tag>.csv. With no input, converts every *.xml next to this script.
CSVs are written next to each input file unless out_dir is given.

Options:
  -a, --attributes      Also export XML attributes as columns ("@id", "title@lang")
  -n, --nested          Give nested elements their own columns ("address/street")
  -x, --xlsx            Also write an Excel workbook, <input>.xlsx, with one sheet
                        per record type; values like 012345 keep their leading zeros
  -p, --protect-formulas
                        Put an apostrophe before CSV values that a spreadsheet
                        would run as a formula (starting with = + - @)
  -h, --help            Show this help

TXT;

$flags = [
    '-a' => 'attributes', '--attributes' => 'attributes',
    '-n' => 'nested', '--nested' => 'nested',
    '-x' => 'xlsx', '--xlsx' => 'xlsx',
    '-p' => 'protect_formulas', '--protect-formulas' => 'protect_formulas',
];
$options = [];
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (isset($flags[$arg])) {
        $options[$flags[$arg]] = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo USAGE;
        exit(0);
    } elseif (strlen($arg) > 1 && $arg[0] === '-') {
        fwrite(STDERR, "Unknown option: $arg (try --help)\n");
        exit(1);
    } else {
        $args[] = $arg;
    }
}

$target = $args[0] ?? __DIR__;
$outputDirArg = $args[1] ?? null;

if (is_dir($target)) {
    $inputs = glob(rtrim($target, '/') . '/*.xml');
} elseif (is_file($target)) {
    $inputs = [$target];
} else {
    fwrite(STDERR, "Not a file or directory: $target\n");
    exit(1);
}

if (empty($inputs)) {
    fwrite(STDERR, "No XML files found in: $target\n");
    exit(1);
}

$failed = false;
foreach ($inputs as $inputPath) {
    echo "Converting $inputPath\n";
    try {
        $result = convertXml($inputPath, $outputDirArg ?? dirname($inputPath), null, $options);
    } catch (RuntimeException $e) {
        fwrite(STDERR, "  " . $e->getMessage() . "\n");
        $failed = true;
        continue;
    }

    if (empty($result['tables'])) {
        echo "  No repeating record elements found, skipping.\n";
        continue;
    }
    foreach ($result['tables'] as $tag => $table) {
        echo "  $tag records written: {$table['count']} -> {$table['path']}\n";
    }
    if ($result['xlsx'] !== null) {
        echo "  Excel workbook -> {$result['xlsx']}\n";
    }
    foreach ($result['warnings'] as $warning) {
        fwrite(STDERR, "  Warning: $warning\n");
    }
}

exit($failed ? 1 : 0);
