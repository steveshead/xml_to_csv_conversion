<?php
/**
 * Minimal streaming writer for Excel (.xlsx) workbooks: one sheet per table,
 * a bold, frozen header row, and cells stored either as numbers or as text.
 *
 * Text cells use the "@" (Text) format, so Excel keeps values such as
 * 012345 exactly as written instead of dropping the leading zero, and won't
 * reinterpret them when someone edits the cell. Values are stored as data,
 * never as formulas, so a value like "=SUM(A1)" can't run.
 *
 * Rows are written to temporary files as they arrive and zipped on close(),
 * so memory use stays flat however large the table. Needs the zip extension.
 */
class XlsxWriter
{
    const MAX_ROWS = 1048576;
    const MAX_COLUMNS = 16384;
    const MAX_CELL_LENGTH = 32767;

    const STYLE_NUMBER = 0;
    const STYLE_TEXT = 1;
    const STYLE_HEADER = 2;

    /** @var string */
    private $path;
    /** @var string */
    private $tempDir;
    /** @var array[] */
    private $sheets = [];
    /** @var string[] */
    private $warnings = [];
    /** @var bool */
    private $truncatedCells = false;

    public function __construct(string $path)
    {
        $this->path = $path;
        $this->tempDir = $path . '.parts';
        if (!is_dir($this->tempDir) && !@mkdir($this->tempDir, 0700, true)) {
            throw new RuntimeException("Could not create a temporary folder for the Excel file: {$this->tempDir}");
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return string[] */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Starts a sheet and writes its header row. $numeric[$i] says whether
     * column $i holds numbers (true) or text (false). Returns the sheet's
     * index for addRow().
     */
    public function addSheet(string $name, array $header, array $numeric): int
    {
        if (count($header) > self::MAX_COLUMNS) {
            throw new OverflowException(sprintf(
                'The "%s" records have %d columns; Excel allows at most %d.',
                $name, count($header), self::MAX_COLUMNS
            ));
        }

        $index = count($this->sheets);
        $file = sprintf('%s/sheet%d.xml', $this->tempDir, $index + 1);
        $fh = @fopen($file, 'w');
        if ($fh === false) {
            throw new RuntimeException("Could not write the Excel file: $file");
        }

        $columns = [];
        foreach (array_keys($header) as $i) {
            $columns[$i] = self::columnLetters($i);
        }

        fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '<selection pane="bottomLeft"/>'
            . '</sheetView></sheetViews>'
            . '<sheetData>');

        $this->sheets[$index] = [
            'name' => $this->uniqueSheetName($name),
            'file' => $file,
            'handle' => $fh,
            'columns' => $columns,
            'numeric' => array_values($numeric),
            'rows' => 0,
        ];
        $this->writeRow($index, array_values($header), true);
        return $index;
    }

    /** @throws OverflowException if the sheet would exceed Excel's row limit. */
    public function addRow(int $sheet, array $values)
    {
        if ($this->sheets[$sheet]['rows'] >= self::MAX_ROWS) {
            throw new OverflowException(sprintf(
                'The "%s" records have more rows than Excel allows (%s).',
                $this->sheets[$sheet]['name'], number_format(self::MAX_ROWS - 1)
            ));
        }
        $this->writeRow($sheet, array_values($values), false);
    }

    /** Finishes every sheet and writes the .xlsx file. */
    public function close()
    {
        foreach ($this->sheets as &$sheet) {
            fwrite($sheet['handle'], '</sheetData></worksheet>');
            fclose($sheet['handle']);
            $sheet['handle'] = null;
        }
        unset($sheet);

        if ($this->truncatedCells) {
            $this->warnings[] = sprintf(
                'Some values were longer than Excel allows in one cell (%s characters) and were cut short in the Excel file. The CSVs have them in full.',
                number_format(self::MAX_CELL_LENGTH)
            );
        }

        @unlink($this->path);
        $zip = new ZipArchive();
        if ($zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->removeTempFiles();
            throw new RuntimeException("Could not write the Excel file: {$this->path}");
        }
        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        foreach ($this->sheets as $i => $sheet) {
            $zip->addFile($sheet['file'], sprintf('xl/worksheets/sheet%d.xml', $i + 1));
        }
        $ok = $zip->close();
        $this->removeTempFiles();
        if (!$ok) {
            @unlink($this->path);
            throw new RuntimeException("Could not write the Excel file: {$this->path}");
        }
    }

    /** Abandons the workbook and removes everything written so far. */
    public function discard()
    {
        foreach ($this->sheets as &$sheet) {
            if ($sheet['handle'] !== null) {
                fclose($sheet['handle']);
                $sheet['handle'] = null;
            }
        }
        unset($sheet);
        $this->removeTempFiles();
        @unlink($this->path);
    }

    private function writeRow(int $index, array $values, bool $isHeader)
    {
        $sheet = &$this->sheets[$index];
        $rowNumber = ++$sheet['rows'];
        $xml = '<row r="' . $rowNumber . '">';

        foreach ($values as $i => $value) {
            $value = (string)$value;
            if ($value === '' || !isset($sheet['columns'][$i])) {
                continue;
            }
            $ref = $sheet['columns'][$i] . $rowNumber;

            if (!$isHeader && $sheet['numeric'][$i]) {
                $xml .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
                continue;
            }

            // XML 1.1 allows control characters that an .xlsx can't hold.
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
            if ($this->length($value) > self::MAX_CELL_LENGTH) {
                $value = $this->truncate($value, self::MAX_CELL_LENGTH);
                $this->truncatedCells = true;
            }
            $style = $isHeader ? self::STYLE_HEADER : self::STYLE_TEXT;
            $xml .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
                . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</t></is></c>';
        }

        fwrite($sheet['handle'], $xml . '</row>');
    }

    /** 0 -> A, 25 -> Z, 26 -> AA, ... */
    private static function columnLetters(int $index): string
    {
        $letters = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26) . $letters;
        }
        return $letters;
    }

    /** Excel sheet names: at most 31 characters, none of []:*?/\, unique. */
    private function uniqueSheetName(string $name): string
    {
        $clean = trim(preg_replace('/[\[\]:*?\/\\\\]/', '_', $name), "' ");
        if ($clean === '') {
            $clean = 'Sheet';
        }
        $taken = array_map('strtolower', array_column($this->sheets, 'name'));
        $candidate = $this->truncate($clean, 31);
        for ($n = 2; in_array(strtolower($candidate), $taken, true); $n++) {
            $suffix = " ($n)";
            $candidate = $this->truncate($clean, 31 - strlen($suffix)) . $suffix;
        }
        return $candidate;
    }

    private function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    private function truncate(string $value, int $length): string
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $length, 'UTF-8') : substr($value, 0, $length);
    }

    private function removeTempFiles()
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    private function contentTypesXml(): string
    {
        $overrides = '';
        foreach (array_keys($this->sheets) as $i) {
            $overrides .= sprintf(
                '<Override PartName="/xl/worksheets/sheet%d.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>',
                $i + 1
            );
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $overrides
            . '</Types>';
    }

    private function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbookXml(): string
    {
        $sheets = '';
        foreach ($this->sheets as $i => $sheet) {
            $sheets .= sprintf(
                '<sheet name="%s" sheetId="%d" r:id="rId%d"/>',
                htmlspecialchars($sheet['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                $i + 1,
                $i + 1
            );
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets></workbook>';
    }

    private function workbookRelsXml(): string
    {
        $rels = '';
        foreach (array_keys($this->sheets) as $i) {
            $rels .= sprintf(
                '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet%d.xml"/>',
                $i + 1,
                $i + 1
            );
        }
        $rels .= sprintf(
            '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>',
            count($this->sheets) + 1
        );
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels . '</Relationships>';
    }

    /** Styles: 0 = default (numbers), 1 = text "@", 2 = bold text header. */
    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="49" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }
}
