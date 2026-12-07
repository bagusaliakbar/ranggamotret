<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Jadwal;
use App\Models\Reservasi;

/**
 * Controller Pengelolaan Jadwal & Kalender Pemotretan (ICONIX Robustness: JadwalController)
 * 
 * Merepresentasikan Control Object 'JadwalController' pada Robustness Diagram.
 * Terhubung dengan boundary 'jadwal' dan entity 'Jadwal' serta 'Reservasi'.
 */
class JadwalController extends Controller
{
    /**
     * Menampilkan antarmuka kalender jadwal interaktif
     */
    public function index()
    {
        $user = Auth::user();
        if ($user->isOwner()) {
            $bookings = Jadwal::with(['customer', 'layanan', 'paket'])->get();
        } else {
            $bookings = Jadwal::where('user_id', $user->id)->with(['layanan', 'paket'])->get();
        }

        $events = $bookings->map(function ($b) {
            $color = match ($b->status) {
                'Disetujui', 'Terjadwal' => '#2563eb',
                'Dibayar' => '#059669',
                'Selesai' => '#475569',
                'Dibatalkan', 'Ditolak' => '#e11d48',
                default => '#d97706',
            };

            $tim = $b->tim ?? 'Tim 1';
            $jenisLokasi = $b->jenis_lokasi ?? 'Outdoor';

            return [
                'id' => $b->id,
                'title' => '[' . $tim . '] ' . ($b->layanan->nama ?? 'Sesi Foto') . ' — ' . ($b->customer->name ?? 'Pelanggan'),
                'start' => $b->tanggal . 'T' . ($b->waktu ? substr($b->waktu, 0, 5) : '09:00'),
                'color' => $color,
                'extendedProps' => [
                    'booking_id' => $b->id,
                    'nomor_booking' => $b->nomor_booking,
                    'customer_name' => $b->customer->name ?? 'Tamu',
                    'customer_phone' => $b->customer->phone ?? '-',
                    'layanan_nama' => $b->layanan->nama ?? 'Sesi Foto',
                    'paket_nama' => $b->paket->nama_paket ?? '-',
                    'tanggal' => $b->tanggal,
                    'waktu' => $b->waktu ? substr($b->waktu, 0, 5) : '09:00',
                    'lokasi' => $b->lokasi ?? '-',
                    'jenis_lokasi' => $jenisLokasi,
                    'tim' => $tim,
                    'status' => $b->status,
                    'detail_url' => Auth::user()->isOwner() ? route('admin.bookings.show', $b->id) : route('customer.bookings.show', $b->id),
                ],
            ];
        });

        // Rekapitulasi status sesi foto
        $totalSesi = $bookings->count();
        $sesiTerjadwal = $bookings->whereIn('status', ['Terjadwal', 'Disetujui', 'Dibayar'])->count();
        $sesiPending = $bookings->where('status', 'Menunggu Konfirmasi')->count();
        $sesiSelesai = $bookings->where('status', 'Selesai')->count();

        return view('jadwal.index', compact('events', 'totalSesi', 'sesiTerjadwal', 'sesiPending', 'sesiSelesai'));
    }

    /**
     * Memperbarui tanggal, jam, atau status jadwal sesi pemotretan (Reschedule / Manage)
     */
    public function updateSchedule(Request $request, $id)
    {
        $request->validate([
            'tanggal' => 'required|date',
            'waktu' => 'required',
            'status' => 'nullable|string',
            'tim' => 'nullable|in:Tim 1,Tim 2,Tim 3',
            'jenis_lokasi' => 'nullable|in:Indoor,Outdoor',
            'catatan' => 'nullable|string',
        ]);

        $booking = Reservasi::with('paket')->findOrFail($id);

        $newTanggal = $request->tanggal;
        $newWaktuShort = substr($request->waktu, 0, 5);
        $newWaktu = $newWaktuShort . ':00';
        $durationHours = (int) filter_var($booking->paket->durasi ?? '2', FILTER_SANITIZE_NUMBER_INT) ?: 2;

        // Cek ketersediaan tim fotografer (maks 3 tim paralel per rentang waktu)
        $occupiedTeams = Reservasi::getOccupiedTeams($newTanggal, $newWaktuShort, $durationHours, $booking->id);

        if ($request->filled('tim')) {
            $targetTeam = $request->tim;
            if (in_array($targetTeam, $occupiedTeams, true)) {
                return back()->with('error', "{$targetTeam} sudah terpakai pada tanggal {$newTanggal} pukul {$newWaktuShort} WIB. Silakan pilih tim atau jam berbeda.");
            }
        } else {
            if (!empty($booking->tim) && in_array($booking->tim, Reservasi::TEAMS, true) && !in_array($booking->tim, $occupiedTeams, true)) {
                $targetTeam = $booking->tim;
            } else {
                $targetTeam = Reservasi::findAvailableTeam($newTanggal, $newWaktuShort, $durationHours, $booking->id);
                if (!$targetTeam) {
                    return back()->with('error', "Seluruh tim fotografer (" . count(Reservasi::TEAMS) . " Tim) pada tanggal {$newTanggal} pukul {$newWaktuShort} WIB sudah terisi. Silakan pilih tanggal atau jam berbeda.");
                }
            }
        }

        $booking->tanggal = $newTanggal;
        $booking->waktu = $newWaktu;
        $booking->tim = $targetTeam;
        if ($request->filled('jenis_lokasi')) {
            $booking->jenis_lokasi = $request->jenis_lokasi;
        }
        if ($request->filled('status')) {
            $booking->status = $request->status;
        }
        $booking->save();

        // Kirim notifikasi ke pelanggan mengenai perubahan jadwal
        \App\Models\Notifikasi::create([
            'user_id' => $booking->user_id,
            'judul' => 'Jadwal Sesi Foto Diperbarui',
            'pesan' => "Jadwal reservasi {$booking->nomor_booking} Anda ({$booking->tim}) telah dijadwalkan ulang ke tanggal {$newTanggal} pukul {$newWaktuShort} WIB.",
            'link' => route('customer.bookings.show', $booking->id),
        ]);

        return back()->with('success', "Jadwal sesi foto {$booking->nomor_booking} ({$booking->tim}) berhasil diperbarui ke tanggal {$newTanggal} ({$newWaktuShort} WIB).");
    }
}
