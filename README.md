# XML to CSV Converter

Converts XML files to CSV without needing to know the file's structure. It
finds the repeating record elements on its own and writes one CSV per record
type. Use it from a drag-and-drop page in your browser, from the command line,
or deploy it to the web so your team can use it without installing anything
(see [DEPLOY.md](DEPLOY.md)).

## Requirements

- PHP 7.1 or later
- The `XMLReader` extension, which ships with PHP and is enabled by default
- For the "Download all (.zip)" button in the web interface: the `zip`
  extension (single-CSV downloads work without it)

## Web interface

<img src="docs/web-interface.png" alt="The web interface after converting examples/library.xml: a drag-and-drop area, the attributes checkbox, and the two resulting CSVs with download links and an open preview of library.book.csv" width="640">

The simplest way to use it. From the project folder, run:

```sh
./serve.sh
```

On Windows, double-click `serve.bat` instead, or run it from a Command Prompt.

Then open <http://localhost:8080>, drag one or more XML files onto the page
(or click **Choose files**), and download the CSVs. Click **Preview** next to a
CSV to see its columns and first few rows before downloading. Files with more
than one record type also get a **Download all (.zip)** button. Tick **Include
XML attributes as columns** before adding files to export attributes too (see
[XML attributes](#xml-attributes)).

Options, for both `serve.sh` and `serve.bat`:

| Variable       | Default     | Purpose                                             |
|----------------|-------------|-----------------------------------------------------|
| `PORT`         | `8080`      | Port to listen on                                   |
| `MAX_UPLOAD`   | `1G`        | Largest XML file accepted                           |
| `HOST`         | `127.0.0.1` | Set to `0.0.0.0` to allow other machines to connect |
| `APP_PASSWORD` | (none)      | Password other machines must enter                  |

For example: `PORT=9000 MAX_UPLOAD=2G ./serve.sh`. On Windows, run
`set PORT=9000` in the Command Prompt first, then `serve.bat`.

The **Download all (.zip)** button needs PHP's `zip` extension. If it isn't
enabled (common on Windows, where you turn it on with `extension=zip` in
`php.ini`), the button is hidden and each CSV can still be downloaded on its
own.

Everything runs on your own machine and nothing is sent anywhere else.
Converted CSVs are kept in your system's temp folder and deleted after an hour,
or straight away when you click **Delete files**.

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
php xml_to_csv_conversion.php --attributes ...  # also export XML attributes (or -a)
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
  command-line script and the web interface in `web/`. Deployment files are
  `Dockerfile`, `docker/`, `deploy/`, `config.example.php` and the
  `.htaccess` and `.user.ini` files.

## Limitations

- Attributes are ignored unless you turn them on (see
  [XML attributes](#xml-attributes)). Attributes on elements nested deeper
  than a record's direct children are never exported.
- Records are flattened to one level. Text inside deeper nested elements is
  joined into the value of the direct child that contains it.
- If a record contains the same child tag more than once, the values are
  joined together in a single cell.
- If a record tag is nested inside itself, only the innermost elements become
  rows. Fields that belong to the outer elements are not exported.

## License

GPL-3.0. See [LICENSE](LICENSE).
