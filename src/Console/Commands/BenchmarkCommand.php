<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Console\Commands;

use Illuminate\Console\Command;
use Phoenixpev\Anagnosis\Data\OcrDocumentInput;
use Phoenixpev\Anagnosis\Enums\OcrProfile;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\OcrManager;
use Phoenixpev\Anagnosis\Storage\ScratchFileManager;

/**
 * Runs a repeatable OCR latency and confidence benchmark for a driver/profile pair.
 */
final class BenchmarkCommand extends Command
{
    // Minimal 1x1 white PNG so benchmarks run cleanly even without ext-gd.
    private const string SAMPLE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==';

    protected $signature = 'ocr:benchmark
        {--driver=fixture : OCR driver to benchmark}
        {--profile=balanced : OCR profile to benchmark}
        {--iterations=5 : Number of timed iterations (1-100)}';

    protected $description = 'Benchmark OCR driver throughput, latency percentiles, and memory delta.';

    public function handle(OcrManager $ocrManager, ScratchFileManager $scratchFiles): int
    {
        $driverOption = $this->option('driver');
        $driverName = is_string($driverOption) && trim($driverOption) !== '' ? trim($driverOption) : 'fixture';

        $profileOption = $this->option('profile');
        $profileValue = is_string($profileOption) && trim($profileOption) !== '' ? trim($profileOption) : OcrProfile::Balanced->value;
        $profile = OcrProfile::tryFrom($profileValue);
        if ($profile === null) {
            $this->components->error("Invalid OCR profile: {$profileValue}");

            return self::FAILURE;
        }

        $iterOption = $this->option('iterations');
        $iterations = is_numeric($iterOption) ? max(1, min(100, (int) $iterOption)) : 5;

        return $scratchFiles->withWorkspace(function (string $workspace) use ($ocrManager, $driverName, $profile, $iterations): int {
            $samplePath = $workspace.DIRECTORY_SEPARATOR.'benchmark-sample.png';
            $bytes = base64_decode(self::SAMPLE_PNG_BASE64, true);
            if (! is_string($bytes) || @file_put_contents($samplePath, $bytes, LOCK_EX) === false) {
                $this->components->error('Unable to create temporary benchmark image.');

                return self::FAILURE;
            }

            /** @var list<float> $timings */
            $timings = [];
            $confidenceSum = 0.0;
            $memBefore = memory_get_usage(true);

            try {
                $input = OcrDocumentInput::fromPath($samplePath, 'benchmark-sample.png', 'image/png');
                for ($i = 0; $i < $iterations; $i++) {
                    $started = hrtime(true);
                    $result = $ocrManager->driver($driverName)
                        ->usingProfile($profile)
                        ->scan($input);
                    $elapsedMs = (hrtime(true) - $started) / 1_000_000.0;
                    $timings[] = $elapsedMs;
                    $confidenceSum += $result->averageConfidence;
                }
            } catch (OcrException|\InvalidArgumentException $e) {
                $this->components->error('Benchmark failed: '.$e->getMessage());

                return self::FAILURE;
            }

            $memDeltaKb = round((memory_get_usage(true) - $memBefore) / 1024.0, 2);
            sort($timings, SORT_NUMERIC);
            $count = count($timings);
            $avgMs = round(array_sum($timings) / $count, 2);
            $minMs = round($timings[0], 2);
            $maxMs = round($timings[$count - 1], 2);
            $medianMs = round($timings[intdiv($count, 2)], 2);
            $p95Idx = min($count - 1, (int) ceil($count * 0.95) - 1);
            $p95Ms = round($timings[$p95Idx], 2);
            $avgConfidence = round($confidenceSum / $count, 4);

            $this->table(
                ['Metric', 'Value'],
                [
                    ['Driver', $driverName],
                    ['Profile', $profile->value],
                    ['Iterations', (string) $count],
                    ['Min (ms)', (string) $minMs],
                    ['Median (ms)', (string) $medianMs],
                    ['Average (ms)', (string) $avgMs],
                    ['P95 (ms)', (string) $p95Ms],
                    ['Max (ms)', (string) $maxMs],
                    ['Avg Confidence', (string) $avgConfidence],
                    ['Memory Delta (KB)', (string) $memDeltaKb],
                ],
            );

            return self::SUCCESS;
        });
    }
}
