<?php
declare(strict_types=1);

namespace App;

use RuntimeException;
use ZipArchive;

/**
 * Checks GitHub Releases for newer versions and optionally applies zip releases.
 */
final class ReleaseChecker
{
    private const CACHE_TTL_SECONDS = 21600; // 6 hours

    /** @var callable|null */
    private $fetcher;

    public function __construct(
        private readonly string $currentVersion,
        private readonly string $githubRepo,
        ?callable $fetcher = null
    ) {
        $this->fetcher = $fetcher;
    }

    public function check(bool $forceRefresh = false): array
    {
        $repo = trim($this->githubRepo);
        $base = [
            'current_version' => $this->currentVersion,
            'latest_version' => $this->currentVersion,
            'update_available' => false,
            'release_url' => '',
            'zipball_url' => '',
            'release_notes' => '',
            'error' => null,
        ];

        if ($repo === '') {
            return $base;
        }

        $cacheFile = sys_get_temp_dir() . '/smp_release_' . md5($repo) . '.json';
        if (!$forceRefresh && $this->fetcher === null && is_file($cacheFile)) {
            $age = time() - (int) filemtime($cacheFile);
            if ($age < self::CACHE_TTL_SECONDS) {
                $cached = json_decode((string) file_get_contents($cacheFile), true);
                if (is_array($cached)) {
                    return $this->evaluate($base, $cached);
                }
            }
        }

        try {
            $data = $this->fetcher !== null
                ? ($this->fetcher)($repo)
                : $this->fetchFromGitHub($repo);

            if ($this->fetcher === null && is_array($data)) {
                @file_put_contents($cacheFile, json_encode($data));
            }

            return $this->evaluate($base, is_array($data) ? $data : []);
        } catch (\Throwable $e) {
            $base['error'] = $e->getMessage();
            return $base;
        }
    }

    private function evaluate(array $base, array $release): array
    {
        $tag = ltrim((string) ($release['tag_name'] ?? ''), 'vV');
        if ($tag === '') {
            return $base;
        }

        $base['latest_version'] = $tag;
        $base['update_available'] = version_compare($tag, $this->currentVersion, '>');
        $base['release_url'] = (string) ($release['html_url'] ?? '');
        $base['zipball_url'] = (string) ($release['zipball_url'] ?? '');
        $base['release_notes'] = (string) ($release['body'] ?? '');
        return $base;
    }

    private function fetchFromGitHub(string $repo): array
    {
        $url = "https://api.github.com/repos/{$repo}/releases/latest";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'User-Agent: SocialMediaPlanner-Updater',
            ],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $status >= 400) {
            throw new RuntimeException("GitHub release check failed (HTTP {$status}): {$err}");
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON from GitHub Releases API.');
        }

        return $decoded;
    }

    /**
     * Downloads and extracts a GitHub release zipball over $projectRoot,
     * preserving .env and public/uploads/.
     */
    public function applyZipRelease(string $zipUrl, string $projectRoot): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is required for in-app updates.');
        }
        if ($zipUrl === '') {
            throw new RuntimeException('No release zipball URL provided.');
        }

        $tmpZip = sys_get_temp_dir() . '/smp_update_' . bin2hex(random_bytes(6)) . '.zip';
        $extractDir = sys_get_temp_dir() . '/smp_extract_' . bin2hex(random_bytes(6));

        try {
            $ch = curl_init($zipUrl);
            $fp = fopen($tmpZip, 'wb');
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ['User-Agent: SocialMediaPlanner-Updater'],
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fp);

            if (!$ok || $status >= 400) {
                throw new RuntimeException("Failed to download release archive (HTTP {$status}).");
            }

            $zip = new ZipArchive();
            if ($zip->open($tmpZip) !== true) {
                throw new RuntimeException('Failed to open downloaded zip archive.');
            }
            mkdir($extractDir, 0755, true);
            $zip->extractTo($extractDir);
            $zip->close();

            $entries = array_values(array_diff(scandir($extractDir) ?: [], ['.', '..']));
            $sourceRoot = (count($entries) === 1 && is_dir($extractDir . '/' . $entries[0]))
                ? $extractDir . '/' . $entries[0]
                : $extractDir;

            $this->copyTreePreservingUserFiles($sourceRoot, rtrim($projectRoot, '/'), '');
        } finally {
            @unlink($tmpZip);
        }
    }

    private function copyTreePreservingUserFiles(string $srcDir, string $destDir, string $relPrefix): void
    {
        $items = array_diff(scandir($srcDir) ?: [], ['.', '..']);
        foreach ($items as $item) {
            $rel = $relPrefix === '' ? $item : "{$relPrefix}/{$item}";
            if ($rel === '.env' || $rel === '.env.local' || str_starts_with($rel, 'public/uploads')) {
                continue;
            }

            $srcPath = "{$srcDir}/{$item}";
            $destPath = "{$destDir}/{$item}";

            if (is_dir($srcPath)) {
                if (!is_dir($destPath)) {
                    mkdir($destPath, 0755, true);
                }
                $this->copyTreePreservingUserFiles($srcPath, $destPath, $rel);
            } else {
                copy($srcPath, $destPath);
            }
        }
    }
}
