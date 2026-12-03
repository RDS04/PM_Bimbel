<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

class LandingMedia extends Model
{
    protected $table = 'landing_media';

    protected $fillable = [
        'category',
        'filename',
        'mime_type',
        'size_bytes',
        'data',
    ];

    /**
     * Simpan file upload ke database dan kembalikan model LandingMedia.
     */
    public static function storeUploadedFile(UploadedFile $file, string $category, ?string $customFilename = null): self
    {
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');
        $filename = $customFilename ?: ($category . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext);
        $mimeType = $file->getMimeType() ?: "image/{$ext}";
        $rawContent = file_get_contents($file->getRealPath());

        return self::create([
            'category' => $category,
            'filename' => $filename,
            'mime_type' => $mimeType,
            'size_bytes' => $rawContent !== false ? strlen($rawContent) : 0,
            'data' => $rawContent !== false ? base64_encode($rawContent) : '',
        ]);
    }

    /**
     * Simpan raw binary (misal gambar embedded dari Excel) ke database.
     */
    public static function storeRawBinary(string $rawContent, string $category, string $filename, string $mimeType): self
    {
        return self::create([
            'category' => $category,
            'filename' => $filename,
            'mime_type' => $mimeType,
            'size_bytes' => strlen($rawContent),
            'data' => base64_encode($rawContent),
        ]);
    }

    /**
     * Hapus media berdasarkan path 'landing-media/{id}.{ext}' atau path file lokal lama.
     */
    public static function deleteByPath(?string $path): void
    {
        if (empty($path)) {
            return;
        }

        if (preg_match('/landing-media\/(\d+)/', $path, $matches)) {
            self::where('id', (int) $matches[1])->delete();
            return;
        }

        $localPath = public_path($path);
        if (file_exists($localPath) && is_file($localPath)) {
            @unlink($localPath);
        }
    }

    /**
     * Path relatif yang kompatibel dengan asset($path) dan pathinfo($path, PATHINFO_EXTENSION).
     */
    public function getRelativePath(): string
    {
        $ext = strtolower(pathinfo($this->filename, PATHINFO_EXTENSION));
        if (!$ext) {
            $ext = match ($this->mime_type) {
                'application/pdf' => 'pdf',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                default => 'jpg',
            };
        }

        return 'landing-media/' . $this->id . '.' . $ext;
    }

    /**
     * Dapatkan URL publik untuk menampilkan gambar dari database.
     */
    public function getPublicUrl(): string
    {
        $version = $this->updated_at ? $this->updated_at->timestamp : time();
        return asset($this->getRelativePath()) . '?v=' . $version;
    }
}
