<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Testing;

use Illuminate\Http\UploadedFile;
use Phoenixpev\Anagnosis\Data\OcrResult;
use Phoenixpev\Anagnosis\Pdf\PurePhpSearchablePdfBuilder;

/**
 * GD-backed programmatic synthetic test document generator (PNG and pure-PHP PDF).
 * Requires zero external binaries and releases GD images safely via `unset()`.
 *
 * @api
 */
final class OcrTestDocument
{
    /** @var list<array{type: 'heading'|'line'|'checkbox', text: string, x: int, y: int, checked?: bool}> */
    private array $elements = [];

    private int $cursorY = 60;

    private float $skewDegrees = 0.0;

    private float $noiseIntensity = 0.0;

    /** @var list<string> */
    private array $tempFiles = [];

    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function __construct(
        private readonly int $width = 800,
        private readonly int $height = 1000,
    ) {}

    public static function make(int $width = 800, int $height = 1000): self
    {
        return new self(max(64, $width), max(64, $height));
    }

    public function heading(string $text, ?int $x = null, ?int $y = null): self
    {
        $posY = $y ?? $this->cursorY;
        $this->elements[] = [
            'type' => 'heading',
            'text' => $text,
            'x' => $x ?? 48,
            'y' => $posY,
        ];
        $this->cursorY = $posY + 42;

        return $this;
    }

    public function line(string $text, ?int $x = null, ?int $y = null): self
    {
        $posY = $y ?? $this->cursorY;
        $this->elements[] = [
            'type' => 'line',
            'text' => $text,
            'x' => $x ?? 48,
            'y' => $posY,
        ];
        $this->cursorY = $posY + 26;

        return $this;
    }

    public function checkbox(string $label, bool $checked = false, ?int $x = null, ?int $y = null): self
    {
        $posY = $y ?? $this->cursorY;
        $this->elements[] = [
            'type' => 'checkbox',
            'text' => $label,
            'x' => $x ?? 48,
            'y' => $posY,
            'checked' => $checked,
        ];
        $this->cursorY = $posY + 28;

        return $this;
    }

    public function skew(float $degrees): self
    {
        $this->skewDegrees = max(-45.0, min(45.0, $degrees));

        return $this;
    }

    public function noise(float $intensity = 0.05): self
    {
        $this->noiseIntensity = max(0.0, min(0.5, $intensity));

        return $this;
    }

    public function toPngBytes(): string
    {
        if (! extension_loaded('gd')) {
            throw new \RuntimeException('The GD extension is required to render synthetic OcrTestDocument PNGs.');
        }

        $image = imagecreatetruecolor($this->width, $this->height);
        if (! $image instanceof \GdImage) {
            throw new \RuntimeException('Failed to allocate GD canvas for OcrTestDocument.');
        }

        try {
            $white = imagecolorallocate($image, 255, 255, 255);
            $black = imagecolorallocate($image, 20, 20, 20);
            $gray = imagecolorallocate($image, 110, 110, 110);

            if (is_int($white)) {
                imagefilledrectangle($image, 0, 0, $this->width, $this->height, $white);
            }

            if (is_int($black)) {
                foreach ($this->elements as $element) {
                    if ($element['type'] === 'heading') {
                        imagestring($image, 5, $element['x'], $element['y'], $element['text'], $black);
                        if (is_int($gray)) {
                            imageline(
                                $image,
                                $element['x'],
                                $element['y'] + 20,
                                min($this->width - 48, $element['x'] + (strlen($element['text']) * 10)),
                                $element['y'] + 20,
                                $gray,
                            );
                        }
                    } elseif ($element['type'] === 'checkbox') {
                        $x = $element['x'];
                        $y = $element['y'];
                        imagerectangle($image, $x, $y, $x + 14, $y + 14, $black);
                        if ($element['checked'] ?? false) {
                            imageline($image, $x + 2, $y + 2, $x + 12, $y + 12, $black);
                            imageline($image, $x + 12, $y + 2, $x + 2, $y + 12, $black);
                        }
                        imagestring($image, 3, $x + 22, $y, $element['text'], $black);
                    } else {
                        imagestring($image, 3, $element['x'], $element['y'], $element['text'], $black);
                    }
                }
            }

            if ($this->noiseIntensity > 0.0) {
                $noiseCount = (int) round($this->width * $this->height * $this->noiseIntensity * 0.08);
                for ($i = 0; $i < $noiseCount; $i++) {
                    $nx = mt_rand(0, $this->width - 1);
                    $ny = mt_rand(0, $this->height - 1);
                    $shade = mt_rand(120, 220);
                    $speck = imagecolorallocate($image, $shade, $shade, $shade);
                    if (is_int($speck)) {
                        imagesetpixel($image, $nx, $ny, $speck);
                    }
                }
            }

            if (abs($this->skewDegrees) >= 0.05 && is_int($white)) {
                $rotated = imagerotate($image, -$this->skewDegrees, $white);
                if ($rotated instanceof \GdImage) {
                    unset($image);
                    $image = $rotated;
                }
            }

            ob_start();
            $ok = imagepng($image, null, 6);
            $bytes = ob_get_clean();
        } finally {
            unset($image);
        }

        if (! $ok || ! is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('Failed to encode synthetic OcrTestDocument as PNG.');
        }

        return $bytes;
    }

    public function toPdfBytes(): string
    {
        $pngPath = $this->toPath('png');
        $textLines = array_map(static fn (array $el): string => $el['text'], $this->elements);
        $mockResult = OcrResult::mock(text: implode("\n", $textLines));

        return (new PurePhpSearchablePdfBuilder)->build([$pngPath], $mockResult, 150);
    }

    public function toPath(string $format = 'png', ?string $filename = null): string
    {
        $ext = strtolower($format) === 'pdf' ? 'pdf' : 'png';
        $dir = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'anagnosis-test-docs';
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Unable to create temporary directory for OcrTestDocument.');
        }

        $safeName = $filename !== null && trim($filename) !== ''
            ? basename($filename)
            : 'doc-'.bin2hex(random_bytes(8)).".{$ext}";
        $path = $dir.DIRECTORY_SEPARATOR.$safeName;
        $bytes = $ext === 'pdf' ? $this->toPdfBytes() : $this->toPngBytes();

        if (@file_put_contents($path, $bytes, LOCK_EX) === false) {
            throw new \RuntimeException("Unable to write synthetic OcrTestDocument to {$path}.");
        }

        $this->tempFiles[] = $path;

        return $path;
    }

    public function toUploadedFile(string $filename = 'test-document.png', string $format = 'png'): UploadedFile
    {
        $ext = strtolower($format) === 'pdf' ? 'pdf' : 'png';
        $mime = $ext === 'pdf' ? 'application/pdf' : 'image/png';
        $path = $this->toPath($ext, $filename);

        return new UploadedFile($path, $filename, $mime, null, true);
    }

    public function cleanup(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
    }
}
