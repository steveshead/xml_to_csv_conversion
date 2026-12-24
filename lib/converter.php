<?php
/**
 * Shared XML -> CSV conversion logic, used by both the command-line script
 * (xml_to_csv_conversion.php) and the web interface (web/).
 *
 * Each repeating record element in the XML becomes its own CSV, since
 * different record types typically have different field sets. Optionally,
 * an Excel workbook is written too, with one sheet per record type.
 */

require_once __DIR__ . '/xlsx.php';

/**
 * Escape character for fputcsv/fgetcsv. An empty string turns PHP's
 * non-standard backslash escaping off, so output follows RFC 4180 (quotes
 * inside values are doubled, nothing else). PHP before 7.4 doesn't accept an
 * empty string; there, NUL has the same effect, since it can't occur in XML.
 */
const CSV_ESCAPE = PHP_VERSION_ID >= 70400 ? '' : "\0";

/**
 * Converts one XML file. Writes <base>.<tag>.csv into $outputDir for each
 * detected record tag and returns:
 *
 *   [
 *     'tables'   => [tag => ['path' => ..., 'count' => ...]],
 *     'xlsx'     => path of the workbook, or null,
 *     'warnings' => [message, ...],
 *   ]
 *
 * 'tables' is empty if the file has no repeating records.
 *
 * Options (all off by default):
 *   attributes        Export XML attributes as columns: the record element's
 *                     own as "@name", a field's as "field@name".
 *                     Namespace declarations (xmlns) are always skipped.
 *   nested            Give each nested element its own column, named by its
 *                     path ("address/street"), instead of joining its text
 *                     into the record's direct child that contains it.
 *   protect_formulas  Prefix values that a spreadsheet would run as a
 *                     formula (starting with = + - @, tab or carriage return,
 *                     other than plain numbers) with an apostrophe in CSVs.
 *   xlsx              Also write <base>.xlsx. Requires the zip extension.
 *
 * @throws RuntimeException if the XML is malformed or output can't be written.
 */
function convertXml(string $inputPath, string $outputDir, ?string $baseName = null, array $options = []): array
{
    $options += ['attributes' => false, 'nested' => false, 'protect_formulas' => false, 'xlsx' => false];
    $result = ['tables' => [], 'xlsx' => null, 'warnings' => []];

    $recordTags = detectRecordTags($inputPath);
    if (empty($recordTags)) {
        return $result;
    }

    if ($options['xlsx'] && !class_exists('ZipArchive')) {
        throw new RuntimeException("Excel output needs PHP's zip extension, which isn't enabled.");
    }

    $base = $baseName ?? pathinfo($inputPath, PATHINFO_FILENAME);
    $outputDir = rtrim($outputDir, '/');
    $outputs = [];
    foreach ($recordTags as $tag) {
        // Tags can contain characters like ':' (namespaces) that aren't
        // safe in file names.
        $safeTag = preg_replace('/[^A-Za-z0-9._-]/', '_', $tag);
        $outputs[$tag] = "{$outputDir}/{$base}.{$safeTag}.csv";
    }

    // Pass 1: discover each record type's full set of field names, in
    // first-seen order, so the CSV header covers every column even when
    // individual records omit optional fields. For Excel, also note which
    // columns hold only plain numbers.
    $fields = array_fill_keys($recordTags, []);
    $notNumeric = array_fill_keys($recordTags, []);

    streamRecords($inputPath, $recordTags, $options, function (string $tag, array $record) use (&$fields, &$notNumeric, $options) {
        foreach ($record as $field => $value) {
            $fields[$tag][$field] = true;
            if ($options['xlsx'] && $value !== '' && !isPlainNumber($value)) {
                $notNumeric[$tag][$field] = true;
            }
        }
    });

    foreach ($fields as $tag => $fieldSet) {
        $fields[$tag] = array_keys($fieldSet);
    }

    // Pass 2: stream again, writing each record as a CSV row (and Excel row)
    // now that the headers are known.
    $handles = [];
    $xlsx = null;
    $sheets = [];
    $counts = array_fill_keys($recordTags, 0);

    try {
        foreach ($outputs as $tag => $path) {
            $fh = @fopen($path, 'w');
            if ($fh === false) {
                throw new RuntimeException("Could not open output file for writing: $path");
            }
            $handles[$tag] = $fh;
            fputcsv($fh, $fields[$tag], ',', '"', CSV_ESCAPE);
        }

        if ($options['xlsx']) {
            $xlsx = new XlsxWriter("{$outputDir}/{$base}.xlsx");
            foreach ($recordTags as $tag) {
                $numeric = [];
                foreach ($fields[$tag] as $i => $field) {
                    $numeric[$i] = !isset($notNumeric[$tag][$field]);
                }
                $sheets[$tag] = $xlsx->addSheet($tag, $fields[$tag], $numeric);
            }
        }

        streamRecords($inputPath, $recordTags, $options, function (string $tag, array $record) use ($fields, $handles, &$counts, &$xlsx, $sheets, $options, &$result) {
            $row = [];
            foreach ($fields[$tag] as $field) {
                $row[] = $record[$field] ?? '';
            }

            if ($xlsx !== null) {
                try {
                    $xlsx->addRow($sheets[$tag], $row);
                } catch (OverflowException $e) {
                    // Too big for Excel: carry on with the CSVs alone.
                    $xlsx->discard();
                    $xlsx = null;
                    $result['warnings'][] = $e->getMessage() . ' The Excel file was skipped; the CSVs are complete.';
                }
            }

            if ($options['protect_formulas']) {
                $row = array_map('protectFormula', $row);
            }
            fputcsv($handles[$tag], $row, ',', '"', CSV_ESCAPE);
            $counts[$tag]++;
        });

        if ($xlsx !== null) {
            $xlsx->close();
            $result['xlsx'] = $xlsx->path();
            foreach ($xlsx->warnings() as $warning) {
                $result['warnings'][] = $warning;
            }
        }
    } catch (Exception $e) {
        if ($xlsx !== null) {
            $xlsx->discard();
        }
        throw $e;
    } finally {
        foreach ($handles as $fh) {
            fclose($fh);
        }
    }

    foreach ($counts as $tag => $count) {
        $result['tables'][$tag] = ['path' => $outputs[$tag], 'count' => $count];
    }
    return $result;
}

