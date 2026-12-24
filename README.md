# XML to CSV Converter

Converts XML files to CSV and Excel without needing to know the file's
structure. It finds the repeating record elements on its own and writes one CSV
per record type, plus an optional Excel workbook with a sheet for each. Use it from a drag-and-drop page in your browser, from the command line,
or deploy it to the web so your team can use it without installing anything
(see [DEPLOY.md](DEPLOY.md)).

## Requirements

- PHP 7.1 or later
- The `XMLReader` extension, which ships with PHP and is enabled by default
- For Excel output and the "Download all CSVs (.zip)" button: the `zip`
  extension (CSV downloads work without it)

## Web interface

<img src="docs/web-interface.png" alt="The web interface after converting examples/library.xml: a drag-and-drop area, the conversion options, and the two resulting CSVs with an open preview of library.book.csv and buttons to download as Excel, download all CSVs, or delete the files" width="640">

The simplest way to use it. From the project folder, run:

```sh
./serve.sh
```

On Windows, double-click `serve.bat` instead, or run it from a Command Prompt.

Then open <http://localhost:8080>, drag one or more XML files onto the page
(or click **Choose files**), and download the results:

- **Download as Excel (.xlsx)**: one workbook with a sheet per record type. Use
  this if people will open the data in Excel (see [Excel output](#excel-output)).
- **Download** next to each CSV, or **Download all CSVs (.zip)**.
- **Preview** shows a CSV's columns and first few rows before downloading.

Tick any of the options before adding files:
[XML attributes](#xml-attributes), [nested columns](#nested-elements) and
[formula protection](#formula-protection).

Options, for both `serve.sh` and `serve.bat`:

| Variable       | Default     | Purpose                                             |
|----------------|-------------|-----------------------------------------------------|
| `PORT`         | `8080`      | Port to listen on                                   |
| `MAX_UPLOAD`   | `1G`        | Largest XML file accepted                           |
| `HOST`         | `127.0.0.1` | Set to `0.0.0.0` to allow other machines to connect |
| `APP_PASSWORD` | (none)      | Password other machines must enter                  |

For example: `PORT=9000 MAX_UPLOAD=2G ./serve.sh`. On Windows, run
`set PORT=9000` in the Command Prompt first, then `serve.bat`.

Excel output and the zip button need PHP's `zip` extension. If it isn't
enabled (common on Windows, where you turn it on with `extension=zip` in
`php.ini`), those buttons are hidden and each CSV can still be downloaded on
its own.

Everything runs on your own machine and nothing is sent anywhere else. The
uploaded XML is deleted as soon as it's converted. The converted files are kept
in your system's temp folder for an hour, then deleted, or straight away when
you click **Delete files**. To change how long they're kept, set
`RETENTION_MINUTES` (see [Data retention](DEPLOY.md#data-retention)).

You never need a password on your own machine. To share it with others on your
network, set both `HOST` and a password, for example
`HOST=0.0.0.0 APP_PASSWORD=choose-one ./serve.sh`. Without a password, other
machines are turned away.

## Deploying to the web

To put the converter on a server so others can use it from their browsers, see
[DEPLOY.md](DEPLOY.md). It covers:

- **Container hosts** (Render, Railway, Fly.io, Google Cloud Run, or any server
  with Docker) using the included `Dockerfile`.
- **Ordinary PHP hosting** (Apache, nginx, cPanel-style shared hosting).

A web deployment asks for a password (`APP_PASSWORD`) and won't serve anyone
until one is set, unless you explicitly choose to make it public.

## Command line

```sh
php xml_to_csv_conversion.php                   # convert every *.xml next to the script
php xml_to_csv_conversion.php <input.xml>       # convert one file
php xml_to_csv_conversion.php <input_dir>       # convert every *.xml in a directory
php xml_to_csv_conversion.php <input> <out_dir> # write the CSVs to out_dir instead
```

Options can go anywhere on the line:

| Option                     | Effect                                                         |
|----------------------------|----------------------------------------------------------------|
| `-x`, `--xlsx`             | Also write an Excel workbook, `<input>.xlsx` ([Excel output](#excel-output)) |
| `-a`, `--attributes`       | Export XML attributes as columns ([XML attributes](#xml-attributes)) |
| `-n`, `--nested`           | Give nested elements their own columns ([Nested elements](#nested-elements)) |
| `-p`, `--protect-formulas` | Neutralise spreadsheet formulas in CSVs ([Formula protection](#formula-protection)) |
| `-h`, `--help`             | List the options                                               |

Each CSV is named `<input>.<tag>.csv` and is written next to its input file
unless you pass `<out_dir>`. If a file with that name already exists, it is
overwritten. A file that isn't valid XML is reported as an error and the script
exits with status 1.

CSVs follow the standard CSV format (RFC 4180): values containing commas,
quotes, line breaks or spaces are wrapped in double quotes, and a quote inside a
value is doubled.

## Example

Given [`examples/library.xml`](examples/library.xml):

```xml
<library>
  <books>
    <book><title>Dune</title><author>Frank Herbert</author><year>1965</year></book>
    <book><title>Emma</title><author>Jane Austen</author></book>
  </books>
  <members>
    <member><name>Ana</name><joined>2024-03-01</joined></member>
    <member><name>Ben</name><joined>2025-07-19</joined></member>
  </members>
</library>
```

running `php xml_to_csv_conversion.php examples/library.xml` writes two files
to `examples/`.

`library.book.csv`:

```csv
title,author,year
Dune,"Frank Herbert",1965
Emma,"Jane Austen",
```

`library.member.csv`:

```csv
name,joined
Ana,2024-03-01
Ben,2025-07-19
```

## XML attributes

By default only element text is exported. With `--attributes` on the command
line, or the checkbox in the web interface, attributes become columns too:

- The record element's own attributes are named `@attribute`.
- A field's attributes are named `field@attribute`.
- Namespace declarations (`xmlns`, `xmlns:prefix`) are skipped.

For example:

```xml
<books>
  <book id="1"><title lang="en">Dune</title></book>
  <book id="2"><title lang="en">Emma</title></book>
</books>
```

becomes:

```csv
@id,title,title@lang
1,Dune,en
2,Emma,en
```

## Excel output

Spreadsheet programs guess at the contents of a CSV when it's double-clicked,
and some guesses lose data: Excel turns `012345` into `12345`, drops digits
from long numbers like account numbers, and can turn codes into dates. The
Excel workbook avoids this:

- Each record type gets its own sheet, with a bold header row that stays in
  view when scrolling.
- A column becomes numbers only if every value in it is a plain number that
  Excel can hold exactly (no leading zeros, at most 15 digits), so totals and
  sorting work on amounts, rates and counts.
- Every other column is stored as text, exactly as in the XML. IDs, postal
  codes and phone numbers keep their leading zeros.
- Values are stored as data, never as formulas, so a value like `=SUM(A1)`
  can't run.

A sheet can hold at most 1,048,575 records. If a record type has more, the
Excel file is skipped with a warning and the CSVs are still written in full.

## Nested elements

By default each of a record's direct child elements is one column, and text in
elements nested below it is joined into that column. With `--nested` (or the
checkbox), every nested element that holds a value gets its own column, named
by its path:

```xml
<people>
  <person><name>Ana</name><address><street>1 Main St</street><city>Leeds</city></address></person>
  <person><name>Ben</name><address><street>2 High St</street><city>York</city></address></person>
</people>
```

becomes:

```csv
name,address/street,address/city
Ana,"1 Main St",Leeds
Ben,"2 High St",York
```

Without `--nested`, the second column would be a single `address` column
holding `1 Main StLeeds`. Combined with `--attributes`, attributes of nested
elements are exported too, as `address/street@type`.

## Formula protection

If a CSV value starts with `=`, `+`, `-` or `@`, Excel and other spreadsheets
may run it as a formula when the file is opened. That's a risk when converting
files from people you don't know. With `--protect-formulas` (or the checkbox),
such values get an apostrophe in front, which spreadsheets show as plain text:
`=HYPERLINK(...)` becomes `'=HYPERLINK(...)`.

Plain numbers such as `-12.50` or `+44` are left alone. The setting only
affects CSVs: the Excel workbook never runs formulas, so it always has the
original values.

## How it works

- **Record detection:** a tag counts as a record if it appears at least twice
  as a direct child of a single parent element, like `<book>` inside `<books>`.
  When repeating elements are nested, only the innermost level is used. A
  repeating container that holds other records doesn't get a CSV of its own.
- **Columns:** each record's direct child elements become its columns. The
  header lists every field seen in any record of that type, so a record that
  leaves out an optional field gets an empty cell in that column.
- **Streaming:** the file is read with `XMLReader` in passes rather than loaded
  into memory, so large files are fine.
- **Layout:** the conversion logic lives in `lib/converter.php` (with the Excel
  writer in `lib/xlsx.php`), shared by the command-line script and the web
  interface in `web/`. Web settings and file retention are in `lib/app.php`,
  with `bin/cleanup.php` for scheduled cleanup. Deployment files are
  `Dockerfile`, `docker/`, `deploy/`, `config.example.php` and the
  `.htaccess` and `.user.ini` files.

## Limitations

- Attributes are ignored unless you turn them on (see
  [XML attributes](#xml-attributes)). Without `--nested`, attributes on
  elements below a record's direct children aren't exported.
- Without `--nested`, records are flattened to one level: text inside deeper
  nested elements is joined into the value of the direct child that contains
  it (see [Nested elements](#nested-elements)).
- If a record contains the same element more than once at the same path, the
  values are joined together in a single cell.
- If a record tag is nested inside itself, only the innermost elements become
  rows. Fields that belong to the outer elements are not exported.

## License

GPL-3.0. See [LICENSE](LICENSE).
