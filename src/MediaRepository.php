<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Handles validated media uploads, carousel ordering, and asset lookups.
 */
final class MediaRepository
{
    public const MAX_IMAGE_BYTES = 10_485_760; // 10 MB
    public const MAX_VIDEO_BYTES = 104_857_600; // 100 MB

    private const ALLOWED_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private const ALLOWED_VIDEO_MIMES = [
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Validates an uploaded PHP file array and moves it to public/uploads/YYYY/MM/.
     */
    public function uploadMedia(int $workspaceId, array $file, string $publicDir): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('File upload failed or no file was provided.');
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);

        if ($size <= 0 || $size > self::MAX_VIDEO_BYTES) {
            throw new InvalidArgumentException('Media file must be between 1 byte and 100 MB.');
        }

        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new InvalidArgumentException('Uploaded temporary file is missing.');
        }

        return $this->storeValidatedMedia($workspaceId, $tmpPath, $publicDir, is_uploaded_file($tmpPath));
    }

    /**
     * Backward-compatible image upload helper.
     */
    public function uploadImage(int $workspaceId, array $file, string $publicDir): array
    {
        return $this->uploadMedia($workspaceId, $file, $publicDir);
    }

    /**
     * Core validation & storage helper for images and videos.
     */
    public function storeValidatedMedia(
        int $workspaceId,
        string $sourcePath,
        string $publicDir,
        bool $isUploadedFile = true
    ): array {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($sourcePath);
        if (!is_string($mime)) {
            throw new InvalidArgumentException('Unable to detect file MIME type.');
        }

        $isImage = isset(self::ALLOWED_IMAGE_MIMES[$mime]);
        $isVideo = isset(self::ALLOWED_VIDEO_MIMES[$mime]);
        if (!$isImage && !$isVideo) {
            throw new InvalidArgumentException('Unsupported media type. Allowed: JPEG, PNG, WebP, GIF, MP4, MOV.');
        }

        $size = (int) filesize($sourcePath);
        if ($isImage && $size > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('Image must not exceed 10 MB.');
        }

        $width = null;
        $height = null;
        if ($isImage) {
            $dims = @getimagesize($sourcePath);
            if ($dims === false || $dims[0] <= 0 || $dims[1] <= 0) {
                throw new InvalidArgumentException('Invalid or corrupted image file.');
            }
            $width = (int) $dims[0];
            $height = (int) $dims[1];
        }

        $ext = $isImage ? self::ALLOWED_IMAGE_MIMES[$mime] : self::ALLOWED_VIDEO_MIMES[$mime];
        $mediaType = $isImage ? 'image' : 'video';
        $subDir = 'uploads/' . gmdate('Y/m');
        $targetDir = rtrim($publicDir, '/') . '/' . $subDir;
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Failed to create upload directory.');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $relativePath = $subDir . '/' . $filename;
        $destPath = $targetDir . '/' . $filename;

        $moved = $isUploadedFile
            ? move_uploaded_file($sourcePath, $destPath)
            : copy($sourcePath, $destPath);

        if (!$moved) {
            throw new RuntimeException('Failed to store uploaded media.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO media_assets (workspace_id, file_path, mime_type, media_type, width, height, sort_order)
             VALUES (:workspace_id, :file_path, :mime_type, :media_type, :width, :height, 0)'
        );
        $stmt->execute([
            'workspace_id' => $workspaceId,
            'file_path' => $relativePath,
            'mime_type' => $mime,
            'media_type' => $mediaType,
            'width' => $width,
            'height' => $height,
        ]);

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'workspace_id' => $workspaceId,
            'file_path' => $relativePath,
            'cover_image_path' => null,
            'mime_type' => $mime,
            'media_type' => $mediaType,
            'width' => $width,
            'height' => $height,
            'sort_order' => 0,
        ];
    }

    public function storeValidatedImage(
        int $workspaceId,
        string $sourcePath,
        string $publicDir,
        bool $isUploadedFile = true
    ): array {
        return $this->storeValidatedMedia($workspaceId, $sourcePath, $publicDir, $isUploadedFile);
    }

    public function attachCoverImage(
        int $videoAssetId,
        int $workspaceId,
        string $sourcePath,
        string $publicDir,
        bool $isUploadedFile = true
    ): string {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($sourcePath);
        if (!is_string($mime) || !isset(self::ALLOWED_IMAGE_MIMES[$mime])) {
            throw new InvalidArgumentException('Cover thumbnail must be a valid JPEG, PNG, WebP, or GIF.');
        }
        $dims = @getimagesize($sourcePath);
        if ($dims === false || $dims[0] <= 0 || $dims[1] <= 0) {
            throw new InvalidArgumentException('Invalid cover image file.');
        }

        $ext = self::ALLOWED_IMAGE_MIMES[$mime];
        $subDir = 'uploads/' . gmdate('Y/m');
        $targetDir = rtrim($publicDir, '/') . '/' . $subDir;
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Failed to create upload directory.');
        }

        $filename = 'cover_' . bin2hex(random_bytes(14)) . '.' . $ext;
        $relativePath = $subDir . '/' . $filename;
        $destPath = $targetDir . '/' . $filename;

        $moved = $isUploadedFile
            ? move_uploaded_file($sourcePath, $destPath)
            : copy($sourcePath, $destPath);

        if (!$moved) {
            throw new RuntimeException('Failed to store cover image.');
        }

        $this->pdo->prepare(
            'UPDATE media_assets SET cover_image_path = :cover WHERE id = :id AND workspace_id = :ws'
        )->execute([
            'cover' => $relativePath,
            'id' => $videoAssetId,
            'ws' => $workspaceId,
        ]);

        return $relativePath;
    }

    public function attachToPost(int $postId, int $workspaceId, array $mediaIds): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE media_assets
             SET post_id = :post_id, sort_order = :sort_order
             WHERE id = :id AND workspace_id = :workspace_id'
        );

        foreach (array_values($mediaIds) as $index => $mediaId) {
            $stmt->execute([
                'post_id' => $postId,
                'sort_order' => $index,
                'id' => (int) $mediaId,
                'workspace_id' => $workspaceId,
            ]);
        }
    }

    public function listForPosts(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($postIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, post_id, file_path, cover_image_path, mime_type, media_type, width, height, alt_text, sort_order
             FROM media_assets
             WHERE post_id IN ({$placeholders})
             ORDER BY sort_order ASC, id ASC"
        );
        $stmt->execute($postIds);

        $grouped = [];
        foreach ($stmt->fetchAll() as $row) {
            $grouped[(int) $row['post_id']][] = $row;
        }
        return $grouped;
    }

    public function deleteAsset(int $assetId, int $workspaceId, string $publicDir): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT file_path, cover_image_path FROM media_assets WHERE id = :id AND workspace_id = :workspace_id LIMIT 1'
        );
        $stmt->execute(['id' => $assetId, 'workspace_id' => $workspaceId]);
        $row = $stmt->fetch();
        if (!$row) {
            return;
        }

        $this->pdo->prepare('DELETE FROM media_assets WHERE id = :id AND workspace_id = :workspace_id')
            ->execute(['id' => $assetId, 'workspace_id' => $workspaceId]);

        $fullPath = rtrim($publicDir, '/') . '/' . ltrim((string) $row['file_path'], '/');
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
        if (!empty($row['cover_image_path'])) {
            $coverFull = rtrim($publicDir, '/') . '/' . ltrim((string) $row['cover_image_path'], '/');
            if (is_file($coverFull)) {
                @unlink($coverFull);
            }
        }
    }
}
