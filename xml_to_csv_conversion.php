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
 *   php xml_to_csv_conversion.php                   # convert every *.xml next to this script
 *   php xml_to_csv_conversion.php <input.xml>        # convert one file
 *   php xml_to_csv_conversion.php <input_dir>        # convert every *.xml in a directory
 *   php xml_to_csv_conversion.php <input> <out_dir>  # write CSVs into out_dir instead
 *
 * Add --attributes (or -a) anywhere to also export XML attributes as
 * columns: "@name" for the record's own attributes, "field@name" for a
 * field's attributes.
 *
 * Output: one CSV per detected record tag, named <input>.<tag>.csv,
 * written next to each input file unless <out_dir> is given.
 *
 * For a drag-and-drop browser interface instead, run ./serve.sh.
 */

require __DIR__ . '/lib/converter.php';

$includeAttributes = false;
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--attributes' || $arg === '-a') {
        $includeAttributes = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php xml_to_csv_conversion.php [--attributes] [input.xml|input_dir] [out_dir]\n";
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
        $results = convertXmlToCsv($inputPath, $outputDirArg ?? dirname($inputPath), null, $includeAttributes);
    } catch (RuntimeException $e) {
        fwrite(STDERR, "  " . $e->getMessage() . "\n");
        $failed = true;
        continue;
    }

    if (empty($results)) {
        echo "  No repeating record elements found, skipping.\n";
        continue;
    }
    foreach ($results as $tag => $result) {
        echo "  $tag records written: {$result['count']} -> {$result['path']}\n";
    }
}

exit($failed ? 1 : 0);
