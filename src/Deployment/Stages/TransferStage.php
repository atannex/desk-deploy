<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Builders\ArtifactBuilder;
use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\CapabilityUnavailableException;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;
use Atannex\DeskDeploy\Support\Duration;
use Atannex\DeskDeploy\Support\Filesystem;
use Atannex\DeskDeploy\Transfers\ArtifactUploader;
use Atannex\DeskDeploy\Transfers\FileSynchronizer;
use Atannex\DeskDeploy\Transfers\PublicDirectoryPublisher;

/**
 * Transfers the build to the target.
 *
 * Atomic: into the new, empty release directory - as one archive extracted
 * remotely when unzip is available, otherwise file by file.
 * In-place: synchronised into the live directory using the remote manifest
 * (changed files only, protected paths never touched, each file replaced
 * atomically), plus the optional separate public directory.
 */
final class TransferStage implements PipelineStage
{
    public function __construct(
        private readonly BuildManager $builds,
        private readonly ArtifactBuilder $artifacts,
        private readonly FileSynchronizer $synchronizer,
        private readonly ArtifactUploader $uploader,
        private readonly PublicDirectoryPublisher $publisher,
        private readonly HookExecutor $hooks,
        private readonly Filesystem $files,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::TRANSFER;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $this->hooks->run(HookPoint::BEFORE_UPLOAD, $context, $this->hookDirectory($context));

        $message = $context->strategy->name() === 'atomic'
            ? $this->transferRelease($context)
            : $this->synchronize($context);

        $this->hooks->run(HookPoint::AFTER_UPLOAD, $context);

        return StageOutcome::passed($message);
    }

    private function transferRelease(DeploymentContext $context): string
    {
        $build = $context->build();
        $destination = $context->applicationPath();
        $index = $this->synchronizer->scan($build->directory, $this->builds->matcher($context->environment));
        $archive = $context->environment->get('transfer.archive', 'auto');
        $canExtract = $context->can(DeploymentCapability::ARCHIVE_EXTRACTION);

        if ($archive === true && ! $canExtract) {
            throw new CapabilityUnavailableException('transfer.archive is true but the server cannot extract archives (unzip is unavailable). Set it to "auto" or false.');
        }

        if ($archive !== false && $canExtract) {
            $this->files->ensureDirectory($this->builds->artifactRoot(), 0700);
            $artifactPath = $this->builds->artifactRoot().'/'.$context->release()->id.'-'.substr($context->id, -6).'.zip';
            $artifact = $this->artifacts->packageIndex($index, $artifactPath, array_filter(['commit' => $context->commit]));
            $context->temporaryPaths[] = $artifactPath;
            $context->temporaryPaths[] = $artifactPath.'.sha256';

            $this->uploader->upload($context, $artifact->path, $artifact->checksum, $destination);

            return sprintf('%d files (%s) uploaded as one archive', $artifact->fileCount, Duration::bytes((int) filesize($artifact->path)));
        }

        $plan = $this->synchronizer->plan($index, null);
        $context->plan = $plan;
        $result = $this->synchronizer->apply($plan, $context->connection(), $destination, $context->logger, $this->publisher->options($context) + ['atomic_replace' => false]);

        return sprintf('%d files (%s) uploaded', $result->uploaded, Duration::bytes($result->bytes));
    }

    private function synchronize(DeploymentContext $context): string
    {
        $build = $context->build();
        $connection = $context->connection();
        $layout = $context->layout;
        $index = $this->synchronizer->scan($build->directory, $this->builds->matcher($context->environment));
        $manifestPath = $layout->metadata('manifest.json');

        $plan = $this->synchronizer->plan(
            $index,
            $this->synchronizer->readManifest($connection, $manifestPath),
            $context->environment->strings('transfer.protected'),
            $context->environment->boolean('transfer.delete_removed_files'),
        );
        $context->plan = $plan;

        $result = $this->synchronizer->apply($plan, $connection, $context->environment->path(), $context->logger, $this->publisher->options($context));
        $this->synchronizer->writeManifest($connection, $manifestPath, $index, $context->id, $plan->protected);
        $this->protectMetadata($context);

        $message = sprintf('%d uploaded, %d unchanged, %d deleted (%s)', $result->uploaded, $plan->unchanged, $result->deleted, Duration::bytes($result->bytes));

        if ($build->mode === BuildMode::REMOTE) {
            $message .= '; dependencies will be installed on the server';

            if ($context->environment->publicPath() !== null) {
                // The frontend is compiled on the server later; DependencyStage
                // publishes the server-side public/ once it has been built.
                $message .= ' and public/ published afterwards';
            }
        } elseif ($context->environment->publicPath() !== null) {
            $public = $this->publisher->publish($context, $index);
            $message .= sprintf('; public directory: %d uploaded', $public->uploaded);
        }

        return $message;
    }

    /**
     * Deployment metadata lives inside the application directory on in-place
     * targets; make sure a web server pointed at that directory cannot serve it.
     */
    private function protectMetadata(DeploymentContext $context): void
    {
        $connection = $context->connection();
        $htaccess = $context->layout->metadata('.htaccess');

        if (! $connection->exists($htaccess)) {
            $connection->put($htaccess, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        }
    }

    private function hookDirectory(DeploymentContext $context): string
    {
        return $context->strategy->name() === 'atomic' ? $context->applicationPath() : $context->environment->path();
    }
}
