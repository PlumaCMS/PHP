<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

use LWCMS\Engine\Engine;

set_error_handler(static fn(int $n, string $m, string $f, int $l) => throw new ErrorException($m, 0, $n, $f, $l));
ini_set('error_log', '/dev/null');

$dir = sys_get_temp_dir() . '/lwcms-test-' . bin2hex(random_bytes(6));
$put = static function (string $name, string $data) use ($dir): void {
	$parent = dirname("{$dir}/{$name}");
	if (! is_dir($parent)) {
		mkdir($parent, 0o755, true);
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
$get = static fn(string $uri, string $method = 'GET') => Engine::handle($dir, $method, $uri, null, '2026-12-05');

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
$check('newest first, paged', str_contains($list['body'], '>New</a>') && ! str_contains($list['body'], 'Old &lt;'));
$check('second page', $get('/blog/?page=2')['status'] === 200);
foreach (['/blog/?page=3', '/blog/?page[]=1', '/blog/later', '/blog/draft', '/nope', '/blog/../site.json'] as $uri) {
	$check("404 {$uri}", $get($uri)['status'] === 404);
}
$leak = $get('/leak/');
$check('body outside content refused', $leak['status'] === 500 && ! str_contains($leak['body'], 'SECRET') && ! str_contains($leak['body'], $dir));
$loaded = LWCMS\Engine\Site::load($dir);
$check('site time zone', $loaded->today(new DateTimeImmutable('2026-12-05 03:00 UTC')) === '2026-12-04');
$term = $get('/sub/blog/tag/dev-ops/');
$check('term page', $term['status'] === 200 && str_contains($term['body'], 'Old &lt;') && ! str_contains($term['body'], '>New</a>') && str_contains($term['body'], '<h1>Dev &lt;Ops&gt;</h1>'));
$check('article links its terms', str_contains($get('/blog/old')['body'], 'href="/sub/blog/tag/dev-ops/"'));
foreach (['/blog/tag/empty/', '/blog/tag/future/', '/blog/tag/nope/', '/blog/category/dev-ops/', '/blog/?tag=nope', '/blog/?tag[]=x', '/blog/tag/future', '/blog/tag/dev-ops/?page=2'] as $uri) {
	$check("404 {$uri}", $get($uri)['status'] === 404);
}
foreach (['/blog/?tag=dev-ops', '/blog/index.php?tag=Dev%20%3COps%3E', '/blog/tag/DEV-OPS/', '/blog/tag/dev%20%3Cops%3E'] as $uri) {
	$r = $get($uri);
	$check("old term link {$uri}", $r['status'] === 301 && $r['headers']['Location'] === '/sub/blog/tag/dev-ops/');
}
$map = $get('/sitemap.xml')['body'];
$check('term in sitemap', str_contains($map, '<loc>https://example.com/sub/blog/tag/dev-ops/</loc>') && ! preg_match('#tag/(empty|future)#', $map));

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
LWCMS\Engine\Build::run($dir, $out);
LWCMS\Engine\Build::run($dir, $out);
$check('build layout', is_file("{$out}/public/index.php") && is_file("{$out}/engine/Engine.php") && is_file("{$out}/site/site.json") && is_file("{$out}/public/assets/a.txt"));
$check('build skips code and hidden files', ! file_exists("{$out}/public/assets/shell.php") && ! file_exists("{$out}/public/.env"));
foreach ([$dir, "{$dir}/out", dirname($dir)] as $bad) {
	try {
		LWCMS\Engine\Build::run($dir, $bad);
		$check("build refuses {$bad}", false);
	} catch (RuntimeException) {
	}
}
exec('rm -rf ' . escapeshellarg($out));

LWCMS\Engine\Link::run($dir, 'http://localhost/x/public');
LWCMS\Engine\Link::run($dir, 'http://localhost/x/public');
$check('entry point', str_contains((string) file_get_contents("{$dir}/public/index.php"), "'http://localhost/x/public/'") && is_file("{$dir}/public/.htaccess"));
exec(PHP_BINARY . ' -l ' . escapeshellarg("{$dir}/public/index.php"), $lint, $code);
$check('entry point parses', $code === 0);
$put('public/index.php', '<?php // mine');
try {
	LWCMS\Engine\Link::run($dir, 'http://localhost/');
	$check('keeps a hand-written index.php', false);
} catch (RuntimeException) {
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($files as $file) {
	$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($dir);

echo $failed === 0 ? "PASS\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
