<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Location extends Model
{
    use HasFactory;

    public const OPERATIONAL_TIMEZONE = 'Asia/Jakarta';

    private const WEEKDAY_MAP = [
        'senin' => 1,
        'selasa' => 2,
        'rabu' => 3,
        'kamis' => 4,
        'jumat' => 5,
        'sabtu' => 6,
        'minggu' => 7,
        'ahad' => 7,
    ];

    protected $fillable = [
        'id_tempat',
        'nama_lokasi',
        'slug',
        'alamat_kawasan',
        'latitude',
        'longitude',
        'biaya',
        'deskripsi',
        'jam_operasional',
        'foto',
        'status',
        'kondisi_cuaca',
        'kecepatan_angin_knot',
        'arah_angin',
        'tinggi_gelombang_meter',
        'tingkat_risiko',
        'skor_fasilitas_c3',
        'skor_keamanan_c4',
    ];

    protected $appends = [
        'is_open',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'tinggi_gelombang_meter' => 'float',
        'kecepatan_angin_knot' => 'integer',
        'skor_fasilitas_c3' => 'integer',
        'skor_keamanan_c4' => 'integer',
    ];

    /**
     * Dynamically compute operational status ("Buka" / "Tutup") from operating hours.
     */
    public function getStatusAttribute(?string $value): string
    {
        if ($this->hasManualClosureOverride($value)) {
            return trim((string) $value);
        }

        return $this->isOpenNow() ? 'Buka' : 'Tutup';
    }

    /**
     * Boolean accessor indicating whether the location is currently open.
     */
    public function getIsOpenAttribute(): bool
    {
        return $this->isOpenNow();
    }

    /**
     * Determine whether the location is open at the given moment (defaults to Kota Bengkulu WIB time).
     */
    public function isOpenNow(?CarbonInterface $now = null): bool
    {
        $rawStatus = $this->attributes['status'] ?? null;
        if ($this->hasManualClosureOverride($rawStatus)) {
            return false;
        }

        $nowWib = $now
            ? Carbon::instance($now)->setTimezone(self::OPERATIONAL_TIMEZONE)
            : Carbon::now(self::OPERATIONAL_TIMEZONE);

        $rawHours = trim((string) $this->jam_operasional);
        if ($rawHours === '') {
            return strcasecmp(trim((string) ($rawStatus ?? 'Buka')), 'Tutup') !== 0;
        }

        if (preg_match('/24\s*jam/i', $rawHours)) {
            return true;
        }

        $closedDays = $this->extractClosedWeekdays($rawHours);
        $cleanSchedule = trim((string) preg_replace('/\([^)]*(?:tutup|libur)[^)]*\)/i', '', $rawHours));
        $segments = preg_split('/[|;]+/', $cleanSchedule) ?: [$cleanSchedule];

        $hasParsedWindow = false;
        $currentMinutes = ($nowWib->hour * 60) + $nowWib->minute;

        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            if (!preg_match_all(
                '/(\d{1,2})[.:](\d{2})\s*(?:-|–|—|\?|s\/d|s\.d\.?|sd|sampai|hingga)\s*(\d{1,2})[.:](\d{2})/iu',
                $segment,
                $timeMatches,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE
            )) {
                continue;
            }

            $firstOffset = $timeMatches[0][0][1];
            $dayPrefix = substr($segment, 0, $firstOffset);

            $segmentDays = stripos($dayPrefix, 'setiap hari') !== false
                ? range(1, 7)
                : $this->parseIndonesianWeekdays($dayPrefix);

            if (empty($segmentDays)) {
                $segmentDays = range(1, 7);
            }

            $allowedDays = array_values(array_diff($segmentDays, $closedDays));
            if (empty($allowedDays)) {
                $hasParsedWindow = true;
                continue;
            }

            foreach ($timeMatches as $match) {
                $openHour = (int) $match[1][0];
                $openMinute = (int) $match[2][0];
                $closeHour = (int) $match[3][0];
                $closeMinute = (int) $match[4][0];

                if ($openHour > 23 || $openMinute > 59 || $closeHour > 24 || $closeMinute > 59) {
                    continue;
                }

                $hasParsedWindow = true;
                $openTotal = ($openHour * 60) + $openMinute;
                $closeTotal = ($closeHour * 60) + $closeMinute;

                if ($openTotal === 0 && $closeTotal === 0) {
                    return true;
                }

                // Treat 00:00 closing after an opening hour (e.g. 10.00 - 00.00) as end-of-day midnight.
                $crossesMidnight = false;
                if ($closeTotal === 0 && $openTotal > 0) {
                    $closeTotal = 24 * 60;
                } elseif ($closeTotal < $openTotal) {
                    $crossesMidnight = true;
                }

                if ($this->isWithinTimeWindow($nowWib, $currentMinutes, $allowedDays, $openTotal, $closeTotal, $crossesMidnight)) {
                    return true;
                }
            }
        }

        if ($hasParsedWindow) {
            return false;
        }

        if (preg_match('/\b(?:tutup|libur)\b/i', $rawHours)) {
            return false;
        }

        return strcasecmp(trim((string) ($rawStatus ?? 'Buka')), 'Tutup') !== 0;
    }

    /**
     * Check whether the raw database status holds an explicit non-standard override (e.g. Tutup Sementara / Renovasi).
     */
    private function hasManualClosureOverride(?string $rawStatus): bool
    {
        $normalized = strtolower(trim((string) $rawStatus));
        if ($normalized === '' || $normalized === 'buka' || $normalized === 'tutup') {
            return false;
        }

        return str_contains($normalized, 'tutup')
            || str_contains($normalized, 'nonaktif')
            || str_contains($normalized, 'libur')
            || str_contains($normalized, 'renovasi');
    }

    /**
     * Extract closed weekday ISO numbers (1=Mon .. 7=Sun) from notes like "(Senin Tutup)".
     *
     * @return array<int, int>
     */
    private function extractClosedWeekdays(string $schedule): array
    {
        $closed = [];
        if (preg_match_all('/\(([^)]*(?:tutup|libur)[^)]*)\)/i', $schedule, $matches)) {
            foreach ($matches[1] as $note) {
                $closed = array_merge($closed, $this->parseIndonesianWeekdays($note));
            }
        }

        return array_values(array_unique($closed));
    }

    /**
     * Parse Indonesian weekday names and ranges (e.g. "Senin - Kamis", "Jumat - Minggu") into ISO numbers 1..7.
     *
     * @return array<int, int>
     */
    private function parseIndonesianWeekdays(string $text): array
    {
        $normalized = strtolower(str_replace("jum'at", 'jumat', $text));
        $days = [];

        if (preg_match_all(
            '/\b(senin|selasa|rabu|kamis|jumat|sabtu|minggu|ahad)\s*(?:-|–|—|\?|s\/d|s\.d\.?|sd|sampai|hingga)\s*(senin|selasa|rabu|kamis|jumat|sabtu|minggu|ahad)\b/iu',
            $normalized,
            $rangeMatches,
            PREG_SET_ORDER
        )) {
            foreach ($rangeMatches as $m) {
                $start = self::WEEKDAY_MAP[strtolower($m[1])] ?? null;
                $end = self::WEEKDAY_MAP[strtolower($m[2])] ?? null;
                if ($start === null || $end === null) {
                    continue;
                }

                if ($start <= $end) {
                    $days = array_merge($days, range($start, $end));
                } else {
                    $days = array_merge($days, range($start, 7), range(1, $end));
                }
            }
        }

        if (preg_match_all('/\b(senin|selasa|rabu|kamis|jumat|sabtu|minggu|ahad)\b/iu', $normalized, $singleMatches)) {
            foreach ($singleMatches[1] as $dayName) {
                $iso = self::WEEKDAY_MAP[strtolower($dayName)] ?? null;
                if ($iso !== null) {
                    $days[] = $iso;
                }
            }
        }

        return array_values(array_unique($days));
    }

    /**
     * Evaluate whether the given WIB moment falls within the segment's open window.
     *
     * @param array<int, int> $allowedDays
     */
    private function isWithinTimeWindow(
        CarbonInterface $nowWib,
        int $currentMinutes,
        array $allowedDays,
        int $openMinutes,
        int $closeMinutes,
        bool $crossesMidnight
    ): bool {
        $todayIso = $nowWib->dayOfWeekIso;

        if (!$crossesMidnight) {
            return in_array($todayIso, $allowedDays, true)
                && $currentMinutes >= $openMinutes
                && $currentMinutes < $closeMinutes;
        }

        if (in_array($todayIso, $allowedDays, true) && $currentMinutes >= $openMinutes) {
            return true;
        }

        $yesterdayIso = $nowWib->copy()->subDay()->dayOfWeekIso;
        return in_array($yesterdayIso, $allowedDays, true) && $currentMinutes < $closeMinutes;
    }

    /**
     * Helper to get approximate numeric fee for calculations or sorting.
     */
    public function getBiayaNumericAttribute(): float
    {
        if (preg_match('/(?:Rp|~Rp)?\s*([0-9]+(?:\.[0-9]+)*)/i', $this->biaya ?? '', $matches)) {
            return (float) str_replace('.', '', $matches[1]);
        }
        return 0.0;
    }

    /**
     * Get the subjects associated with the location.
     */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'location_subject')
            ->withPivot(['skor_relevansi_c1', 'topik_kajian'])
            ->withTimestamps();
    }
}
