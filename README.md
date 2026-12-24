# XML to CSV Converter

Converts XML files to CSV without needing to know the file's structure. It
finds the repeating record elements on its own and writes one CSV per record
type. Use it from a drag-and-drop page in your browser or from the command line.

## Requirements

- PHP 7.1 or later
- The `XMLReader` extension, which ships with PHP and is enabled by default
- For the "Download all (.zip)" button in the web interface: the `zip`
  extension (single-CSV downloads work without it)

## Web interface

The simplest way to use it. From the project folder, run:

```sh
./serve.sh
```

Then open <http://localhost:8080>, drag one or more XML files onto the page
(or click **Choose files**), and download the CSVs. Files with more than one
record type also get a **Download all (.zip)** button.

On Windows, or anywhere without `bash`, run the same server directly:

```sh
php -d upload_max_filesize=1G -d post_max_size=1G -S 127.0.0.1:8080 -t web
```

Options for `serve.sh`:

| Variable     | Default     | Purpose                                              |
|--------------|-------------|------------------------------------------------------|
| `PORT`       | `8080`      | Port to listen on                                    |
| `MAX_UPLOAD` | `1G`        | Largest XML file accepted                            |
| `HOST`       | `127.0.0.1` | Set to `0.0.0.0` to allow other machines to connect  |

For example: `PORT=9000 MAX_UPLOAD=2G ./serve.sh`.

Everything runs on your own machine and nothing is sent anywhere else.
Converted CSVs are kept in your system's temp folder and deleted after an hour,
or straight away when you click **Delete files**. The page has no login, so
leave `HOST` at its default unless you trust everyone who can reach your
machine.

## Command line

```sh
php xml_to_csv_conversion.php                   # convert every *.xml next to the script
php xml_to_csv_conversion.php <input.xml>       # convert one file
php xml_to_csv_conversion.php <input_dir>       # convert every *.xml in a directory
php xml_to_csv_conversion.php <input> <out_dir> # write the CSVs to out_dir instead
```

Each CSV is named `<input>.<tag>.csv` and is written next to its input file
unless you pass `<out_dir>`. If a CSV with that name already exists, it is
overwritten. A file that isn't valid XML is reported as an error and the script
exits with status 1.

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
- **Layout:** the conversion logic lives in `lib/converter.php`, shared by the
  command-line script and the web interface in `web/`.

## Limitations

- Attributes are ignored. Only element text is exported.
- Records are flattened to one level. Text inside deeper nested elements is
  joined into the value of the direct child that contains it.
- If a record contains the same child tag more than once, the values are
  joined together in a single cell.
- If a record tag is nested inside itself, only the innermost elements become
  rows. Fields that belong to the outer elements are not exported.

## License

GPL-3.0. See [LICENSE](LICENSE).
