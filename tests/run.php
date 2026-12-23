<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

use PlumaCMS\Engine\Engine;
use PlumaCMS\Engine\StaticSite;

set_error_handler(static fn(int $n, string $m, string $f, int $l) => throw new ErrorException($m, 0, $n, $f, $l));
ini_set('error_log', '/dev/null');

$dir = sys_get_temp_dir() . '/pluma-test-' . bin2hex(random_bytes(6));
$put = static function (string $name, string $data) use ($dir): void {
	$parent = dirname("{$dir}/{$name}");
	if (! is_dir($parent)) {
		mkdir($parent, 0o755, true);
	}
	if ($name === 'site.json' && is_array($site = json_decode($data, true)) && isset($site['url'])) {
		// The address lives in .env, never in site.json.
		file_put_contents("{$dir}/.env", 'PLUMA_SITE_URL=' . $site['url'] . "\n");
		unset($site['url']);
		$data = json_encode($site);
	}
	file_put_contents("{$dir}/{$name}", $data);
};
$put('site.json', json_encode([
	'specVersion' => '0.1', 'name' => 'S <x>', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en', 'timezone' => 'America/Chicago',
	'styles' => ['/assets/theme/theme.css'],
	'redirects' => ['/old-page' => '/', '/away' => 'https://other.example/x'],
	'taxonomies' => ['tag' => ['title' => 'Tags', 'terms' => ['dev-ops' => 'Dev <Ops>', 'empty' => 'Empty', 'future' => 'Future']]],
	'navigation' => [['href' => '/'], ['href' => '/blog/'], ['label' => 'bad', 'href' => 'javascript:alert(1)']],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'pageSize' => 1, 'redirectQuery' => 'article', 'taxonomies' => ['tag'], 'index' => 'content/blog/index.json']],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/home.html'], '/leak/' => ['title' => 'Leak', 'source' => 'site.json.html']],
]));
$put('content/home.html', '<p><a href="/blog/">b</a> <a href="//other.example/">o</a></p>');
$put('site.json.html', 'SECRET');
$put('content/blog/index.json', json_encode([
	'old' => ['title' => 'Old </script><b>', 'source' => 'old.html', 'published' => '2026-01-01', 'terms' => ['tag' => ['dev-ops']]],
	'new' => ['title' => 'New', 'source' => 'old.html', 'published' => '2026-02-01'],
	'later' => ['title' => 'Later', 'source' => 'old.html', 'published' => '2999-01-01', 'terms' => ['tag' => ['future']]],
	'draft' => ['title' => 'Draft', 'source' => 'old.html', 'draft' => true],
]));
$put('content/blog/old.html', '<h2>Body</h2>');

$failed = 0;
$check = static function (string $name, bool $ok) use (&$failed): void {
	if (! $ok) {
		$failed++;
		echo "FAIL {$name}\n";
	}
};
// Structure checks compare markup without its layout; Format has its own checks.
$flat = static function (array $response): array {
	$response['body'] = preg_replace('/(?<=>)\n\t*|\n\t*(?=<)/', '', $response['body']);
	return $response;
};
$get = static fn(string $uri, string $method = 'GET') => $flat(Engine::handle($dir, $method, $uri, null, '2026-12-05'));

