<?php
declare(strict_types=1);

namespace kabachello\Codiware\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\UploadedFile;
use GuzzleHttp\Psr7\Utils;
use kabachello\Codiware\Controller\FileController;
use kabachello\Codiware\Exception\CodiwareException;
use kabachello\Codiware\Http\Responses;
use kabachello\Codiware\Middleware\CodiwareConfig;
use kabachello\Codiware\Service\FileService;
use kabachello\Codiware\Workspace\PathGuard;
use kabachello\Codiware\Workspace\WorkspaceResolver;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;

final class FileUploadTest extends TestCase
{
    private string $workspace;
    private FileController $controller;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/codiware_upload_test_' . bin2hex(random_bytes(8));
        mkdir($this->workspace);
        mkdir($this->workspace . '/Docs');
        $config = new CodiwareConfig([
            'ALLOWED_ROOTS' => [['alias' => 'test', 'path' => $this->workspace]],
            'MAX_UPLOAD_BYTES' => 52428800,
        ]);
        $guard = new PathGuard($config);
        $factory = new HttpFactory();
        $this->controller = new FileController(
            new Responses($factory, $factory),
            new WorkspaceResolver($config),
            $guard,
            new FileService($guard, $config)
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workspace . '/Docs/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->workspace . '/Docs');
        rmdir($this->workspace);
    }

    private function request(array $files = []): ServerRequest
    {
        return (new ServerRequest('POST', '/files/upload'))
            ->withQueryParams(['root' => 'test', 'path' => 'Docs'])
            ->withUploadedFiles($files);
    }

    public function testPhpUploadErrorsAreReportedBeforeMovingAnyFile(): void
    {
        $cases = [
            UPLOAD_ERR_INI_SIZE => [413, 'too_large', 'upload_max_filesize='],
            UPLOAD_ERR_FORM_SIZE => [413, 'too_large', 'form upload size limit'],
            UPLOAD_ERR_PARTIAL => [400, 'upload_failed', 'partially uploaded'],
            UPLOAD_ERR_NO_FILE => [400, 'upload_failed', 'No file'],
            UPLOAD_ERR_NO_TMP_DIR => [500, 'upload_failed', 'temporary directory is missing'],
            UPLOAD_ERR_CANT_WRITE => [500, 'upload_failed', 'could not write'],
            UPLOAD_ERR_EXTENSION => [500, 'upload_failed', 'extension stopped'],
        ];
        foreach ($cases as $error => [$status, $code, $message]) {
            $valid = $this->createMock(UploadedFileInterface::class);
            $valid->method('getError')->willReturn(UPLOAD_ERR_OK);
            $valid->expects(self::never())->method('moveTo');
            $invalid = $this->createMock(UploadedFileInterface::class);
            $invalid->method('getError')->willReturn($error);
            $invalid->method('getClientFilename')->willReturn('document.pdf');
            $invalid->expects(self::never())->method('moveTo');
            try {
                $this->controller->upload($this->request(['first' => $valid, 'second' => $invalid]));
                self::fail('Expected a structured PHP upload error.');
            } catch (CodiwareException $e) {
                self::assertSame($status, $e->httpStatus);
                self::assertSame($code, $e->errorCode);
                self::assertStringContainsString($message, $e->getMessage());
                self::assertSame($error, $e->details['error']);
            }
        }
    }

    public function testOversizedRequestWithDiscardedMultipartBodyIsReported(): void
    {
        $limit = ini_parse_quantity((string)ini_get('post_max_size'));
        if ($limit <= 0 || $limit === PHP_INT_MAX) {
            self::markTestSkipped('Requires an active PHP post_max_size limit.');
        }
        $request = $this->request()->withHeader('Content-Length', (string)($limit + 1));
        try {
            $this->controller->upload($request);
            self::fail('Expected a request size error.');
        } catch (CodiwareException $e) {
            self::assertSame(413, $e->httpStatus);
            self::assertSame('too_large', $e->errorCode);
            self::assertStringContainsString('post_max_size=', $e->getMessage());
        }
    }

    public function testSuccessfulSixAndAHalfMegabytePdfIsSavedUnchanged(): void
    {
        // Simulate a file already accepted by PHP; actual SAPI limits are host configuration.
        $content = '%PDF-1.4\n' . str_repeat('x', 6500000);
        $file = new UploadedFile(Utils::streamFor($content), strlen($content), UPLOAD_ERR_OK, 'document.pdf', 'application/pdf');
        $response = $this->controller->upload($this->request(['file0' => $file]));
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Docs/document.pdf', $data['data']['uploaded'][0]['path']);
        self::assertSame($content, file_get_contents($this->workspace . '/Docs/document.pdf'));
    }
}