/**
 * Lightweight structural pass: a tag is a "record" if some single instance
 * of its parent contains two or more of it as a direct-child sibling (e.g.
 * <item> under one <items>). Matching by sibling repetition, rather than
 * by raw document-wide tag counts, avoids false positives from leaf field
 * names (like <id>) that happen to recur across different record types.
 *
 * Only the innermost repeating level is kept: a candidate that contains
 * another candidate anywhere beneath it is dropped, since converting it
 * would consume the inner records and leave their CSV empty.
 *
 * @throws RuntimeException if the XML is malformed.
 */
function detectRecordTags(string $inputPath): array
{
    $recordTags = [];
    $descendantsOf = [];
    $stack = [];

    $reader = openXml($inputPath);

    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT) {
            $name = $reader->name;

            if (!empty($stack)) {
                $top = count($stack) - 1;
                $stack[$top]['childCounts'][$name] = ($stack[$top]['childCounts'][$name] ?? 0) + 1;
                if ($reader->isEmptyElement) {
                    $stack[$top]['descendants'][$name] = true;
                }
            }

            if (!$reader->isEmptyElement) {
                $stack[] = ['name' => $name, 'childCounts' => [], 'descendants' => []];
            }
        } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
            $frame = array_pop($stack);
            foreach ($frame['childCounts'] as $childTag => $count) {
                if ($count >= 2) {
                    $recordTags[$childTag] = true;
                }
            }

            // Remember every tag name seen beneath this tag, and pass this
            // subtree's names up to the parent.
            $descendantsOf[$frame['name']] = ($descendantsOf[$frame['name']] ?? []) + $frame['descendants'];
            if (!empty($stack)) {
                $top = count($stack) - 1;
                $stack[$top]['descendants'] += $frame['descendants'] + [$frame['name'] => true];
            }
        }
    }
    closeXml($reader);

    foreach (array_keys($recordTags) as $tag) {
        // A tag nested inside itself doesn't count as containing another
        // record type.
        $nested = array_intersect_key($descendantsOf[$tag] ?? [], $recordTags);
        unset($nested[$tag]);
        if (!empty($nested)) {
            unset($recordTags[$tag]);
        }
    }

    return array_keys($recordTags);
}

/**
 * Streams the file and calls $onRecord($tag, $fields) for each record
 * element, where $fields is a flat [column => text] map. A record that
 * contains another record element (a tag nested inside itself) is skipped,
 * so only the innermost level is reported.
 *
 * Columns are the record's direct child elements. With the 'nested' option,
 * each element below the record that holds text, or is empty, gets its own
 * column named by its path instead ("address/street"); without it, text in
 * deeper elements is joined into the direct child that contains it.
 * Attributes are added as described in convertXml().
 *
 * @throws RuntimeException if the XML is malformed.
 */