$laid = PlumaCMS\Engine\Format::document('<!doctype html><html><head><title>T</title></head><body><div><ul><li><a>A</a></li><li>B<ul><li>C</li></ul></li></ul><p><b>x</b> <i>y</i></p><pre>  a
 <b>b</b></pre><div></div></div></body></html>');
$check('source is laid out', str_contains($laid, "<head>\n\t<title>T</title>\n</head>\n<body>\n\t<div>\n\t\t<ul>\n\t\t\t<li><a>A</a></li>\n"));
$check('inline spacing untouched', str_contains($laid, '<p><b>x</b> <i>y</i></p>'));
$check('preformatted text untouched', str_contains($laid, "<pre>  a\n <b>b</b></pre>"));
$check('empty element stays closed up', str_contains($laid, '<div></div>'));

$home = $get('/sub/');
$check('home', $home['status'] === 200);
$check('site name escaped', str_contains($home['body'], 'S &lt;x&gt;') && ! str_contains($home['body'], 'S <x>'));
$check('base path applied', str_contains($home['body'], 'href="/sub/blog/"') && str_contains($home['body'], 'href="//other.example/"'));
$check('unsafe scheme dropped', ! str_contains($home['body'], 'javascript:'));
$check('inherited label', str_contains($home['body'], '>Blog</a>'));
$check('canonical from site url', str_contains($home['body'], '<link rel="canonical" href="https://example.com/sub/">'));
$check('site styles', str_contains($home['body'], '<link rel="stylesheet" href="/sub/assets/theme/theme.css">'));
$check('no BEM notation', ! preg_match('/class="[^"]*(--|__)/', $home['body']));
$check('security headers', isset($home['headers']['Content-Security-Policy'], $home['headers']['X-Content-Type-Options']));

$article = $get('/blog/old');
$check('article', $article['status'] === 200 && str_contains($article['body'], '<h2>Body</h2>'));
$check('title and JSON-LD escaped', ! str_contains($article['body'], '</script><b>'));
$check('one h1', substr_count($article['body'], '<h1') === 1);

$list = $get('/blog/');
$check('listing heading', str_contains($list['body'], '<h1>Blog</h1>'));
$check('newest first, paged', str_contains($list['body'], '>New</a>') && ! str_contains($list['body'], 'Old &lt;'));
$second = $get('/blog/page/2/');
$check('second page', $second['status'] === 200 && str_contains($second['body'], '<title>Blog — Page 2 — ') && str_contains($second['body'], '<link rel="canonical" href="https://example.com/sub/blog/page/2/">'));
$check('prev and next', str_contains($second['body'], '<link rel="prev" href="https://example.com/sub/blog/">') && ! str_contains($second['body'], 'rel="next" href') && str_contains($list['body'], '<link rel="next" href="https://example.com/sub/blog/page/2/">'));
$check('pagination markup', str_contains($second['body'], '<nav class="pagination" aria-label="Pagination"><ul><li><a rel="prev" href="/sub/blog/">Previous</a></li><li><a href="/sub/blog/">1</a></li><li><a aria-current="page" href="/sub/blog/page/2/">2</a></li></ul></nav>'));
foreach (['/blog/?page=2' => '/sub/blog/page/2/', '/blog/?page=1' => '/sub/blog/', '/blog/page/1/' => '/sub/blog/', '/blog/page/02/' => '/sub/blog/page/2/'] as $uri => $to) {
	$r = $get($uri);
	$check("page redirect {$uri}", $r['status'] === 301 && $r['headers']['Location'] === $to);
}
foreach (['/blog/?page=3', '/blog/page/3/', '/blog/page/0/', '/blog/?page=0', '/blog/?page=x', '/?page=2', '/blog/one/page/2/', '/blog/page/2/?page=1', '/blog/?page[]=1', '/blog/later', '/blog/draft', '/nope', '/blog/../site.json'] as $uri) {
	$check("404 {$uri}", $get($uri)['status'] === 404);
}
$leak = $get('/leak/');
$check('body outside content refused', $leak['status'] === 500 && ! str_contains($leak['body'], 'SECRET') && ! str_contains($leak['body'], $dir));
$loaded = PlumaCMS\Engine\Site::load($dir);
$check('site time zone', $loaded->today(new DateTimeImmutable('2026-12-05 03:00 UTC')) === '2026-12-04');
$term = $get('/sub/blog/tag/dev-ops/');
$check('term page', $term['status'] === 200 && str_contains($term['body'], 'Old &lt;') && ! str_contains($term['body'], '>New</a>') && str_contains($term['body'], '<h1>Dev &lt;Ops&gt;</h1>'));
$check('article links its terms', str_contains($get('/blog/old')['body'], 'href="/sub/blog/tag/dev-ops/"'));
foreach (['/blog/tag/empty/', '/blog/tag/future/', '/blog/tag/nope/', '/blog/category/dev-ops/', '/blog/?tag=nope', '/blog/?tag[]=x', '/blog/tag/future', '/blog/tag/dev-ops/?page=2', '/blog/tag/dev-ops/page/2/'] as $uri) {
	$check("404 {$uri}", $get($uri)['status'] === 404);
}
foreach (['/blog/?tag=dev-ops', '/blog/index.php?tag=Dev%20%3COps%3E', '/blog/tag/DEV-OPS/', '/blog/tag/dev%20%3Cops%3E'] as $uri) {
	$r = $get($uri);
	$check("old term link {$uri}", $r['status'] === 301 && $r['headers']['Location'] === '/sub/blog/tag/dev-ops/');
}
$map = $get('/sitemap.xml')['body'];
$check('term in sitemap', str_contains($map, '<loc>https://example.com/sub/blog/tag/dev-ops/</loc>') && ! preg_match('#tag/(empty|future)#', $map));

$cases = json_decode((string) file_get_contents((getenv('PLUMA_SPEC') ?: dirname(__DIR__, 2) . '/PlumaSpec') . '/conformance/env.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($cases as $case) {
	try {
		$got = PlumaCMS\Engine\Env::parse($case['input']);
		$check("env {$case['name']}", ($case['values'] ?? null) === $got);
	} catch (RuntimeException $error) {
		$check("env {$case['name']}", ($case['line'] ?? 0) === $error->getCode() && ! str_contains($error->getMessage(), 'nonsense'));
	}
}
$put('.env', "PLUMA_SITE_URL=https://env.example/\n");
$check('url from .env', str_contains($get('/sitemap.xml')['body'], '<loc>https://env.example/'));
putenv('PLUMA_SITE_URL=https://real.example/');
$check('real environment wins', str_contains($get('/sitemap.xml')['body'], '<loc>https://real.example/'));
putenv('PLUMA_SITE_URL');
$put('.env', "broken secretvalue\n");
$r = $get('/');
$check('bad .env fails closed', $r['status'] === 500 && ! str_contains($r['body'], 'secretvalue'));
$put('.env', "PLUMA_SITE_URL=https://example.com/sub/\n");

$was = file_get_contents("{$dir}/site.json");
file_put_contents("{$dir}/site.json", json_encode(['url' => 'https://example.com/'] + json_decode($was, true)));
$r = $get('/');
$check('a url in site.json is refused', $r['status'] === 500);
file_put_contents("{$dir}/site.json", $was);
unlink("{$dir}/.env");
$r = $get('/');
$check('no address is refused, with a way to fix it', $r['status'] === 500);
try {
	PlumaCMS\Engine\Site::load($dir);
	$check('no address names PLUMA_SITE_URL', false);
} catch (RuntimeException $error) {
	$check('no address names PLUMA_SITE_URL', str_contains($error->getMessage(), 'PLUMA_SITE_URL'));
}
$put('.env', "PLUMA_SITE_URL=https://example.com/sub/\n");

$check('post refused', $get('/', 'POST')['status'] === 405);
$check('head has no body', $get('/', 'HEAD')['body'] === '');

foreach (['/sub/blog/?article=old', '/sub/blog/index.php?article=old'] as $uri) {
	$r = $get($uri);
	$check("old link {$uri}", $r['status'] === 301 && $r['headers']['Location'] === '/sub/blog/old');
}
foreach (['/blog/?article=draft', '/blog/?article=later', '/blog/?article=../x', '/blog/?article[]=old', '/blog/index.php?article=nope'] as $uri) {
	$check("no redirect {$uri}", $get($uri)['status'] === 404);
}
$check('listed redirect', $get('/old-page/')['headers']['Location'] === '/sub/' && $get('/away')['headers']['Location'] === 'https://other.example/x');
$check('index.php', $get('/blog/index.php')['headers']['Location'] === '/sub/blog/');
$map = $get('/sitemap.xml');
$check('sitemap', $map['status'] === 200 && str_starts_with($map['headers']['Content-Type'], 'application/xml')
	&& str_contains($map['body'], '<loc>https://example.com/sub/blog/new</loc>') && ! preg_match('/later|draft/', $map['body']));
$check('robots', str_contains($get('/robots.txt')['body'], 'Sitemap: https://example.com/sub/sitemap.xml'));

$out = $dir . '-build';
mkdir("{$dir}/public/assets", 0o755, true);
$put('public/assets/a.txt', 'a');
$put('public/assets/shell.php', '<?php');
$put('public/.env', 'x');
PlumaCMS\Engine\Build::run($dir, $out);
PlumaCMS\Engine\Build::run($dir, $out);
$check('build layout', is_file("{$out}/public/index.php") && is_file("{$out}/engine/Engine.php") && is_file("{$out}/site/site.json") && is_file("{$out}/public/assets/a.txt"));
$check('build skips code and hidden files', ! file_exists("{$out}/public/assets/shell.php") && ! file_exists("{$out}/public/.env"));
foreach ([$dir, "{$dir}/out", dirname($dir)] as $bad) {
	try {
		PlumaCMS\Engine\Build::run($dir, $bad);
		$check("build refuses {$bad}", false);
	} catch (RuntimeException) {
	}
}
exec('rm -rf ' . escapeshellarg($out));

PlumaCMS\Engine\Link::run($dir, 'http://localhost/x/public');
PlumaCMS\Engine\Link::run($dir, 'http://localhost/x/public');
$check('entry point', str_contains((string) file_get_contents("{$dir}/public/index.php"), "'http://localhost/x/public/'") && is_file("{$dir}/public/.htaccess"));
exec(PHP_BINARY . ' -l ' . escapeshellarg("{$dir}/public/index.php"), $lint, $code);
$check('entry point parses', $code === 0);
$put('public/index.php', '<?php // mine');
$messages = PlumaCMS\Engine\Link::run($dir, 'http://localhost/');
$check('keeps the site\'s own entry point', file_get_contents("{$dir}/public/index.php") === '<?php // mine' && str_contains($messages[0], 'own entry point'));
$put('public/.htaccess', 'mine');
try {
	PlumaCMS\Engine\Link::run($dir, 'http://localhost/');
	$check('keeps a hand-written .htaccess', false);
} catch (RuntimeException) {
}
unlink("{$dir}/public/.htaccess");

$put('site.json', json_encode([
	'specVersion' => '0.1', 'name' => 'D', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'taxonomies' => ['section' => ['title' => 'Sections', 'terms' => ['basics' => 'Basics', 'more' => 'More <x>']]],
	'collections' => ['docs' => ['path' => '/docs/', 'title' => 'Docs', 'layout' => 'docs', 'index' => 'content/docs/index.json', 'taxonomies' => ['section'], 'groupBy' => 'section']],
]));
$doc = static fn(string $t, int $order, ?string $s = null, array $more = []) => ['title' => $t, 'source' => 'b.html', 'order' => $order] + ($s ? ['terms' => ['section' => [$s]]] : []) + $more;
$put('content/docs/index.json', json_encode([
	'zeta' => $doc('Zeta', 40, 'basics'), 'extra' => $doc('Extra', 20, 'more'), 'setup' => $doc('Setup', 30, 'basics'),
	'intro' => $doc('Intro', 99), 'hidden' => $doc('Hidden', 1, 'basics', ['draft' => true]),
]));
$put('content/docs/b.html', '<h2>B</h2>');
$order = static function (string $html): array {
	preg_match('#<nav class="sidebar".*?</nav>#s', $html, $nav);
	preg_match_all('#>([^<>]+)</(?:a|p)>#', preg_replace('#<p class="filter-none".*?</p>|<a class="collection-home".*?</a>#', '', $nav[0] ?? ''), $found);

	return $found[1];
};
$page = $get('/docs/setup')['body'];
// Ungrouped first, then groups by their first article: More (20) before Basics (30).
$check('sidebar order', $order($page) === ['Intro', 'More &lt;x&gt;', 'Extra', 'Basics', 'Setup', 'Zeta']);
$check('current page', str_contains($page, 'href="/docs/setup" aria-current="page"'));
$check('home marked on the listing', str_contains($get('/docs/')['body'], 'class="collection-home" href="/docs/" aria-current="page"'));
$check('pager', str_contains($page, 'rel="prev" href="/docs/extra"') && str_contains($page, 'rel="next" href="/docs/zeta"'));
$check('no dates unless given', ! str_contains($page, '<time'));
foreach (['/docs/' => 'site collection-index docs', '/docs/section/basics/' => 'site collection-index term-index docs', '/blog/two' => null, '/nope' => 'site not-found'] as $uri => $want) {
	if ($want !== null) {
		$check("body classes {$uri}", str_contains($get($uri)['body'], '<body class="' . $want . '"'));
	}
}
$check('marks', str_contains($page, '<body class="site single-post docs" data-collection="docs" data-layout="docs">'));
$check('first has no previous', ! str_contains($get('/docs/intro')['body'], 'rel="prev"'));
$list = $get('/docs/')['body'];
$check('listing order', strpos($list, '<h2><a href="/docs/intro"') < strpos($list, '<h2><a href="/docs/extra"') && str_contains($list, 'class="sidebar"'));
$check('docs not paged', $get('/docs/?page=2')['status'] === 404);
$check('term page order', $order($get('/docs/section/basics/')['body']) !== [] && strpos($get('/docs/section/basics/')['body'], '<h2><a href="/docs/setup"') < strpos($get('/docs/section/basics/')['body'], '<h2><a href="/docs/zeta"'));
$check('draft hidden', ! str_contains($list, 'Hidden'));

$put('content/h.html', '<div class="container"><h1>Big</h1><img src="/assets/h.png" alt=""></div>');
$put('content/s.html', "<!-- c -->\n<section class=\"section\" data-x=\"<p>\"><div><section></section></div></section>\n<section>two</section>\n");
$put('content/p.html', '<p>loose <section></section></p>');
$put('content/w.html', '<p><a href="/blog/">w</a></p>');
$put('content/blog/index.json', json_encode(['one' => ['title' => 'One <b>', 'source' => 'b.html', 'published' => '2026-01-01', 'terms' => ['tag' => ['git']]], 'two' => ['title' => 'Two', 'source' => 'b.html', 'published' => '2026-02-01']]));
$put('content/blog/b.html', '<p>b</p>');
$put('site.json', json_encode([
	'specVersion' => '0.1', 'name' => 'L', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en',
	'taxonomies' => ['tag' => ['title' => 'Tags', 'terms' => ['git' => 'Git', 'unused' => 'Unused']]],
	'widgets' => [
		'footer' => [['type' => 'html', 'title' => 'About <x>', 'source' => 'content/w.html']],
		'main' => [['type' => 'recent', 'collection' => 'blog', 'count' => 1], ['type' => 'terms', 'collection' => 'blog', 'taxonomy' => 'tag', 'showCounts' => true]],
	],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'index' => 'content/blog/index.json', 'taxonomies' => ['tag'], 'areas' => [['area' => 'main', 'location' => ['index']], ['area' => 'main', 'position' => 'below']]]],
	'pages' => [
		'/' => ['title' => 'Home', 'source' => 'content/s.html', 'hero' => 'content/h.html'],
		'/p/' => ['title' => 'P <i>', 'source' => 'content/p.html', 'banner' => ['label' => 'Lab'], 'sidebar' => 'main'],
	],
]));
$home = $get('/')['body'];
$check('hero', str_contains($home, '<header class="page-hero"><div class="container"><h1>Big</h1><img src="/sub/assets/h.png"') && substr_count($home, '<h1') === 1 && ! str_contains($home, 'class="banner"'));
$check('sections are not wrapped', str_contains($home, '</header><!-- c --><section class="section"') && ! str_contains($home, 'with-sidebar'));
$p = $get('/p/')['body'];
$check('banner', str_contains($p, '<header class="banner"><div class="container"><p class="meta">Lab</p><h1>P &lt;i&gt;</h1>'));
$check('loose body is wrapped', str_contains($p, '<section class="section"><div class="container"><p>loose'));
$check('recent widget', str_contains($p, '<ul><li><a href="/sub/blog/two">Two</a><span class="meta"><time datetime='));
$check('terms widget', str_contains($p, 'href="/sub/blog/tag/git/">Git</a>') && ! str_contains($p, 'Unused'));
$check('footer widget everywhere', str_contains($home, '<h2>About &lt;x&gt;</h2><p><a href="/sub/blog/">w</a>') && str_contains($get('/nope')['body'], 'class="widget html"'));
foreach (['/blog/', '/blog/tag/git/'] as $uri) {
	$check("sidebar on {$uri}", str_contains($get($uri)['body'], '<aside class="sidebar widgets">'));
}
$one = $get('/blog/one')['body'];
$check('article has no sidebar, widgets after it', ! str_contains($one, 'sidebar widgets') && str_contains($one, '</article><aside class="after"><div class="container"><div class="widgets"><div class="widget recent">'));
$check('widgets below the listing', substr_count($get('/blog/')['body'], '<aside class="after">') === 1 && str_contains($get('/blog/')['body'], '</div><aside class="after">'));
$check('one place each', substr_count($get('/blog/one')['body'], 'sidebar widgets') === 0 && substr_count($get('/blog/one')['body'], '<aside class="after">') === 1);
$check('term counts', str_contains($get('/p/')['body'], 'Git</a><span class="count">1</span>'));
$check('terms widget marked', str_contains($get('/p/')['body'], '<div class="widget term-list" data-taxonomy="tag">'));
$check('back link', str_contains($one, '<p class="back"><a href="/sub/blog/">Back to Blog</a></p>'));
$check('read more', str_contains($get('/blog/')['body'], '<p class="more"><a href="/sub/blog/two" aria-label="Read more: Two">Read more</a></p>'));
foreach (['<section></section>' => true, " <!-- <p> --> <SECTION>x</SECTION>\n" => true, 'a<section></section>' => false, '<section></section><p></p>' => false, '<sections></sections>' => false, '' => false] as $html => $want) {
	$check("sectioned {$html}", PlumaCMS\Engine\Renderer::sectioned((string) $html) === $want);
}

