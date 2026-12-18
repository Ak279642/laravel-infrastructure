<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Models\Concerns;

use Ak279642\LaravelInfrastructure\Files\FileDirectoryTemplate;
use Ak279642\LaravelInfrastructure\Files\FilenameFromModel;
use Ak279642\LaravelInfrastructure\Files\FileStorage;
use Ak279642\LaravelInfrastructure\Files\ImageProcessor;
use Ak279642\LaravelInfrastructure\Files\MediaUrl;
use Ak279642\LaravelInfrastructure\Files\PendingFileUploads;
use DateTimeInterface;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Throwable;

trait InteractsWithFiles
{
    /**
     * Files queued here are removed only after a successful update.
     *
     * @var list<array{path:string,disk:string}>
     */
    private array $infrastructurePendingFileDeletes = [];

    /**
     * Files created during the current save attempt.
     *
     * @var list<array{column:string,path:string,disk:string}>
     */
    private array $infrastructureUploadedDuringSave = [];

    private bool $infrastructureExistedBeforeSave = false;

    public function save(array $options = [])
    {
        // Auto-increment IDs and created_at are not guaranteed to exist
        // during "creating". Defer uploads needing either value until after
        // the first insert, then update the file paths in the same transaction.
        if (! $this->exists) {
            $deferred = [];

            foreach ($this->configuredFileAttributes() as $column => $config) {
                $template = $config['directory'] ?? null;

                if (! (bool) ($config['auto_upload'] ?? true) || ! is_string($template)) {
                    continue;
                }

                $needsModelKey = $this->getKey() === null
                    && FileDirectoryTemplate::usesModelKey($template, $this->getKeyName());
                $needsCreatedYear = FileDirectoryTemplate::usesCreatedYear($template);

                if (! $needsModelKey && ! $needsCreatedYear) {
                    continue;
                }

                $value = $this->getAttribute($column);

                if (
                    $value instanceof UploadedFile
                    || (is_string($value) && preg_match('~^https?://~i', $value) === 1)
                ) {
                    $deferred[$column] = $value;
                    $this->setAttribute($column, null);
                }
            }

            if ($deferred !== []) {
                try {
                    return $this->getConnection()->transaction(function () use ($deferred, $options): bool {
                        if (! $this->save($options)) {
                            return false;
                        }

                        foreach ($deferred as $column => $value) {
                            $this->setAttribute($column, $value);
                        }

                        if (! $this->save($options)) {
                            throw new RuntimeException(
                                'Unable to persist deferred model file uploads.',
                            );
                        }

                        return true;
                    });
                } catch (Throwable $exception) {
                    // Never silently leave a successful first insert with a
                    // missing file reference. The transaction has rolled back.
                    throw $exception;
                }
            }
        }

        $this->infrastructureUploadedDuringSave = [];
        $this->infrastructurePendingFileDeletes = [];
        $this->infrastructureExistedBeforeSave = $this->exists;

        try {
            $saved = parent::save($options);
        } catch (Throwable $exception) {
            $this->discardInfrastructureUnpersistedUploads();

            throw $exception;
        }

        if (! $saved) {
            $this->discardInfrastructureUnpersistedUploads();

            return false;
        }

        $this->infrastructureUploadedDuringSave = [];

        return true;
    }

