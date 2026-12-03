<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class Setting extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'value'];

    /**
     * In-request memory cache to avoid repeated DB/Cache lookups.
     */
    protected static array $memoryCache = [];

    /**
     * Ambil nilai setting berdasarkan key.
     */
    public static function get(string $key, $default = null)
    {
        if (array_key_exists($key, self::$memoryCache)) {
            return self::$memoryCache[$key] ?? $default;
        }

        try {
            $value = Cache::remember("app_setting:{$key}", 300, function () use ($key) {
                if (Schema::hasTable('settings')) {
                    $setting = static::where('key', $key)->first();
                    if ($setting) {
                        return $setting->value;
                    }
                }
                return null;
            });

            if ($value !== null) {
                self::$memoryCache[$key] = $value;
                return $value;
            }
        } catch (\Exception $e) {
            // Ignore DB/Cache exception, fallback to json
        }

        // Fallback to JSON storage file if DB fail
        $filePath = storage_path('app/settings.json');
        if (file_exists($filePath)) {
            $json = json_decode(file_get_contents($filePath), true);
            if (isset($json[$key])) {
                self::$memoryCache[$key] = $json[$key];
                return $json[$key];
            }
        }

        return $default;
    }

    /**
     * Simpan nilai setting berdasarkan key.
     */
    public static function set(string $key, $value): void
    {
        $stringValue = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        self::$memoryCache[$key] = $stringValue;

        try {
            if (Schema::hasTable('settings')) {
                static::updateOrCreate(
                    ['key' => $key],
                    ['value' => $stringValue]
                );
            }
            Cache::put("app_setting:{$key}", $stringValue, 300);
        } catch (\Exception $e) {
            // Ignore DB exception
        }

        // Always save to JSON file as fallback/sync
        $filePath = storage_path('app/settings.json');
        $data = [];
        if (file_exists($filePath)) {
            $data = json_decode(file_get_contents($filePath), true) ?: [];
        }
        $data[$key] = $stringValue;
        @file_put_contents($filePath, json_encode($data, JSON_PRETTY_PRINT));
    }
}
