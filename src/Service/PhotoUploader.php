<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\File\UploadedFile;

class PhotoUploader
{
    public function __construct(
        private string $targetDirectory,
    ) {}

    public function upload(UploadedFile $file): string
    {
        $filename = bin2hex(random_bytes(16)).'.'.$file->guessExtension();

        $file->move($this->targetDirectory, $filename);

        return $filename;
    }

    public function delete(?string $filename): void
    {
        if (!$filename || basename($filename) !== $filename) {
            return;
        }
        $path = $this->targetDirectory.'/'.$filename;
        if (is_file($path)) {
            unlink($path);
        }
    }
}