function streamRecords(string $inputPath, array $recordTags, array $options, callable $onRecord)
{
    $isRecord = array_fill_keys($recordTags, true);
    $withAttributes = !empty($options['attributes']);
    $nested = !empty($options['nested']);
    $frames = [];

    $reader = openXml($inputPath);

    while ($reader->read()) {
        $top = count($frames) - 1;
        $type = $reader->nodeType;

        if ($type === XMLReader::ELEMENT) {
            $name = $reader->name;

            if (isset($isRecord[$name])) {
                if ($top >= 0) {
                    $frames[$top]['hasNestedRecord'] = true;
                }
                $recordFields = $withAttributes ? readAttributes($reader, '@') : [];
                if ($reader->isEmptyElement) {
                    $onRecord($name, $recordFields);
                } else {
                    $frames[] = [
                        'tag' => $name,
                        'depth' => $reader->depth,
                        'fields' => $recordFields,
                        'current' => null,    // column that receives text
                        'open' => [],         // nested mode: open elements below the record
                        'hasNestedRecord' => false,
                    ];
                }
                continue;
            }
            if ($top < 0) {
                continue;
            }
            $frame = &$frames[$top];

            if ($nested) {
                $parent = count($frame['open']) - 1;
                $column = $parent >= 0 ? $frame['open'][$parent]['column'] . '/' . $name : $name;
                if ($parent >= 0) {
                    $frame['open'][$parent]['hasChild'] = true;
                }
                if ($withAttributes) {
                    appendFields($frame['fields'], readAttributes($reader, $column . '@'));
                }
                if ($reader->isEmptyElement) {
                    $frame['fields'][$column] = $frame['fields'][$column] ?? '';
                } else {
                    $frame['open'][] = ['column' => $column, 'hasChild' => false];
                    $frame['current'] = $column;
                }
            } elseif ($reader->depth === $frame['depth'] + 1) {
                $frame['current'] = $name;
                $frame['fields'][$name] = $frame['fields'][$name] ?? '';
                if ($withAttributes) {
                    // A field repeated within one record has its values
                    // joined, the same as its text.
                    appendFields($frame['fields'], readAttributes($reader, $name . '@'));
                }
            }
            unset($frame);
        } elseif ($type === XMLReader::TEXT || $type === XMLReader::CDATA) {
            if ($top >= 0 && $frames[$top]['current'] !== null) {
                $column = $frames[$top]['current'];
                $frames[$top]['fields'][$column] = ($frames[$top]['fields'][$column] ?? '') . $reader->value;
            }
        } elseif ($type === XMLReader::END_ELEMENT && $top >= 0) {
            if ($reader->depth === $frames[$top]['depth']) {
                $frame = array_pop($frames);
                if (!$frame['hasNestedRecord']) {
                    $onRecord($frame['tag'], $frame['fields']);
                }
            } elseif ($nested) {
                // Leaving an element below the record: an element with no
                // child elements is a leaf and always gets a column, even
                // when empty. Text after it belongs to its parent again.
                $closed = array_pop($frames[$top]['open']);
                if ($closed !== null && !$closed['hasChild']) {
                    $frames[$top]['fields'][$closed['column']] = $frames[$top]['fields'][$closed['column']] ?? '';
                }
                $parent = count($frames[$top]['open']) - 1;
                $frames[$top]['current'] = $parent >= 0 ? $frames[$top]['open'][$parent]['column'] : null;
            }
        }
    }
    closeXml($reader);
}

/** Adds $new to $fields, joining onto any value already there. */
function appendFields(array &$fields, array $new)
{
    foreach ($new as $column => $value) {
        $fields[$column] = ($fields[$column] ?? '') . $value;
    }
}

/**
 * Returns the current element's attributes as [$prefix . name => value],
 * skipping namespace declarations, and leaves the reader on the element.
 */
function readAttributes(XMLReader $reader, string $prefix): array
{
    $attributes = [];
    if ($reader->hasAttributes) {
        while ($reader->moveToNextAttribute()) {
            if ($reader->name === 'xmlns' || $reader->prefix === 'xmlns') {
                continue;
            }
            $attributes[$prefix . $reader->name] = $reader->value;
        }
        $reader->moveToElement();
    }
    return $attributes;
}

/**
 * True for a plain decimal number that a spreadsheet can store exactly:
 * optional minus sign, no leading zeros (so IDs like 012345 stay text), and
 * at most 15 significant digits.
 */
function isPlainNumber(string $value): bool
{
    if (!preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/', $value)) {
        return false;
    }
    $digits = ltrim(str_replace(['-', '.'], '', $value), '0');
    return strlen($digits) <= 15;
}

/**
 * Prefixes a value that a spreadsheet would treat as a formula with an
 * apostrophe, which spreadsheets show as plain text. Plain numbers such as
 * -12.50 or +5 are left alone.
 */
function protectFormula(string $value): string
{
    if ($value !== '' && strpos("=+-@\t\r", $value[0]) !== false
        && !preg_match('/^[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)$/', $value)) {
        return "'" . $value;
    }
    return $value;
}

/**
 * Opens a file for streaming, with libxml errors collected rather than
 * printed as warnings, so closeXml() can report them.
 */
function openXml(string $path): XMLReader
{
    libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = new XMLReader();
    if (!$reader->open($path)) {
        throw new RuntimeException("Could not open XML file: $path");
    }
    return $reader;
}

/**
 * Closes the reader and throws if libxml hit a parse error while streaming.
 * Without this check, a truncated or broken file would quietly produce
 * partial CSVs.
 */
function closeXml(XMLReader $reader)
{
    $reader->close();
    $errors = libxml_get_errors();
    libxml_clear_errors();
    foreach ($errors as $error) {
        if ($error->level >= LIBXML_ERR_ERROR) {
            throw new RuntimeException(sprintf(
                'Invalid XML (line %d): %s',
                $error->line,
                trim($error->message)
            ));
        }
    }
}
