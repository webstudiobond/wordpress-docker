<?php

declare(strict_types=1);

if (!class_exists('ImagickPixel')) {
    class ImagickPixel
    {
        public function __construct(?string $color = null)
        {
        }
    }
}

if (!class_exists('Imagick')) {
    class Imagick
    {
        public const int FILTER_LANCZOS = 22;

        /**
         * @return list<string>
         */
        public static function queryFormats(?string $pattern = '*'): array
        {
            return ['JPEG', 'PNG', 'GIF', 'WEBP', 'AVIF', 'HEIC'];
        }

        public function newImage(
            int $cols,
            int $rows,
            ImagickPixel|string $background,
            string $format = ''
        ): bool {
            return true;
        }

        public function resizeImage(
            int $columns,
            int $rows,
            int $filter,
            float $blur,
            bool $bestfit = false,
            bool $legacy = false
        ): bool {
            return true;
        }

        public function setImageFormat(string $format): bool
        {
            return true;
        }

        public function getImageBlob(): string
        {
            return 'stub-blob';
        }

        public function clear(): bool
        {
            return true;
        }
    }
}