$put('site.json', json_encode([
	'specVersion' => '0.1', 'name' => 'F', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en',
	'styles' => ['/assets/a.css', 'https://fonts.googleapis.com/css2?family=A:wght@1;2&display=swap', 'https://cdn.example:8443/x.css', 'https://bad host/x.css', "https://x.example;script-src *//y"],
	'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html']],
]));
$r = $get('/');
$csp = $r['headers']['Content-Security-Policy'];
$check('listed style origins allowed', str_ends_with($csp, "; style-src 'self' https://fonts.googleapis.com https://cdn.example:8443; font-src 'self' https://fonts.googleapis.com https://cdn.example:8443 https://fonts.gstatic.com"));
$check('nothing injected', ! str_contains($csp, 'script-src') && ! str_contains($csp, 'bad'));
$check('external style linked as written', str_contains($r['body'], 'href="https://fonts.googleapis.com/css2?family=A:wght@1;2&amp;display=swap"') && str_contains($r['body'], 'href="/sub/assets/a.css"'));
$check('404 has a banner and a section', str_contains($get('/nope')['body'], '<header class="banner"><div class="container"><h1>Page not found</h1></div></header><section class="section">'));
$check('404 has the same policy', $get('/nope')['headers']['Content-Security-Policy'] === $csp);
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'F', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en', 'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html'], '/chart/' => ['title' => 'C', 'source' => 'content/w.html', 'scripts' => ['https://charts.example/chart.js']]]]));
$r = $get('/chart/');
$check("page script's origin allowed on its page", str_contains($r['headers']['Content-Security-Policy'], "script-src 'self' https://charts.example") && str_contains($r['body'], '<script src="https://charts.example/chart.js" defer></script>'));
$check('and on no other', ! str_contains($get('/')['headers']['Content-Security-Policy'], 'charts.example') && ! str_contains($get('/nope')['headers']['Content-Security-Policy'], 'charts.example'));

$tracked = ['specVersion' => '0.1', 'name' => 'F', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en', 'analytics' => ['google' => 'G-ABC1234567', 'clarity' => 'abcde12345'], 'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html']]];
$put('site.json', json_encode($tracked));
$r = $get('/sub/');
$check('analytics script linked', str_contains($r['body'], '<script src="/sub/pluma/analytics.js" defer></script>') && ! str_contains($r['body'], 'gtag'));
$csp = $r['headers']['Content-Security-Policy'];
$check('analytics origins allowed', str_contains($csp, "; script-src 'self' https://www.googletagmanager.com https://www.clarity.ms https://*.clarity.ms; connect-src 'self' https://*.google-analytics.com"));
$js = $get('/sub/pluma/analytics.js');
$check('analytics script served', $js['status'] === 200 && str_starts_with($js['headers']['Content-Type'], 'text/javascript') && str_contains($js['body'], "gtag/js?id=G-ABC1234567") && str_contains($js['body'], 'clarity.ms/tag/abcde12345'));
foreach (['http://localhost/x/', 'http://127.0.0.1:8000/', 'http://site.test/'] as $local) {
	$put('site.json', json_encode(['url' => $local] + $tracked));
	$r = $get('/');
	$check("no analytics on {$local}", ! str_contains($r['body'], 'analytics.js') && ! str_contains($r['headers']['Content-Security-Policy'], 'google') && $get('/pluma/analytics.js')['status'] === 404);
}
$put('site.json', json_encode(['analytics' => ['google' => "G-1');alert(1)//"]] + $tracked));
$check('malformed ID ignored', ! str_contains($get('/sub/')['body'], 'analytics.js'));

// pluma-form
$fields = [
	['name' => 'name', 'type' => 'text', 'label' => 'Name <x>', 'required' => true, 'width' => 'half'],
	['name' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true, 'hideLabel' => true, 'placeholder' => 'Email'],
	['name' => 'topic', 'type' => 'select', 'label' => 'Topic', 'options' => ['sales' => 'Sales & Demo']],
	['name' => 'message', 'type' => 'textarea', 'label' => 'Message'],
];
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'F', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en',
	'components' => ['form' => ['contact' => ['recipient' => 'to@example.com', 'subject' => 'Hello', 'inputClass' => 'form-control', 'fields' => $fields]]],
	'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html'], '/contact/' => ['title' => 'C', 'source' => 'content/form.html']]]));
