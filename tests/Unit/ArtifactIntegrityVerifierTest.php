<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Exceptions\ArtifactIntegrityException;
use Atannex\DeskDeploy\Security\ArtifactIntegrityVerifier;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ArtifactIntegrityVerifierTest extends TestCase
{
    private string $zip;

    protected function setUp(): void
    {
        $this->zip = sys_get_temp_dir().'/desk-deploy-artifact-'.bin2hex(random_bytes(4)).'.zip';
    }

    protected function tearDown(): void
    {
        @unlink($this->zip);
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function make(array $entries, ?string $symlink = null): void
    {
        $zip = new ZipArchive;
        $zip->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        if ($symlink !== null) {
            $zip->addFromString($symlink, '/etc/passwd');
            $zip->setExternalAttributesName($symlink, ZipArchive::OPSYS_UNIX, (0120777) << 16);
        }

        $zip->close();
    }

    public function test_accepts_a_clean_artifact(): void
    {
        $this->make(['artisan' => 'x', 'app/User.php' => 'y', '.env.example' => 'z']);

        $this->assertSame(['files' => 3, 'bytes' => 3], (new ArtifactIntegrityVerifier)->inspect($this->zip));
    }

    public function test_rejects_path_traversal(): void
    {
        $this->make(['../../evil.php' => 'x']);

        $this->expectException(ArtifactIntegrityException::class);
        $this->expectExceptionMessage('unsafe');
        (new ArtifactIntegrityVerifier)->inspect($this->zip);
    }

    public function test_rejects_absolute_paths(): void
    {
        $this->make(['/etc/cron.d/x' => 'x']);

        $this->expectException(ArtifactIntegrityException::class);
        (new ArtifactIntegrityVerifier)->inspect($this->zip);
    }

    public function test_rejects_symbolic_links(): void
    {
        $this->make(['artisan' => 'x'], 'public/passwd');

        $this->expectException(ArtifactIntegrityException::class);
        $this->expectExceptionMessage('symbolic link');
        (new ArtifactIntegrityVerifier)->inspect($this->zip);
    }

    public function test_rejects_environment_files(): void
    {
        $this->make(['.env.production' => 'APP_KEY=x']);

        $this->expectException(ArtifactIntegrityException::class);
        $this->expectExceptionMessage('Environment files must never be packaged');
        (new ArtifactIntegrityVerifier)->inspect($this->zip);
    }

    public function test_rejects_archives_that_expand_too_much(): void
    {
        $this->make(['big' => str_repeat('0', 2048)]);

        $this->expectException(ArtifactIntegrityException::class);
        (new ArtifactIntegrityVerifier(maxUncompressedBytes: 1024))->inspect($this->zip);
    }

    public function test_checksum_verification(): void
    {
        $this->make(['a' => 'b']);
        $verifier = new ArtifactIntegrityVerifier;

        $verifier->verifyChecksum($this->zip, strtoupper(hash_file('sha256', $this->zip)).'  app.zip');
        $this->addToAssertionCount(1);

        $this->expectException(ArtifactIntegrityException::class);
        $verifier->verifyChecksum($this->zip, str_repeat('a', 64));
    }
}
