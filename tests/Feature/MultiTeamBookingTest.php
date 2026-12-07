<?php

use App\Models\Katalog;
use App\Models\KategoriLayanan;
use App\Models\Paket;
use App\Models\Reservasi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

function setupMultiTeamBookingContext(): array
{
    $owner = User::create([
        'name' => 'Owner Tim',
        'email' => 'owner.tim.' . uniqid() . '@example.com',
        'password' => Hash::make('password123'),
        'role' => 'owner',
        'status' => 'active',
    ]);

    $pelanggan = User::create([
        'name' => 'Pelanggan Tim',
        'email' => 'pelanggan.tim.' . uniqid() . '@example.com',
        'password' => Hash::make('password123'),
        'role' => 'pelanggan',
        'status' => 'active',
    ]);

    $kategori = KategoriLayanan::firstOrCreate(
        ['nama' => 'Prewedding'],
        ['slug' => 'prewedding', 'icon' => 'ph-camera', 'status' => 'aktif']
    );

    $layanan = Katalog::create([
        'nama' => 'Prewedding Session ' . uniqid(),
        'kategori_layanan_id' => $kategori->id,
        'kategori' => $kategori->nama,
        'deskripsi' => 'Sesi prewedding profesional.',
        'harga_mulai' => 1500000,
        'status' => 'aktif',
    ]);

    $paket = Paket::create([
        'layanan_id' => $layanan->id,
        'nama_paket' => 'Paket 2 Jam',
        'harga' => 1500000,
        'durasi' => '2 Jam',
        'jumlah_fotografer' => 2,
        'jumlah_foto' => 80,
        'fasilitas' => '80 Foto Edit',
        'status' => 'aktif',
    ]);

    $futureDate = Carbon::now()->addDays(10)->format('Y-m-d');

    return compact('owner', 'pelanggan', 'layanan', 'paket', 'futureDate');
}

