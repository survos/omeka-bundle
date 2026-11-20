<?php

declare(strict_types=1);

namespace Survos\OmekaBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\OmekaBundle\Controller\OmekaPdfController;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class OmekaPdfControllerTest extends TestCase
{
    private const HASH = 'cb45b7a55e67a3ff35848259ceaedf30';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/omeka-pdf-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*/files/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->dir.'/*/files') ?: [] as $d) {
            rmdir($d);
        }
        foreach (glob($this->dir.'/*') ?: [] as $d) {
            rmdir($d);
        }
        @rmdir($this->dir);
    }

    private function controller(MockHttpClient $client, int $max = 1000): OmekaPdfController
    {
        return new OmekaPdfController(['jmu_snp' => 'https://example.test/files/original/'], $max, $client, $this->dir);
    }

    public function testDownloadsOnceThenServesFromDisk(): void
    {
        $requested = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requested) {
            $requested[] = $url;

            return new MockResponse('%PDF-1.5 body');
        });
        $controller = $this->controller($client);

        $first = $controller('jmu-snp', self::HASH);
        $controller('jmu_snp', self::HASH);

        self::assertSame(['https://example.test/files/original/'.self::HASH.'.pdf'], $requested);
        self::assertSame('%PDF-1.5 body', file_get_contents($first->getFile()->getPathname()));
        self::assertSame('application/pdf', $first->headers->get('Content-Type'));
    }

    public function testUnknownSourceIsNotFetched(): void
    {
        $client = new MockHttpClient(static fn () => self::fail('no request expected'));
        $this->expectException(NotFoundHttpException::class);
        $this->controller($client)('other', self::HASH);
    }

    public function testUpstreamErrorIsNotFound(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 404]));
        $this->expectException(NotFoundHttpException::class);
        $this->controller($client)('jmu_snp', self::HASH);
    }

    public function testOversizeFileIsRejectedAndNotKept(): void
    {
        $client = new MockHttpClient(new MockResponse(str_repeat('x', 50)));
        try {
            $this->controller($client, 10)('jmu_snp', self::HASH);
            self::fail('expected NotFoundHttpException');
        } catch (NotFoundHttpException) {
            self::assertSame([], glob($this->dir.'/jmu-snp/files/*') ?: []);
        }
    }
}