$put('content/form.html', '<section class="section"><div class="container"><pluma-form name="contact"></pluma-form></div></section>');
$session = new class extends PlumaCMS\Engine\Session {
	public array $data = [];
	public function get(string $key): mixed { return $this->data[$key] ?? null; }
	public function set(string $key, mixed $value): void { $this->data[$key] = $value; }
};
$mails = [];
$rate = "{$dir}/rate";
$send = static function (string $to, string $subject, string $body, ?string $reply) use (&$mails): void { $mails[] = compact('to', 'subject', 'body', 'reply'); };
$call = static function (string $method, string $uri, array $post = [], string $ip = '1.1.1.1', ?Closure $with = null) use ($dir, $session, $send, $rate): array {
	return Engine::handle($dir, $method, $uri, null, '2026-12-05', request: ['session' => $session, 'send' => $with ?? $send, 'rateDir' => $rate, 'post' => $post, 'server' => ['REMOTE_ADDR' => $ip]]);
};
$token = static fn(array $r): string => preg_match('~name="pluma_token" value="([0-9a-f]{64})"~', $r['body'], $m) ? $m[1] : '';
$shown = $call('GET', '/sub/contact/');
$check('form rendered', str_contains($shown['body'], '<form class="form" id="form-contact" method="post" action="/sub/contact/#form-contact">') && $shown['headers']['Cache-Control'] === 'no-store');
$check('labels, classes and escaping', str_contains($shown['body'], 'Name &lt;x&gt;') && str_contains($shown['body'], 'class="hidden-label"') && str_contains($shown['body'], '<div class="field half">') && str_contains($shown['body'], 'class="form-control"'));
$good = ['pluma_form' => 'contact', 'name' => 'Ann <b>', 'email' => 'ann@example.org', 'topic' => 'sales', 'message' => "Line one\r\nLine two"];
$r = $call('POST', '/sub/contact/', $good + ['pluma_token' => $token($shown)]);
$check('sent and redirected', $r['status'] === 303 && $r['headers']['Location'] === '/sub/contact/' && count($mails) === 1);
$check('as typed, reply to visitor, quick sends flagged', $mails[0]['to'] === 'to@example.com' && $mails[0]['subject'] === '[possible spam] Hello' && $mails[0]['reply'] === 'ann@example.org' && str_contains($mails[0]['body'], 'Ann <b>') && str_contains($mails[0]['body'], "Topic: Sales & Demo") && str_contains($mails[0]['body'], "Line one\nLine two"));
$check('success shows once', str_contains($call('GET', '/sub/contact/')['body'], 'role="status"') && str_contains($call('GET', '/sub/contact/')['body'], '<form '));
$check('token works once', $call('POST', '/sub/contact/', $good + ['pluma_token' => $token($shown)], '2.2.2.2')['status'] === 403 && count($mails) === 1);
$r = $call('POST', '/sub/contact/', ['email' => 'nope', 'name' => '', 'topic' => 'x', 'pluma_token' => $token($call('GET', '/sub/contact/'))] + $good, '3.3.3.3');
$check('errors shown and values kept', $r['status'] === 422 && substr_count($r['body'], 'class="field-error"') === 3 && str_contains($r['body'], 'value="nope"') && str_contains($r['body'], 'aria-invalid="true"'));
$r = $call('POST', '/sub/contact/', ['website_url' => 'x', 'pluma_token' => $token($call('GET', '/sub/contact/'))] + $good, '4.4.4.4');
$check('hidden field filled: nothing sent', $r['status'] === 303 && count($mails) === 1);
$call('GET', '/sub/contact/');
$check('array refused', $call('POST', '/sub/contact/', ['name' => ['a']] + $good, '5.5.5.5')['status'] === 400);
$r = $call('POST', '/sub/contact/', $good + ['pluma_token' => $token($call('GET', '/sub/contact/'))], '6.6.6.6', static function (): void { throw new RuntimeException('smtp secret detail'); });
$check('send failure keeps values, hides detail', $r['status'] === 503 && str_contains($r['body'], 'could not be sent') && ! str_contains($r['body'], 'secret detail') && str_contains($r['body'], 'Line one'));
foreach ([1, 2, 3] as $n) {
	$call('POST', '/sub/contact/', $good, '7.7.7.7');
}
$check('rate limited', $call('POST', '/sub/contact/', $good, '7.7.7.7')['status'] === 429);
$check('no POST without a form', $call('POST', '/sub/', $good)['status'] === 405);
$r = Engine::handle($dir, 'GET', '/sub/contact/', null, '2026-12-05', request: ['session' => $session]);
$check('no mail settings: unavailable', str_contains($r['body'], 'not available') && ! str_contains($r['body'], '<form'));

// Topic blocks
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'T', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'taxonomies' => ['topic' => ['title' => 'Topics', 'terms' => ['a' => 'Alpha', 'b' => 'Beta']]],
	'collections' => ['kb' => ['path' => '/kb/', 'title' => 'KB', 'layout' => 'docs', 'index' => 'content/kb/index.json', 'taxonomies' => ['topic'], 'groupBy' => 'topic', 'listing' => 'topics', 'perTopic' => 2]],
	'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html']]]));
$items = [];
foreach (['one' => 'a', 'two' => 'a', 'three' => 'a', 'four' => 'b'] as $slug => $term) {
	$items[$slug] = ['title' => ucfirst($slug), 'source' => "{$slug}.html", 'order' => count($items) + 1, 'terms' => ['topic' => [$term]]];
	$put("content/kb/{$slug}.html", '<p>x</p>');
}
$put('content/kb/index.json', json_encode($items));
$body = $get('/kb/')['body'];
$check('a block per topic', substr_count($body, '<section class="topic">') === 2 && str_contains($body, '<h2><a href="/kb/topic/a/">Alpha</a></h2>') && ! str_contains($body, 'class="sidebar"'));
$check('limited, with a link to the rest', ! str_contains($body, '>Three<') && substr_count($body, 'class="more"') === 1 && str_contains($body, '>View all 3 articles</a>'));
$check('navigation has a hidden filter', str_contains($get('/kb/one')['body'], 'class="filter" placeholder="Filter articles" aria-label="Filter articles" autocomplete="off" hidden>') && str_contains($get('/kb/one')['body'], 'src="/pluma/filter.js"'));
$check('filter script served, only where needed', $get('/pluma/filter.js')['status'] === 200 && ! str_contains($get('/')['body'], 'filter.js'));
$check('navigation leads home', str_contains($get('/kb/one')['body'], 'hidden><a class="collection-home" href="/kb/">KB</a>'));
$items['one'] += ['author' => ['name' => 'Ann <b>'], 'published' => '2026-11-20', 'modified' => '2026-11-24'];
$items['two'] += ['published' => '2026-11-20', 'modified' => '2026-11-20'];
$put('content/kb/index.json', json_encode($items));
$one = $get('/kb/one')['body'];
$check('docs byline: date, author, updated', str_contains($one, '<time datetime="2026-11-20">') && str_contains($one, '<span class="author">Ann &lt;b&gt;</span>') && str_contains($one, '<span class="updated">Updated <time datetime="2026-11-24">'));
$check('same day is not an update', ! str_contains($get('/kb/two')['body'], 'class="updated"'));
$check('articles keep the navigation', str_contains($get('/kb/one')['body'], 'class="sidebar"'));

// Listing subtitles and recent dates
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'B', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'widgets' => ['side' => [['type' => 'recent', 'collection' => 'blog']]],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'index' => 'content/blog/index.json', 'areas' => [['area' => 'side']]]],
	'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html']]]));
$put('content/blog/index.json', json_encode(['a' => ['title' => 'A', 'subtitle' => 'Sub <i>', 'published' => '2026-11-20', 'source' => 'a.html']]));
$put('content/blog/a.html', '<p>x</p>');
$body = $get('/blog/')['body'];
$check('listing subtitle', str_contains($body, '</a></h2><p class="subtitle">Sub &lt;i&gt;</p><p class="meta">'));
$check('recent article dated', str_contains($body, '<a href="/blog/a">A</a><span class="meta"><time datetime="2026-11-20">November 20, 2026</time></span>'));

