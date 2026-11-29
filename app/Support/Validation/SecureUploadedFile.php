<?php

namespace App\Support\Validation;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use ZipArchive;

final class SecureUploadedFile implements ValidationRule
{
    private const RASTER_IMAGE = 'raster_image';

    private const RESUME_DOCUMENT = 'resume_document';

    private const PDF_OR_RASTER_IMAGE = 'pdf_or_raster_image';

    private function __construct(private readonly string $type) {}

    public static function rasterImage(): self
    {
        return new self(self::RASTER_IMAGE);
    }

    public static function resumeDocument(): self
    {
        return new self(self::RESUME_DOCUMENT);
    }

    public static function pdfOrRasterImage(): self
    {
        return new self(self::PDF_OR_RASTER_IMAGE);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail(__('uploads.invalid_content'));

            return;
        }

        $extension = strtolower($value->getClientOriginalExtension());
        $path = $value->getRealPath();
        if ($path === false) {
            $fail(__('uploads.invalid_content'));

            return;
        }

        $valid = match ($this->type) {
            self::RASTER_IMAGE => $this->isRasterImage($path, $extension),
            self::RESUME_DOCUMENT => $this->isResumeDocument($path, $extension),
            self::PDF_OR_RASTER_IMAGE => $extension === 'pdf'
                ? $this->hasPdfSignature($path)
                : $this->isRasterImage($path, $extension),
            default => false,
        };

        if (! $valid) {
            $fail(__('uploads.invalid_content'));
        }
    }

    private function isRasterImage(string $path, string $extension): bool
    {
        $expectedMime = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
        if ($expectedMime === null) {
            return false;
        }

        $image = @getimagesize($path);

        return is_array($image) && ($image['mime'] ?? null) === $expectedMime;
    }

    private function isResumeDocument(string $path, string $extension): bool
    {
        return match ($extension) {
            'pdf' => $this->hasPdfSignature($path),
            'doc' => $this->hasLegacyWordSignature($path),
            'docx' => $this->isWordOpenXmlDocument($path),
            default => false,
        };
    }

    private function hasPdfSignature(string $path): bool
    {
        return str_starts_with($this->header($path, 5), '%PDF-');
    }

    private function hasLegacyWordSignature(string $path): bool
    {
        return $this->header($path, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    }

    private function isWordOpenXmlDocument(string $path): bool
    {
        if (! class_exists(ZipArchive::class) || ! str_starts_with($this->header($path, 4), "PK\x03\x04")) {
            return false;
        }

        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            return false;
        }

        try {
            return $archive->locateName('[Content_Types].xml') !== false
                && $archive->locateName('word/document.xml') !== false;
        } finally {
            $archive->close();
        }
    }

    private function header(string $path, int $length): string
    {
        $contents = @file_get_contents($path, false, null, 0, $length);

        return is_string($contents) ? $contents : '';
    }
}
