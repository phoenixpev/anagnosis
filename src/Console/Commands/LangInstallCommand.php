<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Installs a Tesseract `.traineddata` language pack with mandatory SHA-256 verification.
 */
final class LangInstallCommand extends Command
{
    private const string DEFAULT_BASE_URL = 'https://github.com/tesseract-ocr/tessdata_fast/raw/main';

    protected $signature = 'ocr:lang:install
        {lang : Language pack code (e.g. eng, deu, fra, jpn)}
        {--dir= : Target tessdata directory (defaults to configured ocr.drivers.tesseract.tessdata_dir)}
        {--sha256= : Required expected SHA-256 hex digest of the .traineddata file}
        {--source= : Optional local file path or https:// URL to download from}';

    protected $description = 'Install a Tesseract language pack after strict SHA-256 verification.';

    public function handle(ScratchFileManager $scratchFiles): int
    {
        $langArg = $this->argument('lang');
        $lang = is_string($langArg) ? trim($langArg) : '';

        if ($lang === '' || preg_match('/^[a-z]{2,3}(?:_[a-zA-Z0-9]+)?$/', $lang) !== 1) {
            $this->components->error("Invalid language code '{$lang}'.");

            return self::FAILURE;
        }

        $shaOption = $this->option('sha256');
        $expectedSha = is_string($shaOption) ? strtolower(trim($shaOption)) : '';
        if (preg_match('/^[0-9a-f]{64}$/', $expectedSha) !== 1) {
            $this->components->error('A valid 64-character hex --sha256 digest is required before installing language data.');

            return self::FAILURE;
        }

        $dirOption = $this->option('dir');
        $configuredDir = config('ocr.drivers.tesseract.tessdata_dir');
        $targetDir = is_string($dirOption) && trim($dirOption) !== ''
            ? trim($dirOption)
            : (is_string($configuredDir) && trim($configuredDir) !== '' ? trim($configuredDir) : '');

        if ($targetDir === '' || str_contains($targetDir, "\0") || str_contains($targetDir, '..')) {
            $this->components->error('Specify a valid tessdata directory via --dir or TESSDATA_DIR.');

            return self::FAILURE;
        }

        $sourceOption = $this->option('source');
        $source = is_string($sourceOption) && trim($sourceOption) !== ''
            ? trim($sourceOption)
            : self::DEFAULT_BASE_URL."/{$lang}.traineddata";

        return $scratchFiles->withWorkspace(function (string $workspace) use ($lang, $expectedSha, $targetDir, $source): int {
            $tempFile = $workspace.DIRECTORY_SEPARATOR."{$lang}.traineddata";

            if ($this->isRemoteUri($source)) {
                if (! str_starts_with(strtolower($source), 'https://')) {
                    $this->components->error('Only https:// URLs or local file paths are permitted for --source.');

                    return self::FAILURE;
                }

                try {
                    $response = Http::timeout(60)->connectTimeout(15)->get($source);
                } catch (\Throwable $e) {
                    $this->components->error('Failed to download language pack: '.$e->getMessage());

                    return self::FAILURE;
                }

                if (! $response->successful() || $response->body() === '') {
                    $this->components->error('Language pack download returned HTTP '.$response->status().'.');

                    return self::FAILURE;
                }

                if (@file_put_contents($tempFile, $response->body(), LOCK_EX) === false) {
                    $this->components->error('Failed to store downloaded language pack in scratch workspace.');

                    return self::FAILURE;
                }
            } else {
                if (str_contains($source, "\0") || ! is_file($source)) {
                    $this->components->error("Source language pack file not found: {$source}");

                    return self::FAILURE;
                }

                if (! @copy($source, $tempFile)) {
                    $this->components->error('Failed to stage local language pack for verification.');

                    return self::FAILURE;
                }
            }

            $actualSha = hash_file('sha256', $tempFile);
            if (! is_string($actualSha) || ! hash_equals($expectedSha, strtolower($actualSha))) {
                @unlink($tempFile);
                $this->components->error(
                    "SHA-256 verification failed for '{$lang}'. Expected {$expectedSha}, got ".($actualSha !== false ? strtolower($actualSha) : 'unreadable').'.',
                );

                return self::FAILURE;
            }

            if (! is_dir($targetDir) && ! @mkdir($targetDir, 0755, true) && ! is_dir($targetDir)) {
                $this->components->error("Unable to create tessdata directory: {$targetDir}");

                return self::FAILURE;
            }

            $destination = rtrim($targetDir, '\\/').DIRECTORY_SEPARATOR."{$lang}.traineddata";
            $stagedTarget = $destination.'.'.bin2hex(random_bytes(4)).'.tmp';

            if (! @copy($tempFile, $stagedTarget)) {
                $this->components->error("Failed to copy verified language pack to {$destination}.");

                return self::FAILURE;
            }

            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($stagedTarget, 0644);
            }

            if (! @rename($stagedTarget, $destination)) {
                @unlink($stagedTarget);
                $this->components->error("Failed to finalize language pack installation at {$destination}.");

                return self::FAILURE;
            }

            $this->components->info("Installed verified language pack '{$lang}' to {$destination}.");

            return self::SUCCESS;
        });
    }

    private function isRemoteUri(string $source): bool
    {
        return preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\//', $source) === 1;
    }
}