// Head metadata
$put('public/assets/s.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$put('content/blog/index.json', json_encode(['a' => ['title' => 'A', 'published' => '2026-11-20', 'modified' => '2026-11-24', 'author' => ['name' => 'Jo'], 'image' => ['src' => '/assets/s.png', 'alt' => 'Pic'], 'source' => 'a.html']]));
$head = $get('/blog/a')['body'];
foreach (['name="robots" content="max-image-preview:large"', 'name="author" content="Jo"', 'name="twitter:title" content="A"',
	'property="og:image:width" content="1"', 'property="og:image:type" content="image/png"', 'name="twitter:image:alt" content="Pic"',
	'property="article:published_time" content="2026-11-20"', 'property="article:modified_time" content="2026-11-24"'] as $tag) {
	$check('head ' . $tag, str_contains($head, '<meta ' . $tag . '>'));
}

// Hero templates, term descriptions, structured data and the site's own 404
$put('content/hero.html', '<h1><pluma-title></pluma-title></h1><p class="subtitle"><pluma-subtitle></pluma-subtitle></p><p class="lead"><pluma-summary></pluma-summary></p><pluma-byline></pluma-byline>');
$put('content/404.html', '<p>Gone fishing</p>');
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'H', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'organization' => ['logo' => '/assets/s.png'], 'social' => [['platform' => 'x', 'url' => 'https://x.example/h']],
	'taxonomies' => ['tag' => ['title' => 'Tags', 'terms' => ['git' => ['label' => 'Git', 'description' => 'About <git>']]]],
	'notFound' => ['title' => 'Lost', 'source' => 'content/404.html'],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'index' => 'content/blog/index.json', 'taxonomies' => ['tag'], 'articleHero' => 'content/hero.html']],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/w.html'], '/p/' => ['title' => 'P <i>', 'subtitle' => 'S', 'source' => 'content/w.html', 'hero' => 'content/hero.html']]]));
$put('content/blog/index.json', json_encode(['a' => ['title' => 'A', 'summary' => 'Sum', 'published' => '2026-11-20', 'terms' => ['tag' => ['git']], 'source' => 'a.html']]));
$body = $get('/p/')['body'];
$check('hero template filled', str_contains($body, '<header class="page-hero"><h1>P &lt;i&gt;</h1><p class="subtitle">S</p><p class="lead">'));
$body = $get('/blog/a')['body'];
$check('article under a hero', str_contains($body, '<header class="page-hero"><h1>A</h1>') && str_contains($body, '<p class="lead">Sum</p><p class="meta"><time') && substr_count($body, '<h1') === 1 && ! str_contains($body, 'article-header'));
$check('breadcrumbs', str_contains($body, '"@type":"BreadcrumbList"') && str_contains($body, '"position":3,"name":"A","item":"https://example.com/blog/a"'));
$body = $get('/')['body'];
$check('site and organization', str_contains($body, '"@type":"WebSite"') && str_contains($body, '"@type":"Organization"') && str_contains($body, '"logo":"https://example.com/assets/s.png","sameAs":["https://x.example/h"]'));
$check('no site data elsewhere', ! str_contains($get('/p/')['body'], '"WebSite"'));
$body = $get('/blog/tag/git/')['body'];
$check('term description', str_contains($body, '<p class="lead">About &lt;git&gt;</p>') && str_contains($body, '<meta name="description" content="About &lt;git&gt;">'));
$missing = $get('/nope');
$check('own 404', $missing['status'] === 404 && str_contains($missing['body'], '<h1>Lost</h1>') && str_contains($missing['body'], 'Gone fishing') && str_contains($missing['body'], 'noindex') && str_contains($missing['body'], 'not-found') && ! str_contains($missing['body'], 'rel="canonical"'));

$check('header scrolls by default', str_contains($get('/')['body'], '<header class="site-header">'));
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'F', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en', 'header' => ['fixed' => true, 'brand' => 'content/brand.html', 'extra' => 'content/extra.html'], 'scripts' => ['/assets/js/custom.js', 'https://CDN.example/a.js'], 'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html', 'scripts' => ['/assets/page.js']]]]));
$put('content/brand.html', '<img src="/assets/logo.svg" alt="F">');
$put('content/extra.html', '<a class="button" href="/hire/">Hire</a>');
$r = $get('/');
$check('fixed header', str_contains($r['body'], '<header class="site-header fixed">'));
$check('brand and extra', str_contains($r['body'], '<a class="site-brand" href="/sub/"><img src="/sub/assets/logo.svg" alt="F"></a>') && str_contains($r['body'], '<div class="header-extra"><a class="button" href="/sub/hire/">Hire</a></div></div></header>'));
$check('script order', preg_match('#custom\.js" defer></script><script src="https://CDN\.example/a\.js" defer></script><script src="/sub/assets/page\.js" defer#', $r['body']) === 1);
$check('listed script origin only', str_ends_with($r['headers']['Content-Security-Policy'], "; script-src 'self' https://cdn.example"));

$put('content/end.html', '<button id="up">Up <pluma-year></pluma-year></button>');
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'F', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en', 'navigation' => [['href' => '/#about', 'label' => 'About']], 'header' => ['id' => 'nav', 'class' => 'nav', 'menuClass' => 'nav-links', 'linkClass' => 'nav-link'], 'footerOptions' => ['class' => 'footer', 'extra' => 'content/end.html', 'scrollTop' => true], 'pages' => ['/' => ['title' => 'H', 'source' => 'content/w.html']]]));
$r = $get('/')['body'];
$check('menu button', str_contains($r, '<button class="menu-button" type="button" aria-expanded="false" aria-controls="site-nav" hidden>') && str_contains($r, '<nav class="site-nav" id="site-nav"'));
$check('own header classes', str_contains($r, '<header class="site-header nav" id="nav">') && str_contains($r, '<ul class="nav-links"><li><a class="nav-link" href="/sub/#about">About</a>'));
$check('own footer class and extra', str_contains($r, '<footer class="site-footer footer">') && preg_match('#</footer><button id="up">Up 20\d\d</button><a class="scroll-top" href="\#top"#', $r) === 1);

// Many pages: first, last, current and neighbors, with gaps.
$put('content/blog/index.json', json_encode(array_combine(
	array_map(static fn($n) => "p{$n}", range(1, 9)),
	array_map(static fn($n) => ['title' => "Post {$n}", 'source' => 'b.html', 'published' => sprintf('2026-01-%02d', $n)], range(1, 9)),
)));
$put('site.json', json_encode([
	'specVersion' => '0.1', 'name' => 'L', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'labels' => ['previous' => 'Anterior', 'next' => 'Siguiente', 'readMore' => 'Leer más', 'back' => 'Volver a {collection}'],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'pageSize' => 1, 'banner' => ['title' => 'The <Blog>', 'subtitle' => 'Notes'], 'index' => 'content/blog/index.json']],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/b.html']],
]));
$text = static function (string $uri) use ($get): string {
	preg_match('#<nav class="pagination".*?</nav>#', $get($uri)['body'], $nav);
	preg_match_all('#<li>(.*?)</li>#', $nav[0] ?? '', $items);

	return implode(' ', array_map(static fn(string $i) => html_entity_decode(strip_tags($i)), $items[1]));
};
$check('window in the middle', $text('/blog/page/5/') === 'Anterior 1 … 4 5 6 … 9 Siguiente');
$check('window at the start', $text('/blog/') === '1 2 … 9 Siguiente');
$check('window near the start', $text('/blog/page/3/') === 'Anterior 1 2 3 4 … 9 Siguiente');
$check('window at the end', $text('/blog/page/9/') === 'Anterior 1 … 8 9');
$check('listing banner', str_contains($get('/blog/')['body'], '<h1>The &lt;Blog&gt;</h1><p class="subtitle">Notes</p>') && str_contains($get('/blog/')['body'], '<title>Blog — L</title>'));
$check('current marked', str_contains($get('/blog/page/5/')['body'], '<a aria-current="page" href="/blog/page/5/">5</a>'));
$check('labels', str_contains($get('/blog/page/5/')['body'], 'rel="next" href="/blog/page/6/">Siguiente</a>') && str_contains($get('/blog/')['body'], 'aria-label="Leer más: Post 9">Leer más</a>') && str_contains($get('/blog/p1')['body'], '>Volver a Blog</a>'));
$check('sitemap lists only the first page', ! str_contains($get('/sitemap.xml')['body'], '/page/'));

