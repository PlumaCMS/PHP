# Pluma CMS PHP Engine

Part of Pluma CMS. The specification, quick start and roadmap are in
[spec](https://github.com/PlumaCMS/spec).

PHP engine for the Pluma CMS specification, version 0.1. No dependencies. PHP 8.3 or later.

## With the pluma tool

`pluma engine add /path/to/PlumaPHP` once, then `pluma serve`, `pluma link` and `pluma build` run the
scripts below.

## As a Composer package

A site names the engine in its `composer.json` and loads it through `vendor/autoload.php`;
`pluma create site --engine php` writes both. Update the engine with `composer update plumacms/engine-php`.
Commit `composer.json` and `composer.lock`, never `vendor/`. `vendor/bin/pluma-site [port]` previews the
site from its own directory. The package is on [Packagist](https://packagist.org/packages/plumacms/engine-php).

## Local preview

```bash
bin/serve /path/to/site [port]
php tests/run.php
```

The site's address is `PLUMA_SITE_URL`, set in the site's `.env` (never in `site.json`, which can then be committed). `bin/serve` sets it to localhost for the preview.
The router is for PHP's built-in server only.

## Run a site under your own web server

```bash
bin/link /path/to/site http://localhost/path/to/site/public/
```

Writes `public/index.php` and `public/.htaccess` into the site, then open that URL. Content
changes show immediately. The two files hold this machine's paths: do not commit or deploy them
(`bin/build` replaces them). Apache needs `mod_rewrite` and `AllowOverride All`. Use this for
development only, since a web root above `public/` also exposes `site.json` and `content/`.

A site made by `pluma create site --engine php` or `pluma migrate` has a root `.htaccess` that refuses
everything outside `public/`, so `.env`, `site.json` and `vendor/` stay private if Apache's web root
is higher up. Other web servers ignore that file: point their document root at `public/`.

## Production

```bash
pluma validate /path/to/site
bin/build /path/to/site /path/to/output
```

Point the web server's document root at `output/public`. `engine/` and `site/` sit above it and
are not web accessible. The output is generated: rebuilding deletes and recreates it, so keep
nothing else there. Rebuild after any content change.

Apache needs `mod_rewrite` and `AllowOverride All` for the generated `.htaccess`. For nginx:

```nginx
root /path/to/output/public;
location / { try_files $uri @engine; }
location @engine {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
location ~ \.php$ { try_files /nonexistent @engine; }
location ~ /\.(?!well-known/) { return 404; }
```

The Apache setup has been tested; the nginx example has not.

`PLUMA_SITE_URL` is the site's address. Set it in the server environment or in `.env` at the top of the
build output, which rebuilding keeps. `bin/build --url` writes it there when the file has none.

Validate sites with `pluma validate`. The engine expects a valid site and does only the checks
it needs to stay safe.

## Forms

A site defines forms in `site.json` and places them with `<pluma-form name="..."></pluma-form>`
(COMPONENT-SPEC.md). Mail settings go in `.env` in the site directory, or at the top of a build:

```
PLUMA_MAIL_PROVIDER=smtp
PLUMA_MAIL_FROM="Site Name <website@example.com>"
PLUMA_MAIL_HOST=smtp.example.com
PLUMA_MAIL_USER=...
PLUMA_MAIL_PASSWORD=...
```

Port 587 with STARTTLS is the default. Without these settings a form shows that it is unavailable,
and the error log says which one is missing.

## Done

Pages, collection listings with pagination, articles, 404, draft and future-dated posts,
`<head>` metadata and JSON-LD for articles, security headers, redirects, live `sitemap.xml` and
`robots.txt`, production build.

## Not yet

See `ROADMAP.md` in the PlumaSpec specification project.
