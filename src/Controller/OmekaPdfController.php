<?php

declare(strict_types=1);

namespace Survos\OmekaBundle\Controller;

use Survos\DataContracts\Path\DataPaths;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Serves an Omeka original PDF from the host app's own origin, so pdf.js can load it.
 *
 * Many Omeka installs send no Access-Control-Allow-Origin header (omeka.lib.jmu.edu does not),
 * and pdf.js reads the file with XHR/fetch, so the browser blocks the direct URL. The first
 * request downloads the file into the cache directory; later requests, including the Range
 * requests pdf.js sends, are served from disk.
 *
 * Not an open proxy: only sources named in `survos_omeka.pdf_proxy.sources` are served, and
 * the file name must be a hex storage id.
 */
final readonly class OmekaPdfController
{
    /**
     * Files are kept in <base>/<source>/files/<hash>.pdf. The base is the configured `cache_dir`, else
     * `cache/omeka` of the app's data tiers (DataPaths, see docs/data-layout.md in harvest), else $fallbackDir.
     *
     * @param array<string, string> $sources     source name => URL prefix of that site's /files/original/
     * @param int                   $maxBytes    largest file that is downloaded
     * @param string                $fallbackDir used when the app has neither `cache_dir` nor DataPaths
     */
    public function __construct(
        private array $sources,
        private int $maxBytes,
        private HttpClientInterface $httpClient,
        private string $fallbackDir,
        private ?string $cacheDir = null,
        private ?DataPaths $dataPaths = null,
    ) {
    }

    #[Route('/omeka-pdf/{source}/{hash}.pdf', name: 'survos_omeka_pdf', requirements: ['source' => '[A-Za-z0-9_.-]+', 'hash' => '[0-9a-f]{32,64}'], methods: ['GET', 'HEAD'])]
    public function __invoke(string $source, string $hash): BinaryFileResponse
    {
        // Symfony config turns the key jmu-snp-rapp into jmu_snp_rapp; accept both spellings in the URL.
        $source = str_replace('-', '_', $source);
        $prefix = $this->sources[$source] ?? throw new NotFoundHttpException();
        $base = $this->cacheDir ?? (null !== $this->dataPaths ? $this->dataPaths->cacheRootDir.'/omeka' : $this->fallbackDir);
        // Dataset directories use the hyphenated code (cache/omeka/jmu-snp-rapp), not the config-normalized key.
        $dir = rtrim($base, '/').'/'.str_replace('_', '-', $source).'/files';
        $file = $dir.'/'.$hash.'.pdf';

        if (!is_file($file)) {
            $this->download(rtrim($prefix, '/').'/'.$hash.'.pdf', $dir, $file);
        }

        return new BinaryFileResponse($file, headers: ['Content-Type' => 'application/pdf', 'Cache-Control' => 'public, max-age=86400']);
    }

    private function download(string $url, string $dir, string $file): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create '.$dir);
        }
        $response = $this->httpClient->request('GET', $url, ['timeout' => 60, 'max_duration' => 120]);
        if (200 !== $response->getStatusCode()) {
            throw new NotFoundHttpException();
        }
        // A part file renamed at the end, so a concurrent request never serves a half-written PDF.
        $tmp = $file.'.'.bin2hex(random_bytes(4)).'.part';
        $out = fopen($tmp, 'wb');
        $size = 0;
        foreach ($this->httpClient->stream($response) as $chunk) {
            $size += \strlen($chunk->getContent());
            if ($size > $this->maxBytes) {
                fclose($out);
                unlink($tmp);
                throw new NotFoundHttpException();
            }
            fwrite($out, $chunk->getContent());
        }
        fclose($out);
        rename($tmp, $file);
    }
}
