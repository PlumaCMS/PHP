# Migrating Existing PHP Variables

Names found in current sites, mapped to Pluma CMS Draft 0.1 fields.

| Current | Field |
| ------- | ----- |
| `SITE_URL`, `$site_url`, `BASE_URL` (when it is a URL) | `site.url` |
| `$site_name`, `$brand_name` | `site.name` |
| `$brand_tagline` | `site.tagline` |
| `$theme_color` | `site.themeColor` |
| `$favicon_url` | `site.icons` |
| `$twitter_handle`, `TWITTER_URL`, `GITHUB_URL`, `DISCORD_URL` | `site.social` |
| `$nav_links`, `$footer_links` | `site.navigation`, `site.footer` |
| `BLOG_PREFIX`, `BLOG_URL`, `setUrlPrefix()`, `setIndexLimit()` | `site.collections.blog` |
| `$page_title`, `$meta_title` | `page.title` |
| `$page_subtitle` | `page.subtitle` |
| `$page_description`, `$meta_description`, `$og_description` | `page.description` |
| `$page_url`, `$meta_url`, `$og_url` | Entry key in `pages` or the collection index (canonical is derived) |
| `$meta_image`, `$meta_image_url`, `$image_alt` | `page.image` or `site.image` |
| `$meta_author` | `page.author` or `site.author` |
| `$page_keywords`, `$meta_keywords` | Dropped; derived from an article's terms |
| `$banner_label`, `$banner_title`, `$banner_subtitle` | `page.banner` |
| `$active_page`, `$page_slug` | Derived from the URL path |
| `$og_title`, `$og_type`, `$twitter_card` | Derived |
| Blogger `index.json` `date` (`MM/DD/YYYY`) | `page.published` (`YYYY-MM-DD`) |
| Blogger `org_image` | `page.image` |
| Blogger `tags` | `terms.tag`, declared in `site.taxonomies` |
| Blogger `url` | Dropped; derived from collection path and slug |
| Blogger `title`, `subtitle`, `summary` | Same names; omit an empty `subtitle` |
| Blogger `category` | `terms.category`, declared in `site.taxonomies` |
| Blogger `author` (string) | `page.author.name` |
| Blogger `slug` | Dropped; the index key is the slug |
| Blogger `path` (`.php` file) | `source` (`.html` file) |
| (no equivalent) | `page.image.alt`, required; written by a person during migration |

Filesystem constants (`BASE_PATH`, `BASE_DIR`, `ARTICLES_PATH`) belong to the engine and are
not site data. API keys and other secrets stay outside `site.json`.
