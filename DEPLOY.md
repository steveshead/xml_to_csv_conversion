# Deploying to the web

Running the converter on a server lets people use it from their browser
without installing PHP. There are two ways to host it:

- **[With Docker](#option-1-docker)** on a container host such as Render,
  Railway, Fly.io, Google Cloud Run, or your own server. Easiest if you're
  starting from scratch.
- **[On ordinary PHP hosting](#option-2-php-hosting)**: Apache, nginx, or
  cPanel-style shared hosting you already have.

To use it on your own computer instead, you don't need any of this. See
[Web interface](README.md#web-interface) in the README.

## Before you start

- **Set a password.** Anyone who finds the address could otherwise upload
  files to your server. Set `APP_PASSWORD` and visitors are asked for it by
  their browser (any username works). A deployment with no password refuses
  to serve anyone, and the Docker image refuses to start. To deliberately run
  a public converter, set `PUBLIC_ACCESS=true` instead.
- **Use HTTPS.** The password is sent with every request. Container hosts
  usually provide HTTPS automatically. On your own server, add it (for
  example with Certbot).
- **Think about the data.** Uploaded XML is deleted as soon as it's
  converted, but the converted files stay on the server for a while so they
  can be downloaded (an hour by default). If the files are sensitive, host the
  converter somewhere your organization is allowed to keep that data, and
  consider a shorter [retention period](#data-retention).
- **Run one instance.** Converted files are kept on the server that made them.
  If your host runs several copies of the app behind a load balancer, a
  download can land on a different copy and fail with "This download has
  expired". Limit the app to a single instance (see the notes for each host
  below).

### Settings

| Variable        | Default   | Purpose                                                  |
|-----------------|-----------|----------------------------------------------------------|
| `APP_PASSWORD`  | (none)    | Password visitors must enter                             |
| `PUBLIC_ACCESS` | `false`   | Set to `true` to allow anyone without a password         |
| `RETENTION_MINUTES` | `60`  | How long converted files are kept, 1 to 1440 minutes (see [Data retention](#data-retention)) |
| `MAX_UPLOAD`    | `1G`      | Largest XML file accepted (Docker only; see below for PHP hosting) |
| `PORT`          | `8080`    | Port to listen on (Docker only; most hosts set it for you) |

### Data retention

- **Uploaded XML is never kept.** It's deleted the moment conversion
  finishes, whether it succeeded or not.
- **Converted files** (CSVs, Excel workbook, zip) are deleted
  `RETENTION_MINUTES` after the conversion, 60 by default. After that they
  can't be downloaded, even if the cleanup hasn't run yet. The page tells each
  user the time their files are available until.
- **Users can delete their files early** with the **Delete files** button.
- **Cleanup runs** whenever anyone uses the site. The Docker image also runs
  it every minute. On PHP hosting, schedule `bin/cleanup.php` (see
  [step 5](#option-2-php-hosting)) so files are deleted on time even when
  nobody visits.

For a public converter, a short period such as `RETENTION_MINUTES=15` keeps as
little data as possible while still giving people time to download.

## Option 1: Docker

The `Dockerfile` in the project root builds an image with PHP, Apache and
everything the converter needs. It serves only the `web/` folder.

### Any server with Docker

```sh
docker build -t xml-to-csv .
docker run -d -p 8080:8080 -e APP_PASSWORD=choose-a-password --restart unless-stopped xml-to-csv
```

Then open `http://your-server:8080`. Put it behind a reverse proxy with HTTPS
(for example Caddy or nginx) before sharing the address.

### Container hosts

Each of these builds the image from your copy of this repository on GitHub
and gives you an HTTPS address.

- **Render:** create a **Web Service** from the repository. Render detects the
  `Dockerfile`. Add the environment variable `APP_PASSWORD`, and set the
  **Health Check Path** to `/health.php`. Keep it to one instance.
- **Railway:** create a project from the repository. Railway detects the
  `Dockerfile`. Add `APP_PASSWORD` under **Variables**, then generate a domain
  under **Settings → Networking**. Keep it to one replica.
- **Fly.io:** run `fly launch` in the project folder (it detects the
  `Dockerfile`; answer no to adding databases), then
  `fly secrets set APP_PASSWORD=choose-a-password` and `fly deploy`. Run
  `fly scale count 1` so only one machine serves it.
- **Google Cloud Run:** run
  `gcloud run deploy xml-to-csv --source . --max-instances 1 --set-env-vars APP_PASSWORD=choose-a-password`
  (or store the password in Secret Manager). Cloud Run limits uploads to
  32 MB per request, so larger XML files can't be converted there. Use
  another host if your files are bigger.

Hosts may also cap request size or how long a request can take. If large
uploads fail on a host but work locally, check its limits.

## Option 2: PHP hosting

You need PHP 7.1 or later with the `xmlreader` extension, which is almost
always present. The `zip` extension is optional. Without it, the
**Download all (.zip)** button is hidden.

1. **Upload the project.** Copy the whole project folder to the server, or
   `git clone` it there.
2. **Point the site at `web/`.** Set the site's document root to the `web/`
   folder if your host allows it. If it doesn't and the whole project folder
   is the web root (common on shared hosting), that's fine on Apache and
   LiteSpeed: the `.htaccess` file in the project folder sends every request
   to `web/` and hides everything else.
3. **Set the password.** Either set the `APP_PASSWORD` environment variable
   (in your hosting control panel, or with `SetEnv APP_PASSWORD ...` in the
   Apache site configuration), or copy `config.example.php` to `config.php` in
   the project folder and fill in `password`.
4. **Check the upload limit.** The included `web/.user.ini` (PHP-FPM) and
   `web/.htaccess` (Apache with PHP as a module) raise PHP's upload limit to
   1 GB. Your host may cap it lower. The page shows the limit that actually
   applies ("Up to … per file").
5. **Schedule the cleanup.** Add a cron job (most control panels have a
   "Cron Jobs" page) that deletes expired files every five minutes:

   ```
   */5 * * * * php /path/to/project/bin/cleanup.php
   ```

   If you set `RETENTION_MINUTES` as an environment variable rather than in
   `config.php`, set it for the cron job too.

### nginx

`deploy/nginx.conf.example` is a starting point for nginx with PHP-FPM. Key
points: `root` must be the `web/` folder, `client_max_body_size` must allow
your largest upload, and the `HTTP_AUTHORIZATION` line passes the password to
PHP. Set `APP_PASSWORD` with `env[APP_PASSWORD] = ...` in your PHP-FPM pool
configuration, or use `config.php`.

## Checking it works

- `https://your-address/health.php` should show `ok`. It needs no password, so
  hosts can use it as a health check.
- `https://your-address/` should ask for the password, then show the
  converter.

## Troubleshooting

| What you see | What to do |
|--------------|------------|
| "This converter is not configured for web access yet" | No password is set. Set `APP_PASSWORD` (or `PUBLIC_ACCESS=true`), then restart or redeploy. |
| The browser asks for the password again and again | PHP isn't receiving it. On Apache, make sure `.htaccess` files are allowed (`AllowOverride All`). On nginx, add the `fastcgi_param HTTP_AUTHORIZATION` line from the example. |
| The Docker container exits immediately | Its log says why. Usually `APP_PASSWORD` isn't set. |
| "File is larger than the server allows" | Raise the upload limit (`MAX_UPLOAD` for Docker, `.user.ini` or your host's PHP settings otherwise). |
| "413 Request Entity Too Large" | The web server or host rejected the upload before PHP saw it. On nginx, raise `client_max_body_size`. |
| "This download has expired" right after converting | More than one copy of the app is running. Limit it to a single instance. |

## Updating

Pull the latest version (`git pull`) or download a new release, then redeploy
or rebuild the image. Your password setting and `config.php` are kept.
