# LWCMS PHP Engine

PHP engine for the LW CMS specification, version 0.1. No dependencies. PHP 8.3 or later.

## Local preview

```bash
bin/serve /path/to/site [port]
php tests/run.php
```

`LW_SITE_URL` overrides `site.url` per environment; `bin/serve` sets it to localhost.
The router is for PHP's built-in server only. A production front controller is not written yet.

Validate sites with `lw validate`. The engine expects a valid site and does only the checks
it needs to stay safe.

## Done

Pages, collection listings with pagination, articles, 404, draft and future-dated posts,
`<head>` metadata and JSON-LD for articles, security headers.

## Not yet

Themes and CSS, generated `lw-` elements, forms and CSRF, category and topic archives,
sitemap, feeds, robots.txt, redirects, Markdown bodies, production deployment.
