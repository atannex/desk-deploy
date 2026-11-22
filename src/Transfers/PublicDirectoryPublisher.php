<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Exceptions\TransferException;
use Atannex\DeskDeploy\Support\Filesystem;
use Atannex\DeskDeploy\Support\PathResolver;

/**
 * Shared hosting layout: the application lives in "path" (outside the web
 * root) while the contents of public/ are published to "public_path"
 * (e.g. ~/public_html). index.php is rewritten so it loads the application
 * from "path".
 */
class PublicDirectoryPublisher
{
    public function __construct(
        private readonly FileSynchronizer $synchronizer,
        private readonly PathResolver $resolver,
        private readonly Filesystem $files,
    ) {}

    public function publish(DeploymentContext $context, LocalFileIndex $index): TransferResult
    {
        $publicPath = (string) $context->environment->publicPath();
        $appPath = $context->environment->path();
        $files = [];
        $rewrittenIndex = null;

        foreach ($index->files as $file) {
            $relative = $file->path;

            if (! str_starts_with($relative, 'public/')) {
                continue;
            }

            $publicRelative = substr($relative, strlen('public/'));

            if ($publicRelative === 'index.php') {
                $rewrittenIndex = $this->rewriteIndex($file, $this->resolver->relative($publicPath, $appPath), $context);
                $file = $rewrittenIndex;
            }

            $files[$publicRelative] = new LocalFile($publicRelative, $file->absolutePath, $file->size, $file->hash, $file->mode);
        }

        if ($rewrittenIndex === null) {
            throw new TransferException('public/index.php was not found in the build; it is required when public_path is configured.');
        }

        $publicIndex = new LocalFileIndex($index->root.'/public', $files);
        $manifestPath = $context->layout->metadata('public-manifest.json');
        $plan = $this->synchronizer->plan(
            $publicIndex,
            $this->synchronizer->readManifest($context->connection(), $manifestPath),
            ['storage'],
            $context->environment->boolean('transfer.delete_removed_files'),
        );

        $result = $this->synchronizer->apply($plan, $context->connection(), $publicPath, $context->logger, $this->options($context));
        $this->synchronizer->writeManifest($context->connection(), $manifestPath, $publicIndex, $context->id, $plan->protected);

        return $result;
    }

    /**
     * Remote builds compile the frontend on the server, after the transfer,
     * into <path>/public. This publishes that server-side public/ directory
     * (with the compiled assets) to public_path: the files are read back
     * from the target into a private local directory and synchronised with
     * the same manifest, protection and index.php rewrite as publish().
     */
    public function publishFromServer(DeploymentContext $context): TransferResult
    {
        $connection = $context->connection();
        $source = $context->layout->within($context->applicationPath(), 'public');

        if (! $connection->isDirectory($source)) {
            throw new TransferException(sprintf('[%s] does not exist on the server, so nothing can be published to public_path.', $source));
        }

        $directory = $this->files->makeTemporaryDirectory(rtrim(sys_get_temp_dir(), '/'), 'desk-deploy-public');
        $context->temporaryPaths[] = $directory;
        $count = $this->download($context, $source, $directory.'/public', '');
        $context->logger->info(sprintf('Read %d public file(s) back from the server for publishing.', $count));

        $environment = $context->environment;
        $index = $this->synchronizer->scan($directory, new ExclusionMatcher(
            $environment->strings('transfer.exclude'),
            $environment->strings('transfer.include'),
            ['/public/hot', '/public/storage'],
            excludeEnvironmentFiles: true,
        ));

        return $this->publish($context, $index);
    }

    private function download(DeploymentContext $context, string $remote, string $local, string $relative): int
    {
        $connection = $context->connection();
        $this->files->ensureDirectory($local, 0700);
        $count = 0;

        foreach ($connection->listDirectory($remote) as $entry) {
            $name = $entry->name;
            $path = ltrim($relative.'/'.$name, '/');

            // Links (public/storage) are never followed; "hot" is a dev-server marker.
            if ($entry->isLink() || $name === '.' || $name === '..' || str_contains($name, '/') || $path === 'hot' || $path === 'storage') {
                continue;
            }

            if ($entry->isDirectory()) {
                $count += $this->download($context, $remote.'/'.$name, $local.'/'.$name, $path);
            } elseif ($entry->isFile()) {
                if (file_put_contents($local.'/'.$name, $connection->read($remote.'/'.$name)) === false) {
                    throw new TransferException(sprintf('Unable to store [public/%s] locally for publishing.', $path));
                }

                $count++;
            }
        }

        return $count;
    }

    private function rewriteIndex(LocalFile $file, string $relativeAppPath, DeploymentContext $context): LocalFile
    {
        $contents = (string) file_get_contents($file->absolutePath);
        $count = 0;
        $rewritten = str_replace("__DIR__.'/../", "__DIR__.'/".$relativeAppPath.'/', $contents, $count);

        if ($count === 0) {
            throw new TransferException('public/index.php does not use the standard Laravel paths (__DIR__.\'/../...\'), so it cannot be adapted for public_path. Adjust it manually or deploy without public_path.');
        }

        // Exclusive, randomly named 0700 directory: never reuse a pre-existing path.
        $directory = $this->files->makeTemporaryDirectory(rtrim(sys_get_temp_dir(), '/'), 'desk-deploy-index');
        $context->temporaryPaths[] = $directory;

        $path = $directory.'/index.php';
        file_put_contents($path, $rewritten);
        $context->logger->info(sprintf('index.php rewritten to load the application from %s', $relativeAppPath));

        return new LocalFile('index.php', $path, strlen($rewritten), (string) hash('xxh128', $rewritten), $file->mode);
    }

    /**
     * @return array{retries: int, retry_delay: int, file_permissions: int|null, directory_permissions: int|null, atomic_replace: bool}
     */
    public function options(DeploymentContext $context): array
    {
        $file = $context->environment->get('transfer.file_permissions');
        $directory = $context->environment->get('transfer.directory_permissions');

        return [
            'retries' => $context->environment->integer('transfer.retries', 3),
            'retry_delay' => $context->environment->integer('transfer.retry_delay', 2),
            'file_permissions' => is_int($file) ? $file : null,
            'directory_permissions' => is_int($directory) ? $directory : null,
            'atomic_replace' => true,
        ];
    }
}
