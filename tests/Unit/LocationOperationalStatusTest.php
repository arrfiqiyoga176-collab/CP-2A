<?php

namespace Tests\Unit;

use App\Models\Location;
use Carbon\Carbon;
use Tests\TestCase;

class LocationOperationalStatusTest extends TestCase
{
    public function test_standard_daytime_hours(): void
    {
        $location = new Location([
            'jam_operasional' => '08.00 - 16.00',
            'status' => 'Buka',
        ]);

        $this->assertFalse($location->isOpenNow(Carbon::create(2026, 11, 29, 7, 59, 0, 'Asia/Jakarta')));
        $this->assertTrue($location->isOpenNow(Carbon::create(2026, 11, 29, 8, 0, 0, 'Asia/Jakarta')));
        $this->assertTrue($location->isOpenNow(Carbon::create(2026, 11, 29, 15, 59, 0, 'Asia/Jakarta')));
        $this->assertFalse($location->isOpenNow(Carbon::create(2026, 11, 29, 16, 0, 0, 'Asia/Jakarta')));
        $this->assertFalse($location->isOpenNow(Carbon::create(2026, 11, 29, 22, 37, 0, 'Asia/Jakarta')));
    }

    public function test_compact_dash_and_minutes_hours(): void
    {
        $taman = new Location(['jam_operasional' => '06.00-18.00']);
        $sman5 = new Location(['jam_operasional' => '07.15 - 15.45']);

        $this->assertTrue($taman->isOpenNow(Carbon::create(2026, 11, 29, 6, 0, 0, 'Asia/Jakarta')));
        $this->assertFalse($taman->isOpenNow(Carbon::create(2026, 11, 29, 18, 0, 0, 'Asia/Jakarta')));

        $this->assertFalse($sman5->isOpenNow(Carbon::create(2026, 11, 29, 7, 14, 0, 'Asia/Jakarta')));
        $this->assertTrue($sman5->isOpenNow(Carbon::create(2026, 11, 29, 7, 15, 0, 'Asia/Jakarta')));
        $this->assertTrue($sman5->isOpenNow(Carbon::create(2026, 11, 29, 15, 44, 0, 'Asia/Jakarta')));
        $this->assertFalse($sman5->isOpenNow(Carbon::create(2026, 11, 29, 15, 45, 0, 'Asia/Jakarta')));
    }

    public function test_midnight_closing_and_overnight_hours(): void
    {
        $nodeCoffee = new Location(['jam_operasional' => '10.00 - 00.00']);
        $bikaCoffee = new Location(['jam_operasional' => '12.00 - 01.00']);

        // 10.00 - 00.00: open through 23:59, closed at 00:00 and 00:30
        $this->assertFalse($nodeCoffee->isOpenNow(Carbon::create(2026, 11, 29, 9, 59, 0, 'Asia/Jakarta')));
        $this->assertTrue($nodeCoffee->isOpenNow(Carbon::create(2026, 11, 29, 22, 45, 0, 'Asia/Jakarta')));
        $this->assertTrue($nodeCoffee->isOpenNow(Carbon::create(2026, 11, 29, 23, 59, 0, 'Asia/Jakarta')));
        $this->assertFalse($nodeCoffee->isOpenNow(Carbon::create(2026, 11, 30, 0, 0, 0, 'Asia/Jakarta')));
        $this->assertFalse($nodeCoffee->isOpenNow(Carbon::create(2026, 11, 30, 0, 30, 0, 'Asia/Jakarta')));

        // 12.00 - 01.00: open across midnight until 00:59, closed at 01:00 and 11:59
        $this->assertFalse($bikaCoffee->isOpenNow(Carbon::create(2026, 11, 29, 11, 59, 0, 'Asia/Jakarta')));
        $this->assertTrue($bikaCoffee->isOpenNow(Carbon::create(2026, 11, 29, 22, 45, 0, 'Asia/Jakarta')));
        $this->assertTrue($bikaCoffee->isOpenNow(Carbon::create(2026, 11, 30, 0, 30, 0, 'Asia/Jakarta')));
        $this->assertFalse($bikaCoffee->isOpenNow(Carbon::create(2026, 11, 30, 1, 0, 0, 'Asia/Jakarta')));
    }

    public function test_twenty_four_hour_locations_always_open(): void
    {
        $pantai = new Location(['jam_operasional' => 'Buka 24 Jam']);
        $masjid = new Location(['jam_operasional' => 'Terbuka 24 Jam (Mengikuti waktu salat)']);

        $this->assertTrue($pantai->isOpenNow(Carbon::create(2026, 11, 29, 3, 15, 0, 'Asia/Jakarta')));
        $this->assertTrue($masjid->isOpenNow(Carbon::create(2026, 11, 29, 23, 59, 0, 'Asia/Jakarta')));
    }

    public function test_weekday_exclusions_and_multi_segment_schedules(): void
    {
        $bentengCsv = new Location(['jam_operasional' => '08.00 - 16.00 WIB (Senin Tutup)']);
        $perpusProv = new Location(['jam_operasional' => 'Senin - Kamis: 08.00 - 15.30 WIB | Jumat: 08.00 - 16.00 WIB']);
        $museumCsv = new Location(['jam_operasional' => 'Senin - Kamis: 08.00 - 15.30 WIB (Jumat - Minggu Tutup)']);

        // 2026-11-30 is Monday (Senin)
        $monday10am = Carbon::create(2026, 11, 30, 10, 0, 0, 'Asia/Jakarta');
        // 2026-12-01 is Tuesday (Selasa)
        $tuesday10am = Carbon::create(2026, 12, 1, 10, 0, 0, 'Asia/Jakarta');
        // 2026-12-04 is Friday (Jumat)
        $friday1545 = Carbon::create(2026, 12, 4, 15, 45, 0, 'Asia/Jakarta');
        // 2026-12-05 is Saturday (Sabtu)
        $saturday10am = Carbon::create(2026, 12, 5, 10, 0, 0, 'Asia/Jakarta');

        $this->assertFalse($bentengCsv->isOpenNow($monday10am));
        $this->assertTrue($bentengCsv->isOpenNow($tuesday10am));

        $this->assertTrue($perpusProv->isOpenNow($monday10am));
        $this->assertTrue($perpusProv->isOpenNow($friday1545));
        $this->assertFalse($perpusProv->isOpenNow($saturday10am));

        $this->assertTrue($museumCsv->isOpenNow($monday10am));
        $this->assertFalse($museumCsv->isOpenNow($friday1545));
    }

    public function test_status_accessor_respects_timezone_conversion_and_manual_override(): void
    {
        // Mock frozen time: 2026-11-29 22:37 WIB (which is 15:37 UTC)
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 22, 37, 0, 'Asia/Jakarta'));

        try {
            $benteng = new Location([
                'jam_operasional' => '08.00 - 16.00',
                'status' => 'Buka',
            ]);
            $bika = new Location([
                'jam_operasional' => '12.00 - 01.00',
                'status' => 'Buka',
            ]);
            $renovasi = new Location([
                'jam_operasional' => 'Buka 24 Jam',
                'status' => 'Tutup Sementara',
            ]);

            $this->assertSame('Tutup', $benteng->status);
            $this->assertFalse($benteng->is_open);

            $this->assertSame('Buka', $bika->status);
            $this->assertTrue($bika->is_open);

            $this->assertSame('Tutup Sementara', $renovasi->status);
            $this->assertFalse($renovasi->is_open);
        } finally {
            Carbon::setTestNow();
        }
    }
}
