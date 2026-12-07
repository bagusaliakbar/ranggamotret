<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\Reservasi;
use App\Models\Katalog;
use App\Models\Paket;
use App\Models\Pembayaran;
use App\Models\Enrollment;
use App\Models\Notifikasi;
use App\Models\GaleriFoto;
use Carbon\Carbon;

/**
 * Controller Pengelolaan Reservasi Pemotretan & Kursus (ICONIX Robustness: ReservasiController)
 * 
 * Bertanggung jawab atas seluruh siklus reservasi:
 * - Pemesanan sesi foto oleh pelanggan
 * - Kalender & validasi jadwal pemotretan
 * - Moderasi & update status reservasi oleh Admin
 * - Galeri proofing hasil foto
 */
class ReservasiController extends Controller
{
    // ==========================================
    // 1. CUSTOMER RESERVASI (Boundary: reservasi_foto)
    // ==========================================

    /**
     * Menampilkan daftar reservasi pemotretan pelanggan
     */
    public function index()
    {
        return $this->customerIndex();
    }

    public function customerIndex()
    {
        $bookings = Reservasi::where('user_id', Auth::id())
            ->where(function ($query) {
                $query->where('tipe', 'fotografi')
                      ->orWhereNull('tipe');
            })
            ->with(['layanan', 'paket', 'pembayaran.invoice', 'galeriFotos'])
            ->latest()
            ->get();

        return view('reservasi.index', compact('bookings'));
    }

    /**
     * Menampilkan daftar layanan fotografi yang telah dipesan oleh pelanggan
     */
    public function customerFotografi(Request $request)
    {
        $userId = Auth::id();
        
        $bookings = Reservasi::where('user_id', $userId)
            ->where(function ($query) {
                $query->where('tipe', 'fotografi')
                      ->orWhereNull('tipe');
            })
            ->with(['layanan', 'paket', 'pembayaran', 'galeriFotos'])
            ->latest()
            ->get();

        $activeBookings = $bookings->filter(fn($b) => in_array($b->status, ['Menunggu Konfirmasi', 'Disetujui', 'Menunggu Pembayaran', 'Dibayar', 'Terjadwal']));
        $completedBookings = $bookings->filter(fn($b) => $b->status === 'Selesai');
        $totalPhotosAvailable = $bookings->sum(fn($b) => $b->galeriFotos->count());

        return view('reservasi.fotografi', compact(
            'bookings',
            'activeBookings',
            'completedBookings',
            'totalPhotosAvailable'
        ));
    }

