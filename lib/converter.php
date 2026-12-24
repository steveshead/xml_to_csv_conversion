<?php
/**
 * Shared XML -> CSV conversion logic, used by both the command-line script
 * (xml_to_csv_conversion.php) and the web interface (web/).
 *
 * Each repeating record element in the XML becomes its own CSV, since
 * different record types typically have different field sets.
 */

/**
 * Converts one XML file. Writes <base>.<tag>.csv into $outputDir for each
 * detected record tag and returns [tag => ['path' => ..., 'count' => ...]].
 * Returns an empty array if the file has no repeating records.
 *
 * With $includeAttributes, XML attributes become columns too: the record
 * element's own attributes as "@name", and a field's attributes as
 * "field@name". Namespace declarations (xmlns) are always skipped.
 *
 * @throws RuntimeException if the XML is malformed or output can't be written.
 */
function convertXmlToCsv(
    string $inputPath,
    string $outputDir,
    ?string $baseName = null,
    bool $includeAttributes = false
): array {
    $recordTags = detectRecordTags($inputPath);
    if (empty($recordTags)) {
        return [];
    }

    $base = $baseName ?? pathinfo($inputPath, PATHINFO_FILENAME);
    $outputs = [];
    foreach ($recordTags as $tag) {
        // Tags can contain characters like ':' (namespaces) that aren't
        // safe in file names.
        $safeTag = preg_replace('/[^A-Za-z0-9._-]/', '_', $tag);
        $outputs[$tag] = rtrim($outputDir, '/') . "/{$base}.{$safeTag}.csv";
    }

    // Pass 1: discover each record type's full set of field names, in
    // first-seen order, so the CSV header covers every column even when
    // individual records omit optional fields.
    $fields = array_fill_keys($recordTags, []);

    streamRecords($inputPath, $recordTags, $includeAttributes, function (string $tag, array $record) use (&$fields) {
        foreach (array_keys($record) as $field) {
            $fields[$tag][$field] = true;
        }
    });

    foreach ($fields as $tag => $fieldSet) {
        $fields[$tag] = array_keys($fieldSet);
    }

    // Pass 2: stream again, writing each record as a CSV row now that the
    // headers are known.
    $handles = [];
    foreach ($outputs as $tag => $path) {
        $fh = @fopen($path, 'w');
        if ($fh === false) {
            foreach ($handles as $open) {
                fclose($open);
            }
            throw new RuntimeException("Could not open output file for writing: $path");
        }
        fputcsv($fh, $fields[$tag], ',', '"', '\\');
        $handles[$tag] = $fh;
    }

    $counts = array_fill_keys($recordTags, 0);

    try {
        streamRecords($inputPath, $recordTags, $includeAttributes, function (string $tag, array $record) use ($fields, $handles, &$counts) {
            $row = [];
            foreach ($fields[$tag] as $field) {
                $row[] = $record[$field] ?? '';
            }
            fputcsv($handles[$tag], $row, ',', '"', '\\');
            $counts[$tag]++;
        });
    } finally {
        foreach ($handles as $fh) {
            fclose($fh);
        }
    }

    $results = [];
    foreach ($counts as $tag => $count) {
        $results[$tag] = ['path' => $outputs[$tag], 'count' => $count];
    }
    return $results;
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
 * element, where $fields is its direct child elements as a flat
 * [name => text] map. A record that contains another record element (a tag
 * nested inside itself) is skipped, so only the innermost level is reported.
 *
 * With $includeAttributes, attributes are added to $fields as described in
 * convertXmlToCsv().
 *
 * @throws RuntimeException if the XML is malformed.
 */
function streamRecords(string $inputPath, array $recordTags, bool $includeAttributes, callable $onRecord)
{
    $isRecord = array_fill_keys($recordTags, true);
    $frames = [];

    $reader = openXml($inputPath);

    while ($reader->read()) {
        $top = count($frames) - 1;

        if ($reader->nodeType === XMLReader::ELEMENT) {
            $name = $reader->name;

            if (isset($isRecord[$name])) {
                if ($top >= 0) {
                    $frames[$top]['hasNestedRecord'] = true;
                }
                $recordFields = $includeAttributes ? readAttributes($reader, '@') : [];
                if ($reader->isEmptyElement) {
                    $onRecord($name, $recordFields);
                } else {
                    $frames[] = [
                        'tag' => $name,
                        'depth' => $reader->depth,
                        'fields' => $recordFields,
                        'currentField' => null,
                        'hasNestedRecord' => false,
                    ];
                }
            } elseif ($top >= 0 && $reader->depth === $frames[$top]['depth'] + 1) {
                $frames[$top]['currentField'] = $name;
                $frames[$top]['fields'][$name] = $frames[$top]['fields'][$name] ?? '';
                if ($includeAttributes) {
                    // A field repeated within one record has its values
                    // joined, the same as its text.
                    foreach (readAttributes($reader, $name . '@') as $column => $value) {
                        $frames[$top]['fields'][$column] = ($frames[$top]['fields'][$column] ?? '') . $value;
                    }
                }
            }
        } elseif ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) {
            if ($top >= 0 && $frames[$top]['currentField'] !== null) {
                $frames[$top]['fields'][$frames[$top]['currentField']] .= $reader->value;
            }
        } elseif ($reader->nodeType === XMLReader::END_ELEMENT
            && $top >= 0 && $reader->depth === $frames[$top]['depth']) {
            $frame = array_pop($frames);
            if (!$frame['hasNestedRecord']) {
                $onRecord($frame['tag'], $frame['fields']);
            }
        }
    }
    closeXml($reader);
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
