<?php

namespace App\Console\Commands;

use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

#[Signature('sitemap:generate
    {url : The website URL to crawl (e.g. https://www.landkhoj.com/)}
    {--concurrency=5 : Number of concurrent HTTP requests}
    {--delay=100 : Delay between request batches in milliseconds}
    {--limit=0 : Max URLs to crawl (0 = unlimited)}
    {--timeout=10 : HTTP request timeout in seconds}
    {--keep-query : Keep query strings in URLs (by default they are stripped to avoid canonical duplicates)}
')]
#[Description('Crawl a website and generate an XML sitemap')]
class GenerateSitemapCommand extends Command
{
    private const MAX_URLS_PER_SITEMAP = 50000;

    /** @var list<string> */
    private const SKIP_SEGMENTS = [
        'my-account', 'admin', 'dashboard', 'ajax',
        'login', 'logout', 'register', 'cart', 'checkout',
        'wp-admin', 'wp-json', 'wp-login', 'xmlrpc',
        'feed', 'trackback', 'cgi-bin',
    ];

    /** @var list<string> */
    private const SKIP_EXTENSIONS = [
        'pdf', 'jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'bmp', 'ico',
        'css', 'js', 'json', 'xml',
        'zip', 'rar', 'gz', 'tar', '7z',
        'mp4', 'mp3', 'avi', 'mov', 'wmv', 'flv', 'webm',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'woff', 'woff2', 'ttf', 'eot', 'otf',
    ];

    private string $baseDomain;

    private string $baseScheme;

    private bool $keepQuery = false;

    public function handle(): int
    {
        $startUrl = rtrim($this->argument('url'), '/');

        if (! filter_var($startUrl, FILTER_VALIDATE_URL)) {
            $this->error("Invalid URL: {$startUrl}");

            return self::FAILURE;
        }

        $parsed = parse_url($startUrl);

        if (! isset($parsed['scheme'], $parsed['host'])) {
            $this->error("Could not parse URL: {$startUrl}");

            return self::FAILURE;
        }

        $this->baseScheme = $parsed['scheme'];
        $this->baseDomain = strtolower($parsed['host']);

        $concurrency = max(1, (int) $this->option('concurrency'));
        $delay = max(0, (int) $this->option('delay'));
        $limit = max(0, (int) $this->option('limit'));
        $timeout = max(1, (int) $this->option('timeout'));
        $this->keepQuery = (bool) $this->option('keep-query');

        $disk = Storage::disk('sitemaps');
        $siteDirectory = $this->baseDomain;
        $disk->makeDirectory($siteDirectory);
        $outputPath = $disk->path("{$siteDirectory}/sitemap.xml");

        $client = new Client([
            'timeout' => $timeout,
            'connect_timeout' => 5,
            'allow_redirects' => ['max' => 5],
            'headers' => [
                'User-Agent' => 'SitemapGenerator/1.0 (Laravel Artisan Command)',
                'Accept' => 'text/html,application/xhtml+xml',
            ],
            'http_errors' => false,
        ]);

        $this->info("Crawling {$this->baseScheme}://{$this->baseDomain}");
        $this->info("Concurrency: {$concurrency} | Delay: {$delay}ms | Limit: ".($limit ?: 'unlimited'));
        $this->newLine();

        $queue = new \SplQueue;
        $normalizedStart = $this->normalizeUrl($startUrl) ?? $startUrl;
        $queue->enqueue($normalizedStart);

        /** @var array<string, true> $visited */
        $visited = [$normalizedStart => true];

        /** @var list<array{loc: string, lastmod: string|null, priority: string}> $urls */
        $urls = [];

        $startTime = microtime(true);
        $crawledCount = 0;
        $failedCount = 0;

        while (! $queue->isEmpty()) {
            if ($limit > 0 && $crawledCount >= $limit) {
                break;
            }

            $batchSize = min($concurrency, $queue->count());

            if ($limit > 0) {
                $batchSize = min($batchSize, $limit - $crawledCount);
            }

            $batchUrls = [];

            for ($i = 0; $i < $batchSize && ! $queue->isEmpty(); $i++) {
                $batchUrls[] = $queue->dequeue();
            }

            $requests = function () use ($batchUrls) {
                foreach ($batchUrls as $index => $url) {
                    yield $index => new Request('GET', $url);
                }
            };

            $pool = new Pool($client, $requests(), [
                'concurrency' => $concurrency,
                'fulfilled' => function (ResponseInterface $response, int $index) use ($batchUrls, &$visited, $queue, &$urls, &$crawledCount, $startTime, $limit) {
                    $url = $batchUrls[$index];
                    $statusCode = $response->getStatusCode();

                    if ($statusCode >= 200 && $statusCode < 400) {
                        $lastmod = $response->getHeaderLine('Last-Modified');
                        $lastmodDate = null;

                        if ($lastmod) {
                            $timestamp = strtotime($lastmod);

                            if ($timestamp !== false) {
                                $lastmodDate = date('Y-m-d', $timestamp);
                            }
                        }

                        $urls[] = [
                            'loc' => $url,
                            'lastmod' => $lastmodDate,
                            'priority' => $this->determinePriority($url),
                        ];
                    }

                    $crawledCount++;
                    $this->printProgress($crawledCount, $queue->count(), count($urls), $startTime, $limit);

                    $contentType = $response->getHeaderLine('Content-Type');

                    if (! str_contains($contentType, 'text/html')) {
                        return;
                    }

                    if ($statusCode < 200 || $statusCode >= 400) {
                        return;
                    }

                    try {
                        $html = (string) $response->getBody();
                        $crawler = new Crawler($html, $url);
                        $links = $crawler->filter('a[href]')->each(fn (Crawler $node) => $node->attr('href'));
                    } catch (\Throwable) {
                        return;
                    }

                    foreach ($links as $href) {
                        if (empty($href)) {
                            continue;
                        }

                        $resolved = $this->resolveUrl($href, $url);

                        if ($resolved === null) {
                            continue;
                        }

                        $normalized = $this->normalizeUrl($resolved);

                        if ($normalized === null) {
                            continue;
                        }

                        if (! $this->isSameDomain($normalized)) {
                            continue;
                        }

                        if ($this->shouldSkip($normalized)) {
                            continue;
                        }

                        if (isset($visited[$normalized])) {
                            continue;
                        }

                        $visited[$normalized] = true;
                        $queue->enqueue($normalized);
                    }
                },
                'rejected' => function (\Throwable $reason, int $index) use (&$crawledCount, &$failedCount) {
                    $crawledCount++;
                    $failedCount++;
                },
            ]);

            $pool->promise()->wait();

            if ($delay > 0 && ! $queue->isEmpty()) {
                usleep($delay * 1000);
            }
        }

        $this->newLine(2);

        $elapsed = $this->formatElapsed(microtime(true) - $startTime);
        $this->info('Crawl complete! Found '.count($urls)." URLs in {$elapsed}");

        if ($failedCount > 0) {
            $this->warn("{$failedCount} requests failed.");
        }

        if (empty($urls)) {
            $this->warn('No URLs found. The site may be blocking requests or returning non-HTML content.');

            return self::FAILURE;
        }

        sort($urls);

        $filesWritten = $this->writeXml($outputPath, $urls);

        foreach ($filesWritten as $file) {
            $this->info("Sitemap written to: {$file}");
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array{loc: string, lastmod: string|null, priority: string}>  $urls
     * @return list<string>
     */
    private function writeXml(string $outputPath, array $urls): array
    {
        $totalUrls = count($urls);

        if ($totalUrls <= self::MAX_URLS_PER_SITEMAP) {
            $this->writeSingleSitemap($outputPath, $urls);

            return [$outputPath];
        }

        $chunks = array_chunk($urls, self::MAX_URLS_PER_SITEMAP);
        $extension = pathinfo($outputPath, PATHINFO_EXTENSION) ?: 'xml';
        $basename = pathinfo($outputPath, PATHINFO_FILENAME);
        $directory = pathinfo($outputPath, PATHINFO_DIRNAME);
        $sitemapFiles = [];

        foreach ($chunks as $index => $chunk) {
            $filename = $directory.'/'.$basename.'-'.($index + 1).'.'.$extension;
            $this->writeSingleSitemap($filename, $chunk);
            $sitemapFiles[] = $filename;
        }

        $this->writeSitemapIndex($outputPath, $sitemapFiles);
        $sitemapFiles[] = $outputPath;

        return $sitemapFiles;
    }

    /**
     * @param  list<array{loc: string, lastmod: string|null, priority: string}>  $urls
     */
    private function writeSingleSitemap(string $path, array $urls): void
    {
        $writer = new \XMLWriter;
        $writer->openUri($path);
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('urlset');
        $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        foreach ($urls as $entry) {
            $writer->startElement('url');
            $writer->writeElement('loc', $entry['loc']);

            if (! empty($entry['lastmod'])) {
                $writer->writeElement('lastmod', $entry['lastmod']);
            }

            $writer->writeElement('changefreq', 'weekly');
            $writer->writeElement('priority', $entry['priority']);
            $writer->endElement();
        }

        $writer->endElement();
        $writer->endDocument();
        $writer->flush();
    }

    /**
     * @param  list<string>  $sitemapFiles
     */
    private function writeSitemapIndex(string $path, array $sitemapFiles): void
    {
        $writer = new \XMLWriter;
        $writer->openUri($path);
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('sitemapindex');
        $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        $today = date('Y-m-d');

        foreach ($sitemapFiles as $file) {
            $writer->startElement('sitemap');
            $writer->writeElement('loc', basename($file));
            $writer->writeElement('lastmod', $today);
            $writer->endElement();
        }

        $writer->endElement();
        $writer->endDocument();
        $writer->flush();
    }

    private function resolveUrl(string $href, string $baseUrl): ?string
    {
        $href = trim($href);

        if ($href === '' || $href === '#') {
            return null;
        }

        if (preg_match('/^(mailto|javascript|tel|data|ftp):/i', $href)) {
            return null;
        }

        try {
            $resolved = UriResolver::resolve(new Uri($baseUrl), new Uri($href));

            return (string) $resolved;
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeUrl(string $url): ?string
    {
        $parsed = parse_url($url);

        if ($parsed === false || ! isset($parsed['scheme'], $parsed['host'])) {
            return null;
        }

        $scheme = strtolower($parsed['scheme']);

        if (! in_array($scheme, ['http', 'https'])) {
            return null;
        }

        $host = strtolower($parsed['host']);
        $port = isset($parsed['port']) ? ':'.$parsed['port'] : '';
        $path = $parsed['path'] ?? '/';

        // Remove trailing slash except for root
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        // Fragments are always dropped. Query strings are dropped by default
        // to collapse canonical duplicates (sort/filter variants), unless
        // --keep-query is passed.
        $query = '';

        if ($this->keepQuery && ! empty($parsed['query'])) {
            parse_str($parsed['query'], $params);
            ksort($params);
            $query = '?'.http_build_query($params);
        }

        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    private function isSameDomain(string $url): bool
    {
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');

        // Match exact domain or www variant
        return $host === $this->baseDomain
            || $host === 'www.'.$this->baseDomain
            || 'www.'.$host === $this->baseDomain;
    }

    private function shouldSkip(string $url): bool
    {
        $path = strtolower(parse_url($url, PHP_URL_PATH) ?? '');
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        if (in_array($extension, self::SKIP_EXTENSIONS)) {
            return true;
        }

        foreach (self::SKIP_SEGMENTS as $segment) {
            if (str_contains($path, $segment)) {
                return true;
            }
        }

        return false;
    }

    private function determinePriority(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH) ?? '/';

        if ($path === '' || $path === '/') {
            return '1.0';
        }

        $segments = array_filter(explode('/', trim($path, '/')));
        $depth = count($segments);

        return match (true) {
            $depth === 1 => '0.8',
            $depth === 2 => '0.6',
            default => '0.5',
        };
    }

    private function printProgress(int $crawled, int $queueSize, int $found, float $startTime, int $limit): void
    {
        $elapsedSeconds = microtime(true) - $startTime;
        $elapsed = $this->formatElapsed($elapsedSeconds);

        // Calculate percentage and ETA
        if ($limit > 0) {
            // With a limit, we know the exact total
            $percent = min(100, round(($crawled / $limit) * 100, 1));
            $remaining = $crawled > 0
                ? ($elapsedSeconds / $crawled) * ($limit - $crawled)
                : 0;
        } else {
            // Without a limit, estimate based on crawled vs total discovered
            $totalDiscovered = $crawled + $queueSize;
            $percent = $totalDiscovered > 0
                ? round(($crawled / $totalDiscovered) * 100, 1)
                : 0;
            $remaining = $crawled > 0
                ? ($elapsedSeconds / $crawled) * $queueSize
                : 0;
        }

        $eta = $remaining > 0 ? $this->formatElapsed($remaining) : '--';

        $this->output->write(
            "\r  Crawled: {$crawled} | Queue: {$queueSize} | Found: {$found} | {$percent}% | Elapsed: {$elapsed} | ETA: {$eta}       "
        );
    }

    private function formatElapsed(float $seconds): string
    {
        $minutes = (int) floor($seconds / 60);
        $secs = (int) ($seconds % 60);

        if ($minutes > 0) {
            return "{$minutes}m {$secs}s";
        }

        return "{$secs}s";
    }
}