    /**
     * Mengambil daftar slot dan rentang jam pemotretan yang telah direservasi untuk tanggal tertentu
     */
    private function getBookedScheduleData($tanggal)
    {
        $popularSlots = ['08:00', '09:00', '10:00', '11:00', '13:00', '14:00', '15:30', '16:30', '18:30', '19:30'];
        $maxTeams = count(Reservasi::TEAMS);

        $bookings = Reservasi::with(['paket', 'layanan'])
            ->where(function ($q) {
                $q->where('tipe', 'fotografi')
                  ->orWhereNull('tipe');
            })
            ->where('tanggal', $tanggal)
            ->whereIn('status', Reservasi::ACTIVE_BOOKING_STATUSES)
            ->get();

        $bookedRanges = [];
        $occupiedSlots = [];
        $slotAvailability = [];

        foreach ($bookings as $b) {
            $startTime = substr($b->waktu, 0, 5);
            $durasiStr = $b->paket->durasi ?? '2';
            $durationHours = (int) filter_var($durasiStr, FILTER_SANITIZE_NUMBER_INT) ?: 2;

            try {
                $startCarbon = Carbon::createFromFormat('H:i', $startTime);
                $endCarbon = (clone $startCarbon)->addHours($durationHours);
            } catch (\Exception $e) {
                $startCarbon = Carbon::parse($startTime);
                $endCarbon = (clone $startCarbon)->addHours($durationHours);
            }

            $bookedRanges[] = [
                'booking_id' => $b->id,
                'start' => $startTime,
                'end' => $endCarbon->format('H:i'),
                'layanan' => $b->layanan->nama ?? 'Sesi Foto',
                'paket' => $b->paket->nama_paket ?? 'Paket',
                'durasi' => $durationHours . ' Jam',
                'tim' => $b->tim ?? 'Tim 1',
                'jenis_lokasi' => $b->jenis_lokasi ?? 'Outdoor',
            ];
        }

        foreach ($popularSlots as $slot) {
            $overlapCount = 0;
            try {
                $slotCarbon = Carbon::createFromFormat('H:i', $slot);
                foreach ($bookedRanges as $range) {
                    $rangeStart = Carbon::createFromFormat('H:i', $range['start']);
                    $rangeEnd = Carbon::createFromFormat('H:i', $range['end']);
                    if ($slotCarbon >= $rangeStart && $slotCarbon < $rangeEnd) {
                        $overlapCount++;
                    }
                }
            } catch (\Exception $e) {
                // ignore format issue
            }

            $remaining = max(0, $maxTeams - $overlapCount);
            $slotAvailability[$slot] = $remaining;
            if ($remaining === 0) {
                $occupiedSlots[] = $slot;
            }
        }

        return [
            'bookedSlots' => array_values(array_unique($occupiedSlots)),
            'bookedRanges' => $bookedRanges,
            'slotAvailability' => $slotAvailability,
            'maxTeams' => $maxTeams,
        ];
    }

    /**
     * AJAX endpoint: cek ketersediaan slot jadwal pemotretan berdasarkan tanggal
     */
    public function checkJadwal(Request $request)
    {
        $tanggal = $request->query('tanggal', date('Y-m-d'));
        $scheduleData = $this->getBookedScheduleData($tanggal);

        return response()->json([
            'tanggal' => $tanggal,
            'booked_slots' => $scheduleData['bookedSlots'],
            'booked_ranges' => $scheduleData['bookedRanges'],
            'slot_availability' => $scheduleData['slotAvailability'],
            'max_teams' => $scheduleData['maxTeams'],
        ]);
    }

    /**
     * Form formulir reservasi baru
     */
    public function create(Request $request)
    {
        $layananId = $request->query('layanan_id');
        $paketId = $request->query('paket_id');
        $initialDate = old('tanggal', date('Y-m-d'));

        $layananList = Katalog::where('status', 'aktif')
            ->with(['pakets' => fn($q) => $q->where('status', 'aktif')])
            ->get();
        $selectedPaket = $paketId ? Paket::where('status', 'aktif')->find($paketId) : null;

        $scheduleData = $this->getBookedScheduleData($initialDate);
        $initialBookedSlots = $scheduleData['bookedSlots'];
        $initialBookedRanges = $scheduleData['bookedRanges'];
        $initialSlotAvailability = $scheduleData['slotAvailability'];
        $maxTeams = $scheduleData['maxTeams'];

        return view('reservasi.create', compact(
            'layananList',
            'layananId',
            'selectedPaket',
            'initialBookedSlots',
            'initialBookedRanges',
            'initialSlotAvailability',
            'maxTeams'
        ));
    }