test('3 booking paralel di tanggal dan jam overlap otomatis terbagi ke Tim 1, Tim 2, dan Tim 3 dengan jenis lokasi Indoor/Outdoor', function () {
    $ctx = setupMultiTeamBookingContext();
    extract($ctx);

    // Booking 1: 10:00 Indoor -> Tim 1
    $this->actingAs($pelanggan)->post('/reservasi', [
        'layanan_id' => $layanan->id,
        'paket_id' => $paket->id,
        'tanggal' => $futureDate,
        'waktu' => '10:00',
        'jenis_lokasi' => 'Indoor',
        'lokasi' => 'Studio RanggaMotret',
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    // Booking 2: 10:00 Outdoor -> Tim 2
    $this->actingAs($pelanggan)->post('/reservasi', [
        'layanan_id' => $layanan->id,
        'paket_id' => $paket->id,
        'tanggal' => $futureDate,
        'waktu' => '10:00',
        'jenis_lokasi' => 'Outdoor',
        'lokasi' => 'Hutan Kota GBK',
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    // Booking 3: 11:00 (overlap 10:00-12:00) Outdoor -> Tim 3
    $this->actingAs($pelanggan)->post('/reservasi', [
        'layanan_id' => $layanan->id,
        'paket_id' => $paket->id,
        'tanggal' => $futureDate,
        'waktu' => '11:00',
        'jenis_lokasi' => 'Outdoor',
        'lokasi' => 'Pantai Ancol',
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    $bookings = Reservasi::where('tanggal', $futureDate)->orderBy('id')->get();
    expect($bookings)->toHaveCount(3);
    expect($bookings[0]->tim)->toBe('Tim 1');
    expect($bookings[0]->jenis_lokasi)->toBe('Indoor');
    expect($bookings[1]->tim)->toBe('Tim 2');
    expect($bookings[1]->jenis_lokasi)->toBe('Outdoor');
    expect($bookings[2]->tim)->toBe('Tim 3');
    expect($bookings[2]->jenis_lokasi)->toBe('Outdoor');

    // Cek endpoint check-jadwal saat semua 3 tim penuh di 11:00, sementara 10:00 masih 2/3 terisi
    $this->actingAs($pelanggan)->getJson("/reservasi/check-jadwal?tanggal={$futureDate}")
        ->assertStatus(200)
        ->assertJsonPath('max_teams', 3)
        ->assertJsonPath('slot_availability.10:00', 1)
        ->assertJsonPath('slot_availability.11:00', 0)
        ->assertJsonFragment(['11:00']);

    // Booking ke-4 di jam 11:00 ditolak karena seluruh 3 tim penuh
    $this->actingAs($pelanggan)->post('/reservasi', [
        'layanan_id' => $layanan->id,
        'paket_id' => $paket->id,
        'tanggal' => $futureDate,
        'waktu' => '11:00',
        'jenis_lokasi' => 'Indoor',
        'lokasi' => 'Studio RanggaMotret',
    ])->assertSessionHasErrors('waktu');
});

test('pembatalan salah satu tim membuka kembali slot tim tersebut dan reschedule admin mematuhi kapasitas 3 tim', function () {
    $ctx = setupMultiTeamBookingContext();
    extract($ctx);

    // Isi 3 tim pada 09:00
    foreach (['Indoor', 'Outdoor', 'Outdoor'] as $idx => $jenis) {
        $this->actingAs($pelanggan)->post('/reservasi', [
            'layanan_id' => $layanan->id,
            'paket_id' => $paket->id,
            'tanggal' => $futureDate,
            'waktu' => '09:00',
            'jenis_lokasi' => $jenis,
            'lokasi' => 'Lokasi ' . ($idx + 1),
        ])->assertSessionHasNoErrors();
    }

    $tim2Booking = Reservasi::where('tanggal', $futureDate)->where('tim', 'Tim 2')->firstOrFail();

    // Batalkan Tim 2
    $this->actingAs($owner)->post("/admin/bookings/{$tim2Booking->id}/status", [
        'status' => 'Dibatalkan',
    ])->assertSessionHas('success');

    // Booking baru pada jam 09:00 kembali berhasil dan otomatis menempati Tim 2
    $this->actingAs($pelanggan)->post('/reservasi', [
        'layanan_id' => $layanan->id,
        'paket_id' => $paket->id,
        'tanggal' => $futureDate,
        'waktu' => '09:00',
        'jenis_lokasi' => 'Indoor',
        'lokasi' => 'Studio RanggaMotret',
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    $reassigned = Reservasi::where('tanggal', $futureDate)
        ->where('status', 'Menunggu Konfirmasi')
        ->latest('id')
        ->first();
    expect($reassigned->tim)->toBe('Tim 2');

    // Buat 1 booking di jam 15:00 (Tim 1) lalu coba reschedule ke 09:00 saat 3 tim penuh -> ditolak
    $this->actingAs($pelanggan)->post('/reservasi', [
        'layanan_id' => $layanan->id,
        'paket_id' => $paket->id,
        'tanggal' => $futureDate,
        'waktu' => '15:00',
        'jenis_lokasi' => 'Outdoor',
        'lokasi' => 'Taman Kota',
    ])->assertSessionHasNoErrors();

    $afternoonBooking = Reservasi::where('tanggal', $futureDate)->where('waktu', '15:00')->firstOrFail();

    $this->actingAs($owner)->put(route('jadwal.update', $afternoonBooking->id), [
        'tanggal' => $futureDate,
        'waktu' => '09:00',
    ])->assertSessionHas('error');

    // Reschedule ke tanggal lain dengan pemindahan manual ke Tim 3 berhasil
    $otherDate = Carbon::now()->addDays(12)->format('Y-m-d');
    $this->actingAs($owner)->put(route('jadwal.update', $afternoonBooking->id), [
        'tanggal' => $otherDate,
        'waktu' => '13:00',
        'tim' => 'Tim 3',
        'jenis_lokasi' => 'Indoor',
    ])->assertSessionHas('success');

    $afternoonBooking->refresh();
    expect($afternoonBooking->tanggal)->toBe($otherDate);
    expect($afternoonBooking->tim)->toBe('Tim 3');
    expect($afternoonBooking->jenis_lokasi)->toBe('Indoor');
});