$entry = sys_get_temp_dir() . '/pluma-entry-' . bin2hex(random_bytes(6));
mkdir("{$entry}/content", 0o755, true);
file_put_contents("{$entry}/content/h.html", '<p>hi</p>');
file_put_contents("{$entry}/.env", "PLUMA_SITE_URL=https://example.com/\n");
file_put_contents("{$entry}/site.json", json_encode(['specVersion' => '0.1', 'name' => 'E', 'description' => 'D', 'language' => 'en', 'pages' => ['/' => ['title' => 'H', 'source' => 'content/h.html']]]));
$r = PlumaCMS\Engine\Entry::respond($entry, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/']);
$check('entry helper', $r['status'] === 200 && str_contains($r['body'], '<p>hi</p>'));
unlink("{$entry}/content/h.html");
unlink("{$entry}/site.json");
unlink("{$entry}/.env");
rmdir("{$entry}/content");
rmdir($entry);

$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'S', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'colorScheme' => ['toggle' => true, 'default' => 'dark'], 'labels' => ['colorScheme' => 'Theme'],
	'pages' => ['/' => ['title' => 'H', 'source' => 'content/h.html']]]));
$put('content/h.html', '<p>hi</p>');
$body = $get('/')['body'];
$check('color toggle', str_contains($body, '<button class="color-toggle" type="button" aria-label="Theme" hidden>') && str_contains($body, '<html lang="en" data-theme="dark">'));
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'S', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'colorScheme' => ['default' => 'system'], 'pages' => ['/' => ['title' => 'H', 'source' => 'content/h.html']]]));
$body = $get('/')['body'];
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'S', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'pages' => ['/' => ['title' => 'H', 'source' => 'content/h.html', 'bodyClass' => 'full-hero wide']]]));
$check('page body class', str_contains($get('/')['body'], '<body class="site page home full-hero wide"'));
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'S', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'colorScheme' => ['default' => 'system'], 'pages' => ['/' => ['title' => 'H', 'source' => 'content/h.html']]]));
$body = $get('/')['body'];
$check('no toggle, system scheme', ! str_contains($body, 'color-toggle') && ! str_contains($body, 'data-theme'));

$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'S', 'description' => 'D', 'url' => 'https://www.example.com/', 'language' => 'en',
	'author' => ['name' => 'Ann', 'url' => 'https://ann.example.org/', 'social' => [['platform' => 'github', 'url' => 'https://github.com/ann']]],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'index' => 'content/blog/index.json']],
	'pages' => ['/' => ['title' => 'H', 'source' => 'content/h.html']]]));
$put('content/blog/index.json', json_encode(['one' => ['title' => 'One', 'source' => 'one.html', 'published' => '2026-01-01']]));
$put('content/blog/one.html', '<p>x</p>');
$put('content/h.html', '<p><a href="https://example.com/a">own</a> <a href="/b">local</a> <a href="mailto:a@b.co">mail</a> <a href="//other.example/">other</a> '
	. '<a rel="me" href="https://other.example/me">me</a> <a target="_self" href="https://other.example/self">self</a> <a title="target=" href="https://other.example/t">t</a></p>');
$body = $get('/')['body'];
foreach (['own' => 'href="https://example.com/a">own', 'local' => 'href="/b">local', 'mail' => 'href="mailto:a@b.co">mail', 'self' => 'target="_self" href="https://other.example/self">self'] as $label => $want) {
	$check("{$label} link unchanged", str_contains($body, "<a {$want}</a>"));
}
$check('external link opens a tab', str_contains($body, '<a href="//other.example/" rel="noopener" target="_blank">other</a>'));
$check('rel is kept', str_contains($body, '<a rel="noopener me" href="https://other.example/me" target="_blank">me</a>'));
$check('attribute text is not a target', str_contains($body, 'href="https://other.example/t" rel="noopener" target="_blank">t</a>'));
$article = $get('/blog/one')['body'];
$check('author linked', str_contains($article, '<span class="author"><a href="https://ann.example.org/" rel="noopener" target="_blank">Ann</a></span>'));
$check('author profiles', str_contains($article, '<span class="profiles"><a href="https://github.com/ann" rel="noopener" target="_blank">GitHub</a></span>'));
$check('author in structured data', str_contains($article, '"sameAs":["https://github.com/ann"]'));
$check('no profiles in a listing', ! str_contains($get('/blog/')['body'], 'class="profiles"'));

// Fragments before and after articles
$put('content/b.html', '<p>b</p>');
$put('content/blocks/cta.html', '<aside class="card"><a href="/hire/">Hire</a> <pluma-year></pluma-year></aside>');
$put('content/blocks/author.html', '<aside class="card">By <pluma-author></pluma-author></aside>');
$put('content/blocks/own.html', '<p>Own</p>');
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'K', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en', 'author' => ['name' => 'Ann', 'url' => '/ann/'],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'index' => 'content/blog/index.json', 'beforeArticle' => 'content/blocks/own.html', 'afterArticle' => ['content/blocks/author.html', 'content/blocks/cta.html']]],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/b.html']]]));
$put('content/blog/index.json', json_encode([
	'shared' => ['title' => 'Shared', 'source' => 'b.html', 'published' => '2026-01-02'],
	'own' => ['title' => 'Own', 'source' => 'b.html', 'published' => '2026-01-01', 'beforeArticle' => [], 'afterArticle' => 'content/blocks/own.html'],
]));
$body = $get('/sub/blog/shared')['body'];
$check('collection fragments', str_contains($body, '<div class="before-article"><p>Own</p></div><div class="article-body">') && str_contains($body, '<div class="after-article"><aside class="card">By <span class="author"><a href="/sub/ann/">Ann</a></span></aside><aside class="card"><a href="/sub/hire/">Hire</a> 2026</aside></div><p class="back">'));
$body = $get('/sub/blog/own')['body'];
$check('article replaces them', str_contains($body, '<div class="after-article"><p>Own</p></div>') && ! str_contains($body, 'before-article') && ! str_contains($body, 'Hire'));
$listing = $get('/sub/blog/');
$home = $get('/sub/');
$check('not on listings or pages', $listing['status'] === 200 && $home['status'] === 200 && ! str_contains($listing['body'] . $home['body'], '-article"'));

// Hooks
foreach (['notice', 'top', 'end', 'copy', 'mine'] as $name) {
	$put("content/blocks/{$name}.html", "<p>{$name}</p>");
}
$put('content/blocks/copy.html', '<p><a href="/legal/">copy</a> <pluma-year></pluma-year></p>');
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'K', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en',
	'beforeNavBar' => 'content/blocks/notice.html', 'afterNavBar' => 'content/blocks/top.html', 'startMainContent' => ['content/blocks/top.html', 'content/blocks/end.html'],
	'endMainContent' => 'content/blocks/end.html', 'startFooter' => 'content/blocks/top.html', 'endFooter' => 'content/blocks/copy.html',
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/b.html'], '/quiet/' => ['title' => 'Q', 'source' => 'content/b.html', 'beforeNavBar' => [], 'endMainContent' => 'content/blocks/mine.html']]]));
$body = $get('/sub/')['body'];
$check('around the header', str_contains($body, 'Skip to content</a><div class="before-nav-bar"><p>notice</p></div><header') && str_contains($body, '</header><div class="after-nav-bar"><p>top</p></div><main'));
$check('inside main', str_contains($body, 'id="main"><div class="start-main-content"><p>top</p><p>end</p></div>') && str_contains($body, '<div class="end-main-content"><p>end</p></div></main>'));
$check('inside footer', str_contains($body, '<div class="start-footer"><p>top</p></div><div class="container">') && str_contains($body, '<div class="end-footer"><p><a href="/sub/legal/">copy</a> 2026</p></div></footer>'));
$body = $get('/sub/quiet/')['body'];
$check('a page replaces a hook', ! str_contains($body, 'before-nav-bar') && str_contains($body, '<div class="end-main-content"><p>mine</p></div></main>') && str_contains($body, 'after-nav-bar'));
$check('hooks on the 404 page', str_contains($get('/sub/nope')['body'], 'before-nav-bar'));