    /**
     * Menyimpan reservasi foto baru
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'layanan_id' => 'required|exists:layanan,id,status,aktif',
            'paket_id' => 'required|exists:paket,id,status,aktif',
            'tanggal' => 'required|date|after_or_equal:today',
            'waktu' => 'required|date_format:H:i',
            'jenis_lokasi' => 'nullable|in:Indoor,Outdoor',
            'lokasi' => 'required|string|max:255',
            'kebutuhan_khusus' => 'nullable|string',
        ], [
            'tanggal.after_or_equal' => 'Tanggal pemotretan tidak boleh tanggal yang sudah terlewat.',
            'waktu.required' => 'Waktu / jam sesi wajib diisi.',
            'waktu.date_format' => 'Format waktu tidak valid (gunakan format JJ:MM).',
        ]);

        // Validasi waktu di masa depan
        try {
            $bookingDateTime = Carbon::createFromFormat('Y-m-d H:i', $validated['tanggal'] . ' ' . $validated['waktu']);
            if ($bookingDateTime->isPast()) {
                return back()->withInput()->withErrors([
                    'waktu' => 'Waktu sesi (' . $validated['waktu'] . ') pada tanggal ' . Carbon::parse($validated['tanggal'])->format('d/m/Y') . ' sudah terlewat. Silakan pilih waktu yang akan datang.'
                ]);
            }
        } catch (\Exception $e) {
            $bookingDateTime = Carbon::parse($validated['tanggal'] . ' ' . $validated['waktu']);
            if ($bookingDateTime->isPast()) {
                return back()->withInput()->withErrors([
                    'waktu' => 'Waktu sesi yang dipilih sudah terlewat. Silakan pilih waktu yang akan datang.'
                ]);
            }
        }

        // Validasi ketersediaan tim fotografer (maks 3 tim paralel per rentang waktu)
        $paket = Paket::find($validated['paket_id']);
        $requestedDurationHours = (int) filter_var($paket->durasi ?? '2', FILTER_SANITIZE_NUMBER_INT) ?: 2;
        $jenisLokasi = $validated['jenis_lokasi'] ?? 'Outdoor';

        $booking = DB::transaction(function () use ($validated, $requestedDurationHours, $jenisLokasi) {
            $availableTeam = Reservasi::findAvailableTeam(
                $validated['tanggal'],
                $validated['waktu'],
                $requestedDurationHours
            );

            if (!$availableTeam) {
                return null;
            }

            $bookingNumber = Reservasi::generateNomorReservasi('fotografi');

            return Reservasi::create([
                'tipe' => 'fotografi',
                'nomor_reservasi' => $bookingNumber,
                'nomor_booking' => $bookingNumber,
                'user_id' => Auth::id(),
                'layanan_id' => $validated['layanan_id'],
                'paket_id' => $validated['paket_id'],
                'tanggal' => $validated['tanggal'],
                'waktu' => $validated['waktu'],
                'lokasi' => $validated['lokasi'],
                'jenis_lokasi' => $jenisLokasi,
                'tim' => $availableTeam,
                'kebutuhan_khusus' => $validated['kebutuhan_khusus'] ?? null,
                'status' => 'Menunggu Konfirmasi',
            ]);
        });

        if (!$booking) {
            return back()->withInput()->withErrors([
                'waktu' => 'Maaf, seluruh tim fotografer (' . count(Reservasi::TEAMS) . ' Tim) pada jam ' . $validated['waktu'] . ' WIB (estimasi durasi ' . $requestedDurationHours . ' jam) sudah penuh terisi. Silakan pilih jam atau tanggal lain.'
            ]);
        }

        // Notifikasi ke Admin
        Notifikasi::create([
            'user_id' => 1,
            'judul' => 'Reservasi Fotografi Baru',
            'pesan' => 'Reservasi baru ' . $booking->nomor_reservasi . ' (' . $booking->jenis_lokasi . ' • ' . $booking->tim . ') dari ' . Auth::user()->name,
            'link' => '/admin/bookings/' . $booking->id,
        ]);

        return redirect()->route('payments.create', ['booking_id' => $booking->id])
            ->with('success', 'Reservasi sesi foto ' . $booking->nomor_reservasi . ' (' . $booking->jenis_lokasi . ' • ' . $booking->tim . ') berhasil dibuat! Silakan selesaikan pembayaran untuk mengunci jadwal pemotretan Anda.');
    }

    /**
     * Rincian reservasi pelanggan
     */
    public function show($id)
    {
        return $this->customerShow($id);
    }