    public static function bootInteractsWithFiles(): void
    {
        static::creating(function (self $model): void {
            $model->storeInfrastructureUploadedFiles();
        });

        static::updating(function (self $model): void {
            $model->storeInfrastructureUploadedFiles();
            $model->captureInfrastructureChangedFiles();
        });

        static::updated(function (self $model): void {
            $model->deleteInfrastructurePendingFiles();
        });

        static::deleted(function (self $model): void {
            $usesSoftDeletes = in_array(
                SoftDeletes::class,
                class_uses_recursive($model),
                true,
            );

            if ($usesSoftDeletes) {
                $model->deleteInfrastructureModelFiles(softDelete: true);

                return;
            }

            $model->deleteInfrastructureModelFiles();
        });

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::registerModelEvent(
                'forceDeleted',
                function (self $model): void {
                    $model->deleteInfrastructureModelFiles();
                },
            );
        }
    }

    /**
     * Override shared file behavior on an application base model.
     *
     * @return array<string, mixed>
     */
    protected function fileOptions(): array
    {
        return [];
    }

    /**
     * Configure file-path attributes on the model.
     *
     * Examples:
     * [
     *     'avatar',
     *     'document' => ['disk' => 'private'],
     * ]
     *
     * @return array<int|string, string|array<string, mixed>>
     */
    protected function fileAttributes(): array
    {
        return [];
    }

    /** Build links from the loaded file path, without querying the model or storage. */
    public function getFileUrl(string $fieldOrPath, ?string $seoName = null): string
    {
        return app(MediaUrl::class)
            ->forModel($this, $fieldOrPath, $seoName);
    }

    public function fileAssetUrl(string $column, ?DateTimeInterface $expiration = null): ?string
    {
        if (! array_key_exists($column, $this->configuredFileAttributes())) {
            return null;
        }
        $path = $this->getAttributes()[$column] ?? null;
        if (! is_string($path) || $path === '') {
            return null;
        }

        return app(MediaUrl::class)
            ->forModel($this, $column, null, $expiration);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function configuredFileAttributes(): array
    {
        $defaults = array_replace(
            (array) config('laravel-infrastructure.files', []),
            $this->fileOptions(),
        );
        $configured = [];

        foreach ($this->fileAttributes() as $key => $value) {
            if (is_int($key) && is_string($value)) {
                $configured[$value] = $defaults;

                continue;
            }

            if (! is_string($key)) {
                continue;
            }

            $configured[$key] = array_replace(
                $defaults,
                is_array($value) ? $value : [],
            );
        }

        return $configured;
    }

    /**
     * Return only file attributes whose audit directory is explicitly owned by
     * the model configuration. Global package directories are never inferred
     * for storage auditing.
     *
     * @return array<string, array<string, mixed>>
     */
    public function auditableFileAttributes(): array
    {
        $modelOptions = $this->fileOptions();
        $configured = [];

        foreach ($this->fileAttributes() as $key => $value) {
            $column = is_int($key) && is_string($value)
                ? $value
                : (is_string($key) ? $key : null);

            if (! is_string($column) || $column === '') {
                continue;
            }

            $attributeOptions = is_array($value) ? $value : [];

            if (! (bool) ($attributeOptions['audit'] ?? $modelOptions['audit'] ?? true)) {
                continue;
            }

            // Storage audit only scans directories explicitly owned by the model.
            $directory = $attributeOptions['directory']
                ?? $modelOptions['directory']
                ?? null;

            if (! is_string($directory) || trim($directory, '/') === '') {
                continue;
            }

            $configured[$column] = array_replace(
                (array) config('laravel-infrastructure.files', []),
                $modelOptions,
                $attributeOptions,
                [
                    'directory' => trim($directory, '/'),
                ],
            );
        }

        return $configured;
    }

    private function storeInfrastructureUploadedFiles(): void
    {
        $storage = app(FileStorage::class);

        foreach ($this->configuredFileAttributes() as $column => $options) {
            if (! (bool) ($options['auto_upload'] ?? true)) {
                continue;
            }

            $file = $this->getAttribute($column);

            $remoteUrl = is_string($file) && preg_match('~^https?://~i', $file) === 1
                ? $file
                : null;
            if (! $file instanceof UploadedFile && $remoteUrl === null) {
                continue;
            }

            $temporaryFile = null;
            if ($remoteUrl !== null) {
                $file = $storage->downloadUrl($remoteUrl);
                $temporaryFile = $file->getPathname();
            }

            try {
                $directory = $options['directory'] ?? null;

                if (
                    ! is_string($directory)
                    || trim($directory, '/') === ''
                ) {
                    throw new RuntimeException(
                        "File field [{$column}] on model [".
                        static::class.
                        '] must define a model-owned directory.',
                    );
                }

                $directory = FileDirectoryTemplate::resolve(trim($directory, '/'), $this);

                $disk = (string) (
                    $options['disk']
                    ?? config('laravel-infrastructure.files.disk', 'public')
                );

                $filename = $options['filename'] ?? null;
                if ($filename === null && isset($options['filename_from'])) {
                    $filename = FilenameFromModel::resolve(
                        $this,
                        $options['filename_from'],
                    );
                }

                if (is_callable($filename)) {
                    $filename = $filename($file, $this, $column);
                }

                if (! is_string($filename)) {
                    $filename = null;
                }

                // Global image settings provide defaults, but never opt a field in.
                $fieldOptions = $this->fileAttributes()[$column] ?? [];
                $modelOptions = $this->fileOptions();
                $image = is_array($fieldOptions) && array_key_exists('image', $fieldOptions)
                    ? $fieldOptions['image']
                    : ($modelOptions['image'] ?? null);
                $processImage = $image === true || is_array($image);
                $imageOptions = is_array($image)
                    ? $image
                    : [];

                $path = $processImage
                    ? app(ImageProcessor::class)->store(
                    file: $file,
                    directory: $directory,
                    disk: $disk,
                    filename: $filename,
                    options: $imageOptions,
                )
                    : $storage->store(
                    file: $file,
                    directory: $directory,
                    disk: $disk,
                    filename: $filename,
                );

                $upload = [
                    'column' => $column,
                    'path' => $path,
                    'disk' => $disk,
                ];

                $this->infrastructureUploadedDuringSave[] = $upload;

                $connection = $this->getConnection();

                if ($connection->transactionLevel() > 0) {
                    app(PendingFileUploads::class)->track(
                        (string) $connection->getName(),
                        $connection->transactionLevel(),
                        $path,
                        $disk,
                    );
                }

                $this->setAttribute($column, $path);
            } finally {
                if ($temporaryFile !== null) {
                    @unlink($temporaryFile);
                }
            }
        }
    }

    private function discardInfrastructureUnpersistedUploads(): void
    {
        if ($this->infrastructureUploadedDuringSave === []) {
            $this->infrastructurePendingFileDeletes = [];

            return;
        }

        $discard = [];

        foreach ($this->infrastructureUploadedDuringSave as $upload) {
            if ($this->infrastructureUploadWasPersisted($upload)) {
                continue;
            }

            $discard[] = [
                'path' => $upload['path'],
                'disk' => $upload['disk'],
            ];
        }

        if ($discard !== []) {
            $connection = $this->getConnection();

            app(PendingFileUploads::class)->discard(
                $discard,
                (string) $connection->getName(),
            );
        }

        $this->infrastructureUploadedDuringSave = [];
        $this->infrastructurePendingFileDeletes = [];
    }

    /**
     * @param  array{column:string,path:string,disk:string}  $upload
     */
    private function infrastructureUploadWasPersisted(array $upload): bool
    {
        if (! $this->infrastructureExistedBeforeSave) {
            return $this->exists;
        }

        $key = $this->getKey();

        if ($key === null) {
            return false;
        }

        try {
            return (string) $this->newQueryWithoutRelationships()
                ->whereKey($key)
                ->value($upload['column']) === $upload['path'];
        } catch (Throwable) {
            // If the connection is already in a failed transactional state,
            // rollback tracking remains responsible for cleanup. Avoid deleting
            // a file that may already be referenced by a successful DB write.
            return $this->getConnection()->transactionLevel() > 0;
        }
    }

    private function captureInfrastructureChangedFiles(): void
    {
        foreach ($this->configuredFileAttributes() as $column => $options) {
            if (! (bool) ($options['delete_on_replace'] ?? true)) {
                continue;
            }

            if (! $this->isDirty($column)) {
                continue;
            }

            $oldPath = $this->getRawOriginal($column);
            $newPath = $this->getAttributes()[$column] ?? null;

            if (
                ! is_string($oldPath)
                || trim($oldPath) === ''
                || $oldPath === $newPath
            ) {
                continue;
            }

            $this->infrastructurePendingFileDeletes[] = [
                'path' => $oldPath,
                'disk' => (string) (
                    $options['disk']
                    ?? config('laravel-infrastructure.files.disk', 'public')
                ),
            ];
        }
    }

    private function deleteInfrastructurePendingFiles(): void
    {
        if ($this->infrastructurePendingFileDeletes === []) {
            return;
        }

        $files = $this->infrastructurePendingFileDeletes;
        $this->infrastructurePendingFileDeletes = [];

        $this->deleteInfrastructureFilesAfterCommit($files);
    }

    private function deleteInfrastructureModelFiles(bool $softDelete = false): void
    {
        $files = [];

        foreach ($this->configuredFileAttributes() as $column => $options) {
            if ($softDelete && ! (bool) ($options['delete_on_soft_delete'] ?? false)) {
                continue;
            }

            if (! $softDelete && ! (bool) ($options['delete_on_delete'] ?? true)) {
                continue;
            }

            $path = $this->getAttribute($column);

            if (! is_string($path) || trim($path) === '') {
                continue;
            }

            $files[] = [
                'path' => $path,
                'disk' => (string) (
                    $options['disk']
                    ?? config('laravel-infrastructure.files.disk', 'public')
                ),
            ];
        }

        $this->deleteInfrastructureFilesAfterCommit($files);
    }

    /**
     * @param  list<array{path:string,disk:string}>  $files
     */
    private function deleteInfrastructureFilesAfterCommit(array $files): void
    {
        if ($files === []) {
            return;
        }

        $delete = static function () use ($files): void {
            $storage = app(FileStorage::class);

            foreach ($files as $file) {
                $storage->delete($file['path'], $file['disk']);
            }
        };

        $connection = $this->getConnection();

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($delete);

            return;
        }

        $delete();
    }
}
