<?php

namespace App\Http\Controllers;

use App\Models\DeviceLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class DeviceLogController extends Controller
{
    /**
     * Store a new visitor device log into database (Public Endpoint).
     */
    public function store(Request $request)
    {
        try {
            $rawIp = $request->header('CF-Connecting-IP')
                ?? $request->header('X-Forwarded-For')
                ?? $request->header('X-Real-IP')
                ?? $request->ip();

            if (str_contains($rawIp, ',')) {
                $rawIp = trim(explode(',', $rawIp)[0]);
            }

            $ip = $request->input('ip') ?: $rawIp;
            $city = $request->input('city');
            $region = $request->input('region');
            $country = $request->input('country', 'Indonesia');
            $org = $request->input('org');
            $lat = $request->input('lat');
            $lng = $request->input('lng');
            $mapsUrl = $request->input('mapsUrl');

            // Automatic Server-Side Geolocation jika frontend di hosting belum selesai mengambil IP
            // Menggunakan HTTP timeout singkat (2 detik) agar tidak memblokir worker PHP jika API lambat
            if (empty($city) && $rawIp && $rawIp !== '127.0.0.1' && $rawIp !== '::1' && filter_var($rawIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                try {
                    $response = Http::timeout(2)->get("https://ipwhois.app/json/{$rawIp}");
                    if ($response->successful()) {
                        $ipData = $response->json();
                        if (is_array($ipData) && !empty($ipData['latitude'])) {
                            $city = $ipData['city'] ?? $city;
                            $region = $ipData['region'] ?? $region;
                            $country = $ipData['country'] ?? $country;
                            $org = $ipData['org'] ?? $org;
                            $lat = $ipData['latitude'] ?? $lat;
                            $lng = $ipData['longitude'] ?? $lng;
                            if ($lat && $lng) {
                                $mapsUrl = "https://www.google.com/maps?q={$lat},{$lng}";
                            }
                        }
                    }
                } catch (\Throwable $e) {}
            }

            $logCodeInput = $request->input('logCode') ?: $request->input('id');
            $userAgent = $request->input('userAgent') ?? $request->header('User-Agent');
            $brandModel = $request->input('brandModel', 'Perangkat HP / Komputer');

            // Cari log perangkat yang sudah ada agar tidak ter-looping/duplicate untuk HP yang sama
            $existingLog = null;

            if ($logCodeInput) {
                $existingLog = DeviceLog::where('log_code', $logCodeInput)->first();
            }

            if (!$existingLog && $ip && $userAgent) {
                $existingLog = DeviceLog::where('ip', $ip)
                    ->where('user_agent', $userAgent)
                    ->first();
            }

            if (!$existingLog && $ip && $brandModel && $brandModel !== 'Perangkat HP / Komputer') {
                $existingLog = DeviceLog::where('ip', $ip)
                    ->where('brand_model', $brandModel)
                    ->first();
            }

            if ($existingLog) {
                // Update data lokasi & perangkat yang sama
                $existingLog->update([
                    'device_type' => $request->input('deviceType', $existingLog->device_type),
                    'brand_model' => ($brandModel && $brandModel !== 'Perangkat HP / Komputer') ? $brandModel : $existingLog->brand_model,
                    'browser' => $request->input('browser', $existingLog->browser),
                    'platform' => $request->input('platform', $existingLog->platform),
                    'user_agent' => $userAgent ?: $existingLog->user_agent,
                    'screen' => $request->input('screen', $existingLog->screen),
                    'viewport' => $request->input('viewport', $existingLog->viewport),
                    'dpr' => $request->input('dpr', $existingLog->dpr),
                    'language' => $request->input('language', $existingLog->language),
                    'online_status' => $request->input('onlineStatus', 'Online'),
                    'page' => $request->input('page', $existingLog->page),
                    'ip' => $ip ?: $existingLog->ip,
                    'city' => $city ?: $existingLog->city,
                    'region' => $region ?: $existingLog->region,
                    'country' => $country ?: $existingLog->country,
                    'org' => $org ?: $existingLog->org,
                    'lat' => $lat ?: $existingLog->lat,
                    'lng' => $lng ?: $existingLog->lng,
                    'maps_url' => $mapsUrl ?: $existingLog->maps_url,
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Lokasi dan diagnosa perangkat berhasil diperbarui.',
                    'data' => $existingLog
                ]);
            }

            $logCode = $logCodeInput ?: ('DEV-' . time() . '-' . rand(100, 999));

            $log = DeviceLog::create([
                'log_code' => $logCode,
                'device_type' => $request->input('deviceType', 'Mobile (HP)'),
                'brand_model' => $brandModel,
                'browser' => $request->input('browser', 'Web Browser'),
                'platform' => $request->input('platform', 'N/A'),
                'user_agent' => $userAgent,
                'screen' => $request->input('screen', 'N/A'),
                'viewport' => $request->input('viewport', 'N/A'),
                'dpr' => $request->input('dpr', 1),
                'language' => $request->input('language', 'id-ID'),
                'online_status' => $request->input('onlineStatus', 'Online'),
                'page' => $request->input('page', 'Landing Page (/informasi)'),
                'ip' => $ip,
                'city' => $city,
                'region' => $region,
                'country' => $country,
                'org' => $org,
                'lat' => $lat,
                'lng' => $lng,
                'maps_url' => $mapsUrl,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Log perangkat baru berhasil disimpan ke database.',
                'data' => $log
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan log: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get JSON list of device logs for Master Dashboard.
     */
    public function getLogs()
    {
        $logs = DeviceLog::latest()->take(100)->get();
        return response()->json($logs);
    }

    /**
     * Delete a single device log.
     */
    public function destroy($id)
    {
        $log = DeviceLog::find($id);
        if ($log) {
            $log->delete();
            return response()->json(['success' => true]);
        }
        return response()->json(['success' => false], 404);
    }

    /**
     * Clear all device logs.
     */
    public function clearAll()
    {
        DeviceLog::truncate();
        return response()->json(['success' => true]);
    }
}
