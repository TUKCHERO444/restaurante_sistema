<?php

namespace App\Services\Cloudinary;

use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use Cloudinary\Configuration\Configuration;
use Illuminate\Http\UploadedFile;

class CloudinaryImageService
{
    private Cloudinary $cloudinary;

    private UploadApi $uploadApi;

    public function __construct()
    {
        $config = new Configuration($_ENV['CLOUDINARY_URL'] ?? '');

        $this->cloudinary = new Cloudinary($config);
        $this->uploadApi = new UploadApi($config);
    }

    public function subir(UploadedFile $file, string $carpeta): string
    {
        $response = $this->uploadApi->upload($file, [
            'folder' => $carpeta,
            'resource_type' => 'image',
        ]);

        return $response['secure_url'];
    }

    public function eliminar(string $imagen): void
    {
        $publicId = $this->publicIdFromUrl($imagen);

        if ($publicId === null) {
            return;
        }

        $this->uploadApi->destroy($publicId, ['resource_type' => 'image']);
    }

    private function publicIdFromUrl(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if ($path === null) {
            return null;
        }

        $segments = collect(explode('/', trim($path, '/')))
            ->reject(fn (string $segment) => $segment === '' || in_array($segment, ['image', 'upload'], true))
            ->values()
            ->toArray();

        if (isset($segments[0]) && preg_match('/^v\d+$/', (string) $segments[0])) {
            array_shift($segments);
        }

        $filename = array_pop($segments);

        if (! $filename) {
            return null;
        }

        $publicId = implode('/', $segments).'/'.pathinfo((string) $filename, PATHINFO_FILENAME);

        return $publicId === '' ? null : $publicId;
    }
}