    public function customerShow($id)
    {
        $booking = Reservasi::where('user_id', Auth::id())
            ->with(['layanan', 'paket', 'kursus', 'pembayaran.invoice', 'galeriFotos'])
            ->findOrFail($id);

        return view('reservasi.show', compact('booking'));
    }

    // ==========================================
    // 2. ADMIN RESERVASI (Boundary: reservasi_foto kelola)
    // ==========================================

    /**
     * Menampilkan daftar reservasi untuk Admin
     */
    public function adminIndex(Request $request)
    {
        $status = $request->query('status');
        $search = $request->query('search');

        // Filter hanya reservasi fotografi (tipe 'fotografi' atau null/default legacy)
        $query = Reservasi::where(function ($q) {
            $q->where('tipe', 'fotografi')
              ->orWhereNull('tipe');
        })->with(['customer', 'layanan', 'paket', 'pembayaran']);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('nomor_reservasi', 'like', "%{$search}%")
                  ->orWhere('lokasi', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%");
                  })
                  ->orWhereHas('layanan', function ($lq) use ($search) {
                      $lq->where('nama', 'like', "%{$search}%");
                  });
            });
        }

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $bookings = $query->latest()->paginate(15)->withQueryString();
        $statuses = ['Menunggu Konfirmasi', 'Terjadwal', 'Pemotretan Selesai', 'Selesai', 'Dibatalkan'];

        // Metrik statistik khusus fotografi
        $baseFotografi = Reservasi::where(function ($q) {
            $q->where('tipe', 'fotografi')->orWhereNull('tipe');
        });
        $totalBookings = (clone $baseFotografi)->count();
        $countPending = (clone $baseFotografi)->where('status', 'Menunggu Konfirmasi')->count();
        $countScheduled = (clone $baseFotografi)->whereIn('status', ['Dibayar', 'Disetujui', 'Terjadwal'])->count();
        $countCompleted = (clone $baseFotografi)->where('status', 'Selesai')->count();

        return view('reservasi.admin', compact(
            'bookings',
            'statuses',
            'status',
            'search',
            'totalBookings',
            'countPending',
            'countScheduled',
            'countCompleted'
        ));
    }

    /**
     * Menampilkan detail reservasi untuk Admin
     */
    public function adminShow($id)
    {
        $booking = Reservasi::with(['customer', 'layanan', 'paket', 'kursus', 'pembayaran.invoice', 'galeriFotos'])->findOrFail($id);
        return view('reservasi.admin-show', compact('booking'));
    }

    /**
     * Memperbarui status reservasi oleh Admin
     */
    public function adminUpdateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:Menunggu Konfirmasi,Terjadwal,Pemotretan Selesai,Selesai,Dibatalkan',
        ]);

        $booking = Reservasi::findOrFail($id);
        $booking->status = $request->status;
        $booking->save();

        Notifikasi::create([
            'user_id' => $booking->user_id,
            'judul' => 'Status Reservasi Diperbarui',
            'pesan' => 'Status reservasi ' . $booking->nomor_booking . ' diubah menjadi: ' . $booking->status,
            'link' => '/customer/bookings/' . $booking->id,
        ]);

        return back()->with('success', 'Status reservasi berhasil diperbarui.');
    }

    // ==========================================
    // 3. PROOFING FOTO HASIL SESI
    // ==========================================

    /**
     * Galeri proofing untuk pelanggan memilih foto terpilih
     */
    public function customerProofing($bookingId)
    {
        $query = Reservasi::with(['layanan', 'paket', 'galeriFotos']);
        if (!Auth::user()->isOwner()) {
            $query->where('user_id', Auth::id());
        }
        $booking = $query->findOrFail($bookingId);

        return view('reservasi.proofing', compact('booking'));
    }

    /**
     * Toggle penandaan foto pilihan pelanggan
     */
    public function toggleProofingSelection(Request $request, $id)
    {
        $query = GaleriFoto::query();
        if (!Auth::user()->isOwner()) {
            $query->whereHas('booking', function ($q) {
                $q->where('user_id', Auth::id());
            });
        }
        $foto = $query->findOrFail($id);

        $foto->is_selected = !$foto->is_selected;
        if ($request->has('catatan')) {
            $foto->catatan = $request->catatan;
        }
        $foto->save();

        return response()->json([
            'success' => true,
            'is_selected' => $foto->is_selected,
            'message' => $foto->is_selected ? 'Foto ditandai sebagai pilihan' : 'Tanda foto dihapus',
        ]);
    }

    /**
     * Menyelesaikan kurasi final foto pilihan pelanggan
     */
    public function submitFinalProofing(Request $request, $bookingId)
    {
        $booking = Reservasi::where('user_id', Auth::id())
            ->with(['galeriFotos'])
            ->findOrFail($bookingId);

        $selectedCount = $booking->galeriFotos->where('is_selected', true)->count();
        if ($selectedCount === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Anda belum memilih foto satupun. Silakan beri bintang pada minimal 1 foto.',
            ], 422);
        }

        // Perbarui status booking ke Pemotretan Selesai / Retouch jika belum
        if (in_array($booking->status, ['Terjadwal', 'Disetujui', 'Dibayar'])) {
            $booking->status = 'Pemotretan Selesai';
            $booking->save();
        }

        // Notifikasi ke Pelanggan
        Notifikasi::create([
            'user_id' => Auth::id(),
            'judul' => 'Kurasi Foto Berhasil Dikirim!',
            'pesan' => "Sebanyak {$selectedCount} foto terpilih untuk reservasi {$booking->nomor_booking} telah dikirim ke fotografer dan masuk tahap retouching.",
            'link' => route('customer.proofing.show', $booking->id),
        ]);

        // Notifikasi ke Owner
        $ownerUser = \App\Models\User::where('role', 'owner')->first();
        if ($ownerUser) {
            Notifikasi::create([
                'user_id' => $ownerUser->id,
                'judul' => "Kurasi Foto Selesai: {$booking->nomor_booking}",
                'pesan' => "Pelanggan " . Auth::user()->name . " telah mengunci {$selectedCount} foto kurasi untuk diproses retouching & deliverables.",
                'link' => route('admin.bookings.show', $booking->id),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => "Kurasi {$selectedCount} foto berhasil dikunci & dikirim ke fotografer! Tim RanggaMotret segera memproses editing & retouching.",
            'selected_count' => $selectedCount,
        ]);
    }

    /**
     * Admin mengunggah foto hasil pemotretan
     */
    public function adminUploadProofing(Request $request, $bookingId)
    {
        $request->validate([
            'fotos.*' => 'required|image|max:10240',
        ]);

        $booking = Reservasi::findOrFail($bookingId);

        if ($request->hasFile('fotos')) {
            foreach ($request->file('fotos') as $file) {
                $filename = time() . '_' . rand(100, 999) . '_' . $file->getClientOriginalName();
                $file->move(public_path('uploads/galeri'), $filename);

                GaleriFoto::create([
                    'reservasi_id' => $booking->id,
                    'foto_path' => 'uploads/galeri/' . $filename,
                    'is_selected' => false,
                ]);
            }
        }

        return back()->with('success', 'Foto hasil pemotretan berhasil diunggah ke galeri proofing pelanggan.');
    }

    /**
     * Admin menghapus foto proofing
     */
    public function adminDeleteProofingPhoto($id)
    {
        $foto = GaleriFoto::findOrFail($id);
        $foto->delete();
        return back()->with('success', 'Foto berhasil dihapus.');
    }

    // Aliases for seamless backward compatibility
    public function toggleSelect(Request $request, $id)
    {
        return $this->toggleProofingSelection($request, $id);
    }

    public function adminUpload(Request $request, $bookingId)
    {
        return $this->adminUploadProofing($request, $bookingId);
    }

    public function adminDeletePhoto($id)
    {
        return $this->adminDeleteProofingPhoto($id);
    }
}
