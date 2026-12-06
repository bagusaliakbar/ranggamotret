<?php

use App\Models\Kursus;
use App\Models\Materi;
use App\Models\MateriProgress;
use App\Models\Modul;
use App\Models\Notifikasi;
use App\Models\Pembayaran;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizSoal;
use App\Models\Reservasi;
use App\Models\Sertifikat;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

function setupCourseForCertificateTest(): array
{
    $owner = User::create([
        'name' => 'Owner Sertifikat',
        'email' => 'owner.cert.' . uniqid() . '@example.com',
        'password' => Hash::make('password123'),
        'role' => 'owner',
        'status' => 'active',
    ]);

    $pelanggan = User::create([
        'name' => 'Siswa Sertifikat',
        'email' => 'siswa.cert.' . uniqid() . '@example.com',
        'password' => Hash::make('password123'),
        'role' => 'pelanggan',
        'status' => 'active',
    ]);

    $kursus = Kursus::create([
        'nama' => 'Kelas Komposisi Lanjut ' . uniqid(),
        'deskripsi' => 'Pelatihan fotografi dengan evaluasi akhir.',
        'harga' => 300000,
        'durasi' => 'Akses Seumur Hidup',
        'level' => 'Menengah',
        'instruktur_id' => $owner->id,
        'status' => 'aktif',
    ]);

    $modul = Modul::create([
        'kursus_id' => $kursus->id,
        'judul' => 'Modul 1: Dasar Komposisi',
        'urutan' => 1,
        'deskripsi' => 'Rule of thirds dan framing.',
    ]);

    $materi = Materi::create([
        'modul_id' => $modul->id,
        'judul' => 'Materi Framing',
        'tipe' => 'teks',
        'isi' => 'Penjelasan teknik framing dalam fotografi.',
        'urutan' => 1,
    ]);

    // Sengaja set passing_grade 60 untuk memastikan batas minimum tetap 75
    $quiz = Quiz::create([
        'modul_id' => $modul->id,
        'judul' => 'Kuis Evaluasi Komposisi',
        'durasi_menit' => 15,
        'passing_grade' => 60,
    ]);

    $soal1 = QuizSoal::create([
        'quiz_id' => $quiz->id,
        'pertanyaan' => 'Pertanyaan 1',
        'pilihan_a' => 'Benar 1',
        'pilihan_b' => 'Salah 1',
        'pilihan_c' => 'Salah 2',
        'pilihan_d' => 'Salah 3',
        'jawaban_benar' => 'A',
        'bobot_nilai' => 50,
    ]);

    $soal2 = QuizSoal::create([
        'quiz_id' => $quiz->id,
        'pertanyaan' => 'Pertanyaan 2',
        'pilihan_a' => 'Salah 1',
        'pilihan_b' => 'Benar 2',
        'pilihan_c' => 'Salah 2',
        'pilihan_d' => 'Salah 3',
        'jawaban_benar' => 'B',
        'bobot_nilai' => 50,
    ]);

    $reservasi = Reservasi::create([
        'tipe' => 'kursus',
        'nomor_reservasi' => Reservasi::generateNomorReservasi('kursus'),
        'user_id' => $pelanggan->id,
        'kursus_id' => $kursus->id,
        'tanggal' => now()->format('Y-m-d'),
        'lokasi' => 'Online Classroom LMS',
        'status' => 'Dibayar',
    ]);

    return compact('owner', 'pelanggan', 'kursus', 'modul', 'materi', 'quiz', 'soal1', 'soal2', 'reservasi');
}

test('sertifikat ditolak bila materi selesai tetapi kuis belum dikerjakan', function () {
    $data = setupCourseForCertificateTest();
    extract($data);

    $this->actingAs($pelanggan)->post("/student/materi/{$materi->id}/complete")
        ->assertSessionHas('success');

    $this->actingAs($pelanggan)->post("/student/courses/{$kursus->id}/issue-certificate")
        ->assertRedirect(route('student.learn', [$kursus->id, 'quiz_id' => $quiz->id]))
        ->assertSessionHas('error');

    expect(Sertifikat::where('user_id', $pelanggan->id)->where('kursus_id', $kursus->id)->exists())->toBeFalse();
    expect($reservasi->fresh()->status)->toBe('Dibayar');
});

