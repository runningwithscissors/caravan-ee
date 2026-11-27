<?php

namespace BisonDigital\Caravan\Import;

/**
 * media.ndjson → files in the import upload destination.
 *
 * Each original is copied from --media-from at its WordPress relative path, keeping the
 * year/month folders as EE subfolders (Directory records), verified against the bundle's
 * sha256 when there is one (a mismatch is reported, and the file is still imported), and
 * registered as an EE File.
 *
 * A missing source file is reported and still gets an identity row with ee_id 0, so
 * references to it resolve to "empty" instead of failing.
 *
 * Files are copied before the record's transaction starts writing; a re-run overwrites an
 * orphaned copy only when its checksum differs.
 */
final class MediaImporter
{
    private Context $ctx;
    private ?int $uploadId = null;
    private ?string $basePath = null;
    /** @var array<string, int> relative dir → Directory file_id */
    private array $dirs = [];

    public function __construct(Context $ctx)
    {
        $this->ctx = $ctx;
    }

    public function import(array $media): void
    {
        $this->boot();
        $id = (string) $media['id'];
        $relative = ltrim((string) $media['relative_path'], '/');
        $source = rtrim((string) $this->ctx->mediaFrom, '/') . '/' . $relative;

        if ($relative === '' || str_contains($relative, '..') || ! is_file($source)) {
            $this->ctx->map->record('media', $id, 'file', 0, true, ['missing' => $relative]);
            $this->ctx->report->count('media', 'missing source file');
            $this->ctx->report->note('missing media', $relative !== '' ? $relative : "attachment {$id} has no path");

            return;
        }

        $sha = hash_file('sha256', $source);
        if (! empty($media['sha256']) && $media['sha256'] !== $sha) {
            $this->ctx->report->note('media checksum mismatch (imported anyway)', $relative);
        }

        $dirRel = trim(dirname($relative), './');
        $directoryId = $dirRel === '' ? 0 : $this->directory($dirRel);
        $name = basename($relative);
        $target = $this->basePath . ($dirRel === '' ? '' : $dirRel . '/') . $name;

        if (! is_file($target) || hash_file('sha256', $target) !== $sha) {
            if (! @copy($source, $target)) {
                throw new \RuntimeException("Cannot copy {$source} to {$target}");
            }
            @chmod($target, 0664);
        }

        $fileId = $this->ctx->map->eeId('media', $id);
        $file = $fileId ? ee('Model')->get('File', $fileId)->first() : null;
        if (! $file) {
            // A copy registered by an interrupted run: adopt it.
            $file = ee('Model')->get('File')
                ->filter('upload_location_id', $this->uploadId)
                ->filter('directory_id', $directoryId)
                ->filter('file_name', $name)
                ->first();
        }
        $created = $file === null;
        if ($created) {
            $file = ee('Model')->make('File', [
                'site_id'            => $this->ctx->siteId,
                'upload_location_id' => $this->uploadId,
                'directory_id'       => $directoryId,
                'file_name'          => $name,
            ]);
        }

        $file->model_type = 'File';
        // EE 7.5 files have no alt column: EE's own templates and the control panel use the file's
        // title as its alt text (file field stub: alt="{title}"). WordPress alt text goes there;
        // files without it keep their WordPress title.
        $alt = trim((string) ($media['alt'] ?? ''));
        $file->title = mb_substr($alt !== '' ? $alt : (string) ($media['title'] !== '' ? $media['title'] : $name), 0, 255);
        $file->description = (string) ($media['caption'] !== '' ? $media['caption'] : $media['description']);
        $file->mime_type = (string) ($media['mime_type'] ?? 'application/octet-stream');
        $file->file_size = (int) (filesize($target) ?: 0);
        if (! empty($media['width']) && ! empty($media['height'])) {
            $file->file_hw_original = $media['height'] . ' ' . $media['width'];
        }
        if (! empty($media['date_gmt'])) {
            $file->upload_date = (int) strtotime($media['date_gmt']);
        }
        $file->save();

        $this->ctx->map->record('media', $id, 'file', (int) $file->file_id, true, ['path' => $relative]);
        $this->ctx->report->count('media', $created ? 'created' : 'updated');
        if ($alt !== '') {
            $this->ctx->report->count('media', 'alt text kept as the file title (what EE uses for alt)');
        }
    }

    private function boot(): void
    {
        if ($this->uploadId !== null) {
            return;
        }
        if (empty($this->ctx->mediaFrom) || ! is_dir($this->ctx->mediaFrom)) {
            throw new \RuntimeException('--media-from must be a readable directory: ' . $this->ctx->mediaFrom);
        }
        $this->uploadId = (int) $this->ctx->map->eeId('upload_dir', 'uploads');
        $dest = $this->uploadId ? ee('Model')->get('UploadDestination', $this->uploadId)->first() : null;
        if (! $dest) {
            throw new \RuntimeException('The import upload destination does not exist yet: run the structure phase first.');
        }
        $this->basePath = rtrim(StructureApplier::expandPath((string) $dest->getProperty('server_path')), '/') . '/';
    }

    /**
     * EE Directory records (and folders on disk) for a relative path such as "2024/05".
     */
    private function directory(string $relative): int
    {
        if (isset($this->dirs[$relative])) {
            return $this->dirs[$relative];
        }
        $parentId = 0;
        $path = '';
        foreach (explode('/', $relative) as $segment) {
            $path = $path === '' ? $segment : $path . '/' . $segment;
            if (isset($this->dirs[$path])) {
                $parentId = $this->dirs[$path];
                continue;
            }
            $disk = $this->basePath . $path;
            if (! is_dir($disk) && ! mkdir($disk, 0775, true) && ! is_dir($disk)) {
                throw new \RuntimeException("Cannot create {$disk}");
            }
            $dir = ee('Model')->get('Directory')
                ->filter('upload_location_id', $this->uploadId)
                ->filter('directory_id', $parentId)
                ->filter('file_name', $segment)
                ->first();
            if (! $dir) {
                $dir = ee('Model')->make('Directory', [
                    'site_id'            => $this->ctx->siteId,
                    'upload_location_id' => $this->uploadId,
                    'directory_id'       => $parentId,
                    'file_name'          => $segment,
                ]);
                $dir->save();
                $this->ctx->map->record('media_dir', $path, 'directory', (int) $dir->file_id, true);
            }
            $parentId = (int) $dir->file_id;
            $this->dirs[$path] = $parentId;
        }

        return $parentId;
    }
}
