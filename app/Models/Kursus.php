<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Kursus extends Model
{
    public const MIN_CERTIFICATE_SCORE = 75;

    protected $table = 'kursus';

    protected $fillable = [
        'nama',
        'deskripsi',
        'harga',
        'durasi',
        'level',
        'instruktur_id',
        'thumbnail',
        'status',
    ];

    public function instruktur()
    {
        return $this->belongsTo(User::class, 'instruktur_id');
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'instruktur_id');
    }

    public function moduls()
    {
        return $this->hasMany(Modul::class, 'kursus_id')->orderBy('urutan');
    }

    public function reservasis()
    {
        return $this->hasMany(Reservasi::class, 'kursus_id')->where('tipe', 'kursus');
    }

    public function enrollments()
    {
        return $this->reservasis();
    }

    public function sertifikats()
    {
        return $this->hasMany(Sertifikat::class, 'kursus_id');
    }

    public function isEnrolledBy($userId): bool
    {
        return $this->reservasis()
            ->where('user_id', $userId)
            ->whereIn('status', ['Dibayar', 'Selesai', 'aktif'])
            ->exists();
    }

    public function progressOfUser($userId): int
    {
        $hasCert = Sertifikat::where('user_id', $userId)->where('kursus_id', $this->id)->exists();
        if ($hasCert) {
            return 100;
        }

        $totalMateris = 0;
        foreach ($this->moduls as $modul) {
            $totalMateris += $modul->materis->count();
        }

        if ($totalMateris === 0) {
            return 0;
        }

        $completedMateris = MateriProgress::where('user_id', $userId)
            ->whereIn('materi_id', function ($q) {
                $q->select('materi.id')
                    ->from('materi')
                    ->join('modul', 'materi.modul_id', '=', 'modul.id')
                    ->where('modul.kursus_id', $this->id);
            })
            ->where('is_completed', true)
            ->count();

        return (int) round(($completedMateris / $totalMateris) * 100);
    }

    /**
     * Mengevaluasi kelayakan siswa untuk menerbitkan sertifikat kelulusan (minimal nilai 75).
     */
    public function certificateEligibilityFor($userId): array
    {
        $this->loadMissing(['moduls.materis', 'moduls.quizs']);

        $totalMateris = 0;
        foreach ($this->moduls as $modul) {
            $totalMateris += $modul->materis->count();
        }

        $completedMateris = $totalMateris > 0
            ? MateriProgress::where('user_id', $userId)
                ->whereIn('materi_id', function ($q) {
                    $q->select('materi.id')
                        ->from('materi')
                        ->join('modul', 'materi.modul_id', '=', 'modul.id')
                        ->where('modul.kursus_id', $this->id);
                })
                ->where('is_completed', true)
                ->count()
            : 0;

        $allMaterisCompleted = ($totalMateris === 0 || $completedMateris >= $totalMateris);
        $allQuizzes = $this->moduls->flatMap->quizs;

        if ($allQuizzes->isEmpty()) {
            return [
                'eligible' => $allMaterisCompleted,
                'min_score' => self::MIN_CERTIFICATE_SCORE,
                'all_materis_completed' => $allMaterisCompleted,
                'has_quizzes' => false,
                'total_quizzes' => 0,
                'attempted_quizzes' => 0,
                'passed_quizzes' => 0,
                'average_score' => null,
                'final_score' => 100.00,
                'next_quiz_id' => null,
                'reason' => $allMaterisCompleted
                    ? null
                    : 'Selesaikan seluruh materi pembelajaran terlebih dahulu sebelum mengklaim sertifikat.',
            ];
        }

        $attemptedCount = 0;
        $passedCount = 0;
        $scores = collect();
        $firstFailedOrPendingQuizId = null;

        foreach ($allQuizzes as $quiz) {
            $best = $quiz->bestAttemptOf($userId);
            if ($best) {
                $attemptedCount++;
                $scores->push((float) $best->nilai);
                if ((float) $best->nilai >= self::MIN_CERTIFICATE_SCORE) {
                    $passedCount++;
                } elseif ($firstFailedOrPendingQuizId === null) {
                    $firstFailedOrPendingQuizId = $quiz->id;
                }
            } elseif ($firstFailedOrPendingQuizId === null) {
                $firstFailedOrPendingQuizId = $quiz->id;
            }
        }

        $averageScore = $attemptedCount > 0 ? round($scores->avg(), 2) : null;
        $eligible = $allMaterisCompleted
            && $attemptedCount >= $allQuizzes->count()
            && $passedCount >= $allQuizzes->count()
            && $averageScore !== null
            && $averageScore >= self::MIN_CERTIFICATE_SCORE;

        $reason = null;
        if (!$allMaterisCompleted) {
            $reason = 'Selesaikan seluruh materi pembelajaran terlebih dahulu sebelum mengklaim sertifikat.';
        } elseif ($attemptedCount < $allQuizzes->count()) {
            $reason = 'Kerjakan seluruh kuis evaluasi dengan nilai minimal ' . self::MIN_CERTIFICATE_SCORE . ' untuk mendapatkan sertifikat.';
        } elseif ($passedCount < $allQuizzes->count() || ($averageScore ?? 0) < self::MIN_CERTIFICATE_SCORE) {
            $reason = 'Nilai Anda saat ini (' . ($averageScore ?? 0) . ') belum memenuhi batas minimal kelulusan ' . self::MIN_CERTIFICATE_SCORE . '. Silakan ulangi kuis hingga lulus untuk mendapatkan sertifikat.';
        }

        return [
            'eligible' => $eligible,
            'min_score' => self::MIN_CERTIFICATE_SCORE,
            'all_materis_completed' => $allMaterisCompleted,
            'has_quizzes' => true,
            'total_quizzes' => $allQuizzes->count(),
            'attempted_quizzes' => $attemptedCount,
            'passed_quizzes' => $passedCount,
            'average_score' => $averageScore,
            'final_score' => $averageScore ?? 100.00,
            'next_quiz_id' => $firstFailedOrPendingQuizId ?? $allQuizzes->first()?->id,
            'reason' => $reason,
        ];
    }
}

/**
 * Sub-entity Modul: struktur kurikulum/bab materi kursus
 */
class Modul extends Model
{
    protected $table = 'modul';

    protected $fillable = [
        'kursus_id',
        'judul',
        'urutan',
        'deskripsi',
    ];

    public function kursus()
    {
        return $this->belongsTo(Kursus::class, 'kursus_id');
    }

    public function materis()
    {
        return $this->hasMany(Materi::class, 'modul_id')->orderBy('urutan');
    }

    public function quizs()
    {
        return $this->hasMany(Quiz::class, 'modul_id');
    }
}

/**
 * Sub-entity Sertifikat: sertifikat kelulusan digital akademi
 */
class Sertifikat extends Model
{
    protected $table = 'sertifikat';

    protected $fillable = [
        'user_id',
        'kursus_id',
        'nomor_sertifikat',
        'kode_verifikasi',
        'tanggal_terbit',
        'nilai_akhir',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function kursus()
    {
        return $this->belongsTo(Kursus::class, 'kursus_id');
    }
}