test('nilai kuis dibawah 75 gagal lulus, sertifikat tidak terbit, dan siswa dapat mengulang hingga nilai minimal 75 untuk klaim sertifikat', function () {
    $data = setupCourseForCertificateTest();
    extract($data);

    $this->actingAs($pelanggan)->post("/student/materi/{$materi->id}/complete")
        ->assertSessionHas('success');

    // Percobaan 1: hanya 1 benar (nilai 50 < 75)
    $this->actingAs($pelanggan)->post("/student/quiz/{$quiz->id}/submit", [
        'answers' => [
            $soal1->id => 'A',
            $soal2->id => 'A',
        ],
    ])->assertSessionHas('quiz_result', function ($result) {
        return (int) $result['score'] === 50 && $result['passed'] === false && (int) $result['passing_grade'] === 75;
    });

    $firstAttempt = QuizAttempt::where('quiz_id', $quiz->id)->where('user_id', $pelanggan->id)->latest('id')->first();
    expect((int) $firstAttempt->nilai)->toBe(50);
    expect((bool) $firstAttempt->is_passed)->toBeFalse();

    // Klaim sertifikat ditolak karena nilai < 75
    $this->actingAs($pelanggan)->post("/student/courses/{$kursus->id}/issue-certificate")
        ->assertRedirect(route('student.learn', [$kursus->id, 'quiz_id' => $quiz->id]))
        ->assertSessionHas('error');

    expect(Sertifikat::where('user_id', $pelanggan->id)->where('kursus_id', $kursus->id)->exists())->toBeFalse();
    expect($reservasi->fresh()->status)->toBe('Dibayar');

    // Halaman belajar menampilkan instruksi ulangi kuis dan bukan tombol klaim sertifikat
    $this->actingAs($pelanggan)->get(route('student.learn', [$kursus->id, 'quiz_id' => $quiz->id]))
        ->assertStatus(200)
        ->assertSee('Ulangi Kuis')
        ->assertDontSee('Klaim Sertifikat');

    // Percobaan 2 (mengulang kuis): kedua soal benar (nilai 100 >= 75)
    $this->actingAs($pelanggan)->post("/student/quiz/{$quiz->id}/submit", [
        'answers' => [
            $soal1->id => 'A',
            $soal2->id => 'B',
        ],
    ])->assertSessionHas('quiz_result', function ($result) {
        return (int) $result['score'] === 100 && $result['passed'] === true && (int) $result['passing_grade'] === 75;
    });

    expect(QuizAttempt::where('quiz_id', $quiz->id)->where('user_id', $pelanggan->id)->count())->toBe(2);

    // Klaim sertifikat kini berhasil dan nilai akhir sesuai hasil kuis
    $this->actingAs($pelanggan)->post("/student/courses/{$kursus->id}/issue-certificate")
        ->assertSessionHas('success');

    $sertifikat = Sertifikat::where('user_id', $pelanggan->id)->where('kursus_id', $kursus->id)->first();
    expect($sertifikat)->not->toBeNull();
    expect((float) $sertifikat->nilai_akhir)->toBe(100.0);
    expect($reservasi->fresh()->status)->toBe('Selesai');
});

test('pelanggan biasa ditolak saat mencoba reset jawaban kuis peserta', function () {
    $data = setupCourseForCertificateTest();
    extract($data);

    $pembayaran = Pembayaran::create([
        'nomor_transaksi' => 'TRX-RST-' . uniqid(),
        'user_id' => $pelanggan->id,
        'reservasi_id' => $reservasi->id,
        'kursus_id' => $kursus->id,
        'jumlah' => $kursus->harga,
        'metode_pembayaran' => 'Midtrans',
        'status' => 'Dibayar',
    ]);

    $this->actingAs($pelanggan)
        ->post(route('admin.courses.reservations.reset-quiz', $pembayaran->id))
        ->assertStatus(403);
});

test('owner dapat mereset jawaban kuis peserta, mencabut sertifikat, dan mempertahankan progres materi', function () {
    $data = setupCourseForCertificateTest();
    extract($data);

    $pembayaran = Pembayaran::create([
        'nomor_transaksi' => 'TRX-RST-' . uniqid(),
        'user_id' => $pelanggan->id,
        'reservasi_id' => $reservasi->id,
        'kursus_id' => $kursus->id,
        'jumlah' => $kursus->harga,
        'metode_pembayaran' => 'Midtrans',
        'status' => 'Dibayar',
    ]);

    // Selesaikan materi, lulus kuis, dan terbitkan sertifikat
    $this->actingAs($pelanggan)->post("/student/materi/{$materi->id}/complete")->assertSessionHas('success');
    $this->actingAs($pelanggan)->post("/student/quiz/{$quiz->id}/submit", [
        'answers' => [
            $soal1->id => 'A',
            $soal2->id => 'B',
        ],
    ])->assertSessionHas('quiz_result');
    $this->actingAs($pelanggan)->post("/student/courses/{$kursus->id}/issue-certificate")->assertSessionHas('success');

    expect(QuizAttempt::where('user_id', $pelanggan->id)->where('quiz_id', $quiz->id)->count())->toBe(1);
    expect(Sertifikat::where('user_id', $pelanggan->id)->where('kursus_id', $kursus->id)->exists())->toBeTrue();
    expect($reservasi->fresh()->status)->toBe('Selesai');

    // Halaman admin menampilkan tombol Reset Kuis
    $this->actingAs($owner)->get(route('admin.courses.reservations.index'))
        ->assertStatus(200)
        ->assertSee('Reset Kuis');

    // Owner mereset jawaban kuis
    $this->actingAs($owner)
        ->post(route('admin.courses.reservations.reset-quiz', $pembayaran->id))
        ->assertSessionHas('success');

    // Riwayat kuis & sertifikat terhapus, status reservasi kembali Dibayar, progres materi tetap utuh
    expect(QuizAttempt::where('user_id', $pelanggan->id)->where('quiz_id', $quiz->id)->count())->toBe(0);
    expect(Sertifikat::where('user_id', $pelanggan->id)->where('kursus_id', $kursus->id)->exists())->toBeFalse();
    expect($reservasi->fresh()->status)->toBe('Dibayar');
    expect(MateriProgress::where('user_id', $pelanggan->id)->where('materi_id', $materi->id)->value('is_completed'))->toBeTruthy();

    // Notifikasi terkirim ke siswa
    expect(Notifikasi::where('user_id', $pelanggan->id)->where('judul', 'Jawaban Kuis Kursus Direset')->exists())->toBeTrue();

    // Klaim sertifikat kembali ditolak sebelum siswa mengulang kuis hingga nilai >= 75
    $this->actingAs($pelanggan)->post("/student/courses/{$kursus->id}/issue-certificate")
        ->assertRedirect(route('student.learn', [$kursus->id, 'quiz_id' => $quiz->id]))
        ->assertSessionHas('error');
});