// Markdown and JSON
$md = PlumaCMS\Engine\Markdown::from(<<<'HTML'
<h2>A <code>b</code></h2><p>One <strong>bold </strong>and <em>em</em> with *stars*, snake_case<br>
next <a href="/x y">link</a></p><ul><li>one<ul><li>two</li></ul></li></ul><ol start="3"><li>three</li></ol>
<pre><code class="language-php">&lt;?php echo 1;
</code></pre><blockquote><p>q</p></blockquote><table><tr><th>a</th><th>b</th></tr><tr><td>1|</td><td>2</td></tr></table>
<div class="card"><p># not a heading</p></div><iframe src="/v"></iframe><!-- gone -->
HTML);
$want = "## A `b`\n\nOne **bold** and *em* with \\*stars\\*, snake_case\\\nnext [link](</x y>)\n\n- one\n  - two\n\n3. three\n\n```php\n<?php echo 1;\n```\n\n> q\n\n| a | b |\n| --- | --- |\n| 1\\| | 2 |\n\n\\# not a heading\n\n<iframe src=\"/v\"></iframe>";
$check('markdown', $md === $want);
if ($md !== $want) {
	var_export($md);
}
$put('content/b.html', '<h2>Ünï</h2><p><a href="/blog/">b</a> <pluma-year></pluma-year></p><pluma-form name="c"></pluma-form>');
$put('content/blog/b.html', '<p>post</p>');
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'K', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en', 'formats' => ['json'],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'index' => 'content/blog/index.json', 'formats' => ['md', 'json']]],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/b.html'], '/off/' => ['title' => 'Off', 'source' => 'content/b.html', 'formats' => []], '/hid/' => ['title' => 'Hid', 'source' => 'content/b.html', 'index' => false]]]));
$put('content/blog/index.json', json_encode([
	'one' => ['title' => 'One [1]', 'summary' => 'S', 'source' => 'b.html', 'published' => '2026-01-02'],
	'plain' => ['title' => 'Plain', 'source' => 'b.html', 'published' => '2026-01-01', 'formats' => []],
	'soon' => ['title' => 'Soon', 'source' => 'b.html', 'published' => '2999-01-01'],
	'quiet' => ['title' => 'Quiet', 'source' => 'b.html', 'published' => '2026-01-01', 'index' => false],
]));
$r = $get('/sub/index.json');
$home = json_decode($r['body'], true);
$check('home as JSON', $r['status'] === 200 && $r['headers']['X-Robots-Tag'] === 'noindex' && str_starts_with($r['headers']['Content-Type'], 'application/json')
	&& $home['url'] === 'https://example.com/sub/' && $home['html'] === '<h2>Ünï</h2><p><a href="https://example.com/sub/blog/">b</a> 2026</p>');
$check('format not on for the site', $get('/sub/index.md')['status'] === 404);
$check('page turns formats off', $get('/sub/off.json')['status'] === 404 && $get('/sub/hid.json')['status'] === 404 && $get('/sub/blog/plain.md')['status'] === 404);
$check('nothing private', $get('/sub/blog/soon.md')['status'] === 404 && $get('/sub/blog/quiet.json')['status'] === 404);
$r = $get('/sub/blog/one.md');
$check('article as Markdown', $r['status'] === 200 && str_starts_with($r['headers']['Content-Type'], 'text/markdown') && $r['body'] === "---\ntitle: \"One [1]\"\nurl: \"https://example.com/sub/blog/one\"\npublished: \"2026-01-02\"\n---\n\n# One \\[1\\]\n\npost\n");
$list = json_decode($get('/sub/blog.json')['body'], true);
$check('listing as JSON', array_column($list['items'], 'title') === ['One [1]', 'Plain'] && $list['items'][0]['markdown'] === 'https://example.com/sub/blog/one.md' && ! isset($list['items'][1]['markdown']));
$check('listing as Markdown', str_contains($get('/sub/blog.md')['body'], "- [One \\[1\\]](https://example.com/sub/blog/one.md) (2026-01-02): S\n- [Plain](https://example.com/sub/blog/plain)"));
$body = $get('/sub/blog/one')['body'];
$check('links to formats', str_contains($body, '<p class="formats"><a href="/sub/blog/one.md">View as Markdown</a> · <a href="/sub/blog/one.json">View as JSON</a></p>')
	&& str_contains($body, '<link rel="alternate" type="text/markdown" href="https://example.com/sub/blog/one.md">'));
$check('no links where off', ! str_contains($get('/sub/off/')['body'], 'formats') && str_contains($get('/sub/blog/')['body'], 'href="/sub/blog.md"'));

// Listings in other formats are paginated like the HTML
$put('site.json', json_encode(['specVersion' => '0.1', 'name' => 'K', 'description' => 'D', 'url' => 'https://example.com/sub/', 'language' => 'en', 'formats' => ['md', 'json'],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'pageSize' => 1, 'formatPageSize' => 2, 'index' => 'content/blog/index.json']],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/b.html']]]));
$put('content/blog/index.json', json_encode(array_combine(
	array_map(static fn($n) => "p{$n}", range(1, 5)),
	array_map(static fn($n) => ['title' => "Post {$n}", 'source' => 'b.html', 'published' => sprintf('2026-01-%02d', $n)], range(1, 5)),
)));
$first = json_decode($get('/sub/blog.json')['body'], true);
$second = json_decode($get('/sub/blog/page/2.json')['body'], true);
$check('first page of a listing', array_column($first['items'], 'title') === ['Post 5', 'Post 4'] && $first['pages'] === 3 && ! isset($first['previous']) && $first['next'] === 'https://example.com/sub/blog/page/2.json');
$check('second page of a listing', array_column($second['items'], 'title') === ['Post 3', 'Post 2'] && $second['url'] === 'https://example.com/sub/blog/' && $second['previous'] === 'https://example.com/sub/blog.json' && $second['next'] === 'https://example.com/sub/blog/page/3.json');
$check('Markdown pages link on', str_contains($get('/sub/blog/page/2.md')['body'], '[Previous](https://example.com/sub/blog.md)') && str_contains($get('/sub/blog/page/2.md')['body'], '[Next](https://example.com/sub/blog/page/3.md)'));
foreach (['/sub/blog/page/1.json', '/sub/blog/page/4.json', '/sub/blog/page/02.json', '/sub/blog/page/999999999999999999999.json', '/sub/page/2.json'] as $gone) {
	$check("no {$gone}", $get($gone)['status'] === 404);
}
$check('HTML pages link the first format page', str_contains($get('/sub/blog/page/2/')['body'], 'href="/sub/blog.md"'));
$put('site.json', str_replace(['"formatPageSize":2', '"title":"Blog"'], ['"formatPageSize":3', '"title":"Blog","layout":"docs"'], file_get_contents("{$dir}/site.json")));
$put('content/blog/index.json', json_encode(array_combine(
	array_map(static fn($n) => "p{$n}", range(1, 5)),
	array_map(static fn($n) => ['title' => "Post {$n}", 'source' => 'b.html', 'order' => $n], range(1, 5)),
)));
$check('docs formats are paginated too', array_column(json_decode($get('/sub/blog/page/2.json')['body'], true)['items'], 'title') === ['Post 4', 'Post 5']);

$put('site.json', str_replace('"specVersion"', '"navigation":[{"href":"/"},{"href":"/blog/"}],"specVersion"', file_get_contents("{$dir}/site.json")));
$body = $get('/sub/blog/p1')['body'];
$check('parent link marked', str_contains($body, 'href="/sub/blog/" aria-current="true"'));
$check('home is not a parent', !str_contains($body, 'href="/sub/" aria-current'));
$check('listing link is the page', str_contains($get('/sub/blog/')['body'], 'href="/sub/blog/" aria-current="page"'));

$put('site.json', str_replace('{"href":"/blog/"}]', '{"label":"Writing","children":[{"href":"/blog/p2","label":"Two"}]}]', file_get_contents("{$dir}/site.json")));
$body = $get('/sub/blog/p2')['body'];
$check('drop-down markup', str_contains($body, '<li class="has-submenu"><button class="submenu-button" type="button" aria-expanded="false" aria-controls="submenu-2" aria-current="true" disabled>Writing <span') && str_contains($body, '<ul class="submenu" id="submenu-2"><li><a href="/sub/blog/p2" aria-current="page">Two</a></li></ul>'));

// Date formats (COL-17).
$dated = PlumaCMS\Engine\Dates::class;
$check('date tokens', $dated::format('2026-03-05', 'MMMM D, YYYY') === 'March 5, 2026' && $dated::format('2026-03-05', 'MM/DD/YYYY') === '03/05/2026'
	&& $dated::format('2026-12-20', 'D MMM YY') === '20 Dec 26' && $dated::format('2026-03-05', 'YYYY-MM-DD') === '2026-03-05'
	&& $dated::format('2026-03-05', '[on] M/D') === 'on 3/5' && $dated::format('2026-03-05') === 'March 5, 2026');
$check('a date that is not one is left alone', $dated::format('soon', 'MM/DD') === 'soon' && $dated::format('2026-02-30', 'MM/DD') === '2026-02-30');
$put('site.json', json_encode([
	'specVersion' => '0.1', 'name' => 'Dt', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'dateFormat' => 'D MMM YYYY',
	'collections' => [
		'blog' => ['path' => '/blog/', 'title' => 'Blog', 'index' => 'content/blog/index.json', 'dateFormat' => 'MM/DD/YYYY', 'areas' => [['area' => 'main', 'position' => 'side']]],
		'news' => ['path' => '/news/', 'title' => 'News', 'index' => 'content/news/index.json'],
	],
	'widgets' => ['main' => [
		['type' => 'recent', 'collection' => 'blog'],
		['type' => 'recent', 'collection' => 'blog', 'dateFormat' => 'M/D/YY'],
		['type' => 'recent', 'collection' => 'news'],
	]],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/home.html']],
]));
$put('content/blog/index.json', json_encode(['one' => ['title' => 'One', 'source' => 'b.html', 'published' => '2026-03-05', 'modified' => '2026-04-09']]));
$put('content/news/index.json', json_encode(['n' => ['title' => 'N', 'source' => 'b.html', 'published' => '2026-03-05']]));
$page = Engine::handle($dir, 'GET', '/blog/one', null, '2026-12-05')['body'];
$check('the collection sets its own dates', str_contains($page, '<time datetime="2026-03-05">03/05/2026</time>') && str_contains($page, '<time datetime="2026-04-09">04/09/2026</time>'));
$check('a widget inherits the collection', substr_count($page, '<span class="meta"><time datetime="2026-03-05">03/05/2026</time>') === 1);
$check('a widget has its own', str_contains($page, '<span class="meta"><time datetime="2026-03-05">3/5/26</time>'));
$check('another collection takes the site format', str_contains($page, '<span class="meta"><time datetime="2026-03-05">5 Mar 2026</time>'));

// OUT-4: the policy follows the site's own protocol.
$check('https site blocks http images', str_contains(Engine::handle($dir, 'GET', '/sub/', 'https://example.com/sub/', '2026-12-05')['headers']['Content-Security-Policy'], "img-src 'self' https: data:"));
$check('http site allows http images', str_contains(Engine::handle($dir, 'GET', '/sub/', 'http://example.com/sub/', '2026-12-05')['headers']['Content-Security-Policy'], "img-src 'self' https: http: data:"));

// Static export (STA-1 to STA-8).
$put('site.json', json_encode([
	'specVersion' => '0.1', 'name' => 'St', 'description' => 'D', 'url' => 'https://example.com/', 'language' => 'en',
	'redirects' => ['/old' => '/about/'],
	'formats' => ['md'],
	'taxonomies' => ['tag' => ['title' => 'Tags', 'terms' => ['a' => 'A']]],
	'collections' => ['blog' => ['path' => '/blog/', 'title' => 'Blog', 'pageSize' => 1, 'formatPageSize' => 1, 'formats' => ['json'], 'taxonomies' => ['tag'], 'index' => 'content/blog/index.json']],
	'pages' => ['/' => ['title' => 'Home', 'source' => 'content/home.html'], '/about/' => ['title' => 'About', 'source' => 'content/home.html'], '/soon/' => ['title' => 'Soon', 'source' => 'content/home.html', 'published' => '2999-01-01']],
]));
$put('content/home.html', '<p>Hi</p>');
$put('content/blog/index.json', json_encode([
	'one' => ['title' => 'One', 'source' => 'b.html', 'published' => '2026-01-01', 'terms' => ['tag' => ['a']]],
	'two' => ['title' => 'Two', 'source' => 'b.html', 'published' => '2026-02-01'],
]));
$put('content/blog/b.html', '<h2>B</h2>');
$put('public/assets/x.css', 'a{}');
$put('public/evil.php', '<?php echo 1;');
$put('public/robots.txt', "# Generated by pluma. Do not edit.\nSitemap: http://localhost/old/sitemap.xml\n");
$out = dirname($dir) . '/static-' . basename($dir);
mkdir($out);
$messages = StaticSite::run($dir, $out);
$check('static home', is_file("{$out}/index.html") && str_contains(file_get_contents("{$out}/index.html"), '<p>Hi</p>'));
$check('static listing pages', is_file("{$out}/blog/index.html") && is_file("{$out}/blog/page/2/index.html") && ! is_file("{$out}/blog/page/3/index.html"));
$check('static article and term', is_file("{$out}/blog/one/index.html") && is_file("{$out}/blog/tag/a/index.html"));
$check('static formats', is_file("{$out}/index.md") && is_file("{$out}/about.md") && is_file("{$out}/blog.json") && is_file("{$out}/blog/page/2.json") && is_file("{$out}/blog/one.json"));
$check('static discovery files', is_file("{$out}/sitemap.xml") && str_contains(file_get_contents("{$out}/robots.txt"), 'Sitemap: https://example.com/sitemap.xml'));
$check('a stale generated robots.txt is replaced', ! str_contains(file_get_contents("{$out}/robots.txt"), 'localhost') && array_filter($messages, static fn($m) => str_contains($m, 'replaced the generated public/robots.txt')) !== []);
$check('static 404 page', is_file("{$out}/404.html"));
$check('static leaves out unpublished pages', ! is_dir("{$out}/soon"));
$check('static copies assets, not code', is_file("{$out}/assets/x.css") && ! is_file("{$out}/evil.php"));
$check('static redirects', str_contains(file_get_contents("{$out}/_redirects"), "/old /about/ 301\n/old/ /about/ 301\n"));
$headers = file_get_contents("{$out}/_headers");
$check('static headers', str_contains($headers, "/*\n  X-Content-Type-Options: nosniff") && str_contains($headers, "Content-Security-Policy: default-src 'self'") && str_contains($headers, "/*.json\n  X-Robots-Tag: noindex"));
$apache = file_get_contents("{$out}/.htaccess");
$check('static apache file', str_contains($apache, 'ErrorDocument 404 /404.html') && str_contains($apache, 'Header always set X-Frame-Options "DENY"')
	&& str_contains($apache, 'RedirectMatch 301 "^/old/?$" "/about/"') && str_contains($apache, 'DirectoryIndex index.html') && str_contains($apache, 'Require all denied'));
$dynamic = dirname($dir) . '/dyn-' . basename($dir);
mkdir($dynamic);
$before = file_get_contents("{$dir}/site.json");
PlumaCMS\Engine\Build::run($dir, $dynamic, 'https://prod.example/');
$check('--url is written to the deployment .env, not site.json', file_get_contents("{$dynamic}/.env") === "PLUMA_SITE_URL=https://prod.example/\n" && ! isset(json_decode(file_get_contents("{$dynamic}/site/site.json"), true)['url']));
$check('--url leaves the site alone', file_get_contents("{$dir}/site.json") === $before);
file_put_contents("{$dynamic}/.env", "PLUMA_SITE_URL=https://kept.example/\n");
$again = PlumaCMS\Engine\Build::run($dir, $dynamic, 'https://prod.example/');
$check('a deployment .env that disagrees is reported', array_filter($again, static fn($m) => str_contains($m, 'wins over --url')) !== []);
unlink("{$dynamic}/.env");
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dynamic, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
	$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($dynamic);
$other = dirname($dir) . '/static2-' . basename($dir);
mkdir($other);
StaticSite::run($dir, $other, 'https://other.example/shop/');
$check('--url sets the address for the build', str_contains(file_get_contents("{$other}/sitemap.xml"), '<loc>https://other.example/shop/about/</loc>')
	&& str_contains(file_get_contents("{$other}/robots.txt"), 'Sitemap: https://other.example/shop/sitemap.xml')
	&& str_contains(file_get_contents("{$other}/index.html"), '<link rel="canonical" href="https://other.example/shop/">')
	&& str_contains(file_get_contents("{$other}/.htaccess"), 'ErrorDocument 404 /shop/404.html'));
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($other, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
	$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($other);
$check('static has no local-address warning for a public url', ! array_filter($messages, static fn($m) => str_contains($m, 'local address')));
$put('content/form.html', '<pluma-form name="contact"></pluma-form>');
$put('site.json', str_replace('"pages":{', '"pages":{"/contact/":{"title":"Contact","source":"content/form.html"},', file_get_contents("{$dir}/site.json")));
try {
	StaticSite::run($dir, $out);
	$check('static refuses a form', false);
} catch (RuntimeException $e) {
	$check('static refuses a form', str_contains($e->getMessage(), '/contact/'));
}
$check('refusal leaves the earlier build alone', is_file("{$out}/index.html"));
$swept = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($swept as $file) {
	$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($out);

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($files as $file) {
	$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($dir);

echo $failed === 0 ? "PASS\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
