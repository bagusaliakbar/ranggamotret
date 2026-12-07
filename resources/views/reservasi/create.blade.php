@extends('layouts.app')

@section('title', 'Formulir Reservasi Fotografi — RanggaMotret.id')

@section('content')
@php
    $initialLayananId = $layananId ?? ($selectedPaket->layanan_id ?? ($layananList->first()->id ?? ''));
    $initialPaketId = $selectedPaket->id ?? ($layananList->firstWhere('id', $initialLayananId)->pakets->first()->id ?? '');
    
    // Prepare JSON dataset for Alpine real-time live preview
    $layananJson = $layananList->map(function($l) {
        return [
            'id' => $l->id,
            'nama' => $l->nama,
            'kategori' => $l->kategori,
            'thumbnail' => $l->thumbnail,
            'harga_mulai' => $l->harga_mulai,
            'pakets' => $l->pakets->map(function($p) {
                return [
                    'id' => $p->id,
                    'nama_paket' => $p->nama_paket,
                    'harga' => $p->harga,
                    'harga_formatted' => 'Rp ' . number_format($p->harga, 0, ',', '.'),
                    'durasi' => $p->durasi,
                    'jumlah_fotografer' => $p->jumlah_fotografer,
                    'fasilitas' => $p->fasilitas,
                ];
            })
        ];
    });
@endphp

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 space-y-8" 
     x-data="{ 
        layananData: @js($layananJson),
        selectedLayanan: '{{ $initialLayananId }}',
        selectedPaket: '{{ $initialPaketId }}',
        tanggal: '{{ old('tanggal', date('Y-m-d')) }}',
        waktu: '{{ old('waktu', '') }}',
        jenisLokasi: '{{ old('jenis_lokasi', 'Outdoor') }}',
        lokasi: '{{ old('lokasi', '') }}',
        todayStr: '{{ date('Y-m-d') }}',
        bookedSlots: @js($initialBookedSlots ?? []),
        bookedRanges: @js($initialBookedRanges ?? []),
        slotAvailability: @js($initialSlotAvailability ?? []),
        maxTeams: {{ $maxTeams ?? 3 }},
        isLoadingSlots: false,
        popularSlots: [
            '08:00', '09:00', '10:00', '11:00', '13:00', '14:00', '15:30', '16:30', '18:30', '19:30'
        ],
        init() {
            this.checkAndAdjustTime();
            this.ensureValidPaket();
        },
        ensureValidPaket() {
            const currentLayanan = this.getCurrentLayanan();
            if (currentLayanan && currentLayanan.pakets && currentLayanan.pakets.length > 0) {
                const paketExists = currentLayanan.pakets.some(p => p.id == this.selectedPaket);
                if (!paketExists) {
                    this.selectedPaket = currentLayanan.pakets[0].id;
                }
            }
        },
        getCurrentLayanan() {
            return this.layananData.find(l => l.id == this.selectedLayanan);
        },
        getCurrentPaket() {
            const l = this.getCurrentLayanan();
            if (!l || !l.pakets) return null;
            return l.pakets.find(p => p.id == this.selectedPaket) || l.pakets[0] || null;
        },
        getCurrentTime() {
            const now = new Date();
            const hours = String(now.getHours()).padStart(2, '0');
            const minutes = String(now.getMinutes()).padStart(2, '0');
            return `${hours}:${minutes}`;
        },
        getMinTime() {
            if (this.tanggal === this.todayStr) {
                return this.getCurrentTime();
            }
            return '06:00';
        },
        isPastTime(timeStr) {
            if (!timeStr) return false;
            if (this.tanggal === this.todayStr) {
                return timeStr <= this.getCurrentTime();
            }
            return false;
        },
        selectJenisLokasi(type) {
            this.jenisLokasi = type;
            if (type === 'Indoor' && !this.lokasi) {
                this.lokasi = 'Studio RanggaMotret';
            } else if (type === 'Outdoor' && this.lokasi === 'Studio RanggaMotret') {
                this.lokasi = '';
            }
        },
        remainingTeams(timeStr) {
            if (!timeStr) return this.maxTeams;
            if (this.slotAvailability && Object.prototype.hasOwnProperty.call(this.slotAvailability, timeStr)) {
                return Number(this.slotAvailability[timeStr]);
            }
            if (this.bookedRanges && this.bookedRanges.length > 0) {
                const overlapCount = this.bookedRanges.filter(range => timeStr >= range.start && timeStr < range.end).length;
                return Math.max(0, this.maxTeams - overlapCount);
            }
            return this.maxTeams;
        },
        isBooked(timeStr) {
            if (!timeStr) return false;
            return this.remainingTeams(timeStr) <= 0;
        },
        fetchBookedSlots() {
            this.isLoadingSlots = true;
            fetch(`{{ route('reservasi.check-jadwal') }}?tanggal=${this.tanggal}`)
                .then(res => res.json())
                .then(data => {
                    this.bookedSlots = data.booked_slots || [];
                    this.bookedRanges = data.booked_ranges || [];
                    this.slotAvailability = data.slot_availability || {};
                    this.maxTeams = data.max_teams || 3;
                    this.checkAndAdjustTime();
                })
                .catch(err => {
                    console.error('Gagal mengambil ketersediaan jadwal:', err);
                })
                .finally(() => {
                    this.isLoadingSlots = false;
                });
        },
        checkAndAdjustTime() {
            const isSlotUnavailable = (slot) => this.isPastTime(slot) || this.isBooked(slot);
            
            if (this.waktu && isSlotUnavailable(this.waktu)) {
                this.waktu = '';
                const nextAvailable = this.popularSlots.find(s => !isSlotUnavailable(s));
                if (nextAvailable) {
                    this.waktu = nextAvailable;
                }
            } else if (!this.waktu) {
                const nextAvailable = this.popularSlots.find(s => !isSlotUnavailable(s));
                if (nextAvailable) {
                    this.waktu = nextAvailable;
                }
            }
        }
     }">

    <!-- Top Header -->
    <div class="border-b border-slate-200 pb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl sm:text-3xl font-black text-slate-900 tracking-tight">Formulir Reservasi Sesi Foto</h1>
            <p class="text-xs text-slate-500 font-medium mt-1">Konfigurasikan paket dokumentasi, jadwal pemotretan, dan lokasi venue yang Anda kehendaki.</p>
        </div>

        <a href="{{ route('public.services') }}" class="btn-outline px-4 py-2 rounded-xl text-xs font-bold flex items-center gap-1.5 self-start sm:self-auto">
            <i class="ph-duotone ph-arrow-left"></i> Kembali ke Katalog
        </a>
    </div>

    <!-- 2 Columns Responsive Grid -->
    <form id="bookingForm" method="POST" action="{{ route('customer.bookings.store') }}">
        @csrf
        
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
            
            <!-- LEFT COLUMN: Step-by-Step Configuration (8 Cols) -->
            <div class="lg:col-span-8 space-y-8">
                
                <!-- Step 1: Layanan Fotografi -->
                <div class="clean-card p-6 sm:p-8 rounded-3xl space-y-5 bg-white border border-slate-200 shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 pb-4">
                        <div class="flex items-center gap-3">
                            <span class="w-7 h-7 rounded-xl bg-slate-900 text-white font-extrabold text-xs flex items-center justify-center shrink-0">1</span>
                            <div>
                                <h3 class="text-base font-extrabold text-slate-900">Pilih Jenis Layanan Spesialis</h3>
                                <p class="text-[11px] text-slate-500 font-medium">Tentukan kategori dokumentasi fotografi yang Anda perlukan.</p>
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        @foreach($layananList as $l)
                            <label @click="selectedLayanan = '{{ $l->id }}'; ensureValidPaket()" 
                                   class="p-4 rounded-2xl bg-white border cursor-pointer flex flex-col justify-between transition-all hover:border-slate-400 hover:shadow-md"
                                   :class="selectedLayanan == '{{ $l->id }}' ? 'border-slate-900 ring-2 ring-slate-900 ring-offset-2 bg-slate-50/50' : 'border-slate-200'">
                                <input type="radio" name="layanan_id" value="{{ $l->id }}" x-model="selectedLayanan" class="sr-only">
                                
                                <div class="space-y-2">
                                    <div class="flex items-center justify-between">
                                        <span class="text-[10px] text-slate-500 uppercase font-bold">{{ $l->kategori }}</span>
                                        <span x-show="selectedLayanan == '{{ $l->id }}'" class="text-emerald-600 text-xs font-bold">
                                            <i class="ph-duotone ph-check-circle"></i>
                                        </span>
                                    </div>
                                    <div class="font-extrabold text-slate-900 text-sm">{{ $l->nama }}</div>
                                </div>

                                <div class="text-[11px] text-slate-600 font-medium pt-3 border-t border-slate-100 mt-3 flex justify-between items-center">
                                    <span class="text-slate-400 text-[10px]">Mulai</span>
                                    <span class="font-bold text-slate-900">Rp {{ number_format($l->harga_mulai, 0, ',', '.') }}</span>
                                </div>
                            </label>
                        @endforeach
                    </div>
                </div>

                <!-- Step 2: Select Package -->
                <div class="clean-card p-6 sm:p-8 rounded-3xl space-y-5 bg-white border border-slate-200 shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 pb-4">
                        <div class="flex items-center gap-3">
                            <span class="w-7 h-7 rounded-xl bg-slate-900 text-white font-extrabold text-xs flex items-center justify-center shrink-0">2</span>
                            <div>
                                <h3 class="text-base font-extrabold text-slate-900">Pilih Paket Fotografi</h3>
                                <p class="text-[11px] text-slate-500 font-medium">Setiap paket mencakup durasi sesi, fotografer, dan deliverables yang berbeda.</p>
                            </div>
                        </div>
                    </div>

                    @foreach($layananList as $l)
                        <div x-show="selectedLayanan == '{{ $l->id }}'" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            @foreach($l->pakets as $p)
                                <label class="p-5 rounded-2xl bg-white border cursor-pointer transition-all space-y-3 flex flex-col justify-between hover:border-slate-400 hover:shadow-md"
                                    :class="selectedPaket == '{{ $p->id }}' ? 'border-slate-900 ring-2 ring-slate-900 ring-offset-2 bg-slate-50/50' : 'border-slate-200'">
                                    
                                    <div class="flex items-start gap-3">
                                        <input type="radio" name="paket_id" value="{{ $p->id }}" x-model="selectedPaket" class="mt-1 text-slate-900 focus:ring-slate-900">
                                        <div class="flex-1">
                                            <div class="font-extrabold text-slate-900 text-sm">{{ $p->nama_paket }}</div>
                                            <div class="text-slate-900 font-black text-base mt-0.5">Rp {{ number_format($p->harga, 0, ',', '.') }}</div>
                                            <div class="flex items-center gap-2 text-[10px] font-bold text-slate-500 mt-1">
                                                <span><i class="ph-duotone ph-clock text-slate-400"></i> {{ $p->durasi }}</span>
                                                <span>•</span>
                                                <span><i class="ph-duotone ph-user text-slate-400"></i> {{ $p->jumlah_fotografer }} Fotografer</span>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="text-[11px] text-slate-600 bg-slate-50 p-3 rounded-xl border border-slate-100 leading-relaxed font-medium">
                                        {{ $p->fasilitas }}
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    @endforeach
                </div>

                <!-- Step 3: Schedule & Location -->
                <div class="clean-card p-6 sm:p-8 rounded-3xl space-y-6 bg-white border border-slate-200 shadow-sm">
                    <div class="flex items-center justify-between border-b border-slate-100 pb-4">
                        <div class="flex items-center gap-3">
                            <span class="w-7 h-7 rounded-xl bg-slate-900 text-white font-extrabold text-xs flex items-center justify-center shrink-0">3</span>
                            <div>
                                <h3 class="text-base font-extrabold text-slate-900">Tanggal, Waktu & Lokasi Sesi</h3>
                                <p class="text-[11px] text-slate-500 font-medium">Pilih jadwal waktu yang tepat dan informasikan alamat venue pemotretan.</p>
                            </div>
                        </div>
                        <span class="text-[11px] text-slate-500 font-medium hidden sm:inline-block">
                            <i class="ph-duotone ph-clock text-slate-400 mr-1"></i> Waktu lokal: <strong class="text-slate-800" x-text="getCurrentTime()"></strong> WIB
                        </span>
                    </div>

                    @if(isset($errors) && $errors->any())
                        <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-medium space-y-1">
                            <div class="font-bold flex items-center gap-1.5"><i class="ph-duotone ph-warning-circle text-rose-600"></i> Mohon periksa kembali jadwal pemotretan:</div>
                            <ul class="list-disc list-inside text-[11px] text-rose-700 pl-1">
                                @foreach($errors->all() as $err)
                                    <li>{{ $err }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <!-- Tanggal Pemotretan -->
                        <div>
                            <label class="block text-slate-700 font-bold mb-2 text-xs">Tanggal Pemotretan <span class="text-rose-500">*</span></label>
                            <input type="date" name="tanggal" required 
                                x-model="tanggal" 
                                @change="fetchBookedSlots()"
                                min="{{ date('Y-m-d') }}"
                                class="w-full px-4 py-3 rounded-xl bg-slate-50 border border-slate-200 text-slate-900 font-medium focus:border-slate-900 focus:bg-white focus:outline-none transition-colors">
                            <p class="text-[10px] text-slate-400 mt-1.5 flex items-center gap-1">
                                <i class="ph-duotone ph-calendar-check text-slate-500"></i> Tanggal lampau otomatis dinonaktifkan.
                            </p>
                        </div>

                        <!-- Waktu / Jam Sesi -->
                        <div>
                            <label class="block text-slate-700 font-bold mb-2 text-xs">Waktu / Jam Sesi <span class="text-rose-500">*</span></label>
                            <input type="time" name="waktu" required
                                x-model="waktu"
                                :min="getMinTime()"
                                class="w-full px-4 py-3 rounded-xl bg-slate-50 border text-slate-900 font-bold focus:border-slate-900 focus:bg-white focus:outline-none transition-colors"
                                :class="(isPastTime(waktu) || isBooked(waktu)) ? 'border-rose-300 bg-rose-50 text-rose-900' : 'border-slate-200'">
                            
                            <!-- Real-time warning if past time is chosen for today -->
                            <div x-show="isPastTime(waktu)" x-cloak class="mt-2 p-2.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-[11px] font-medium flex items-center gap-1.5">
                                <i class="ph-duotone ph-warning-circle text-rose-600"></i>
                                <span>Jam sesi sudah terlewat untuk hari ini. Silakan pilih jam setelah <strong x-text="getCurrentTime()"></strong>.</span>
                            </div>

                            <!-- Real-time warning if slot is booked / clash -->
                            <div x-show="!isPastTime(waktu) && isBooked(waktu)" x-cloak class="mt-2 p-2.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-[11px] font-medium flex items-center gap-1.5">
                                <i class="ph-duotone ph-warning-circle text-rose-600"></i>
                                <span>Seluruh tim fotografer (<strong x-text="maxTeams"></strong> Tim) pada jam <strong x-text="waktu"></strong> sudah penuh. Silakan pilih jam lain.</span>
                            </div>

                            <!-- Remaining team info when partial quota taken -->
                            <div x-show="waktu && !isPastTime(waktu) && !isBooked(waktu) && remainingTeams(waktu) < maxTeams" x-cloak class="mt-2 p-2.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-medium flex items-center gap-1.5">
                                <i class="ph-duotone ph-users-three text-amber-600"></i>
                                <span>Sisa <strong x-text="remainingTeams(waktu)"></strong> dari <strong x-text="maxTeams"></strong> tim tersedia pada jam <strong x-text="waktu"></strong> WIB.</span>
                            </div>
                        </div>

                        <!-- Quick Slot Selector Pills -->
                        <div class="md:col-span-2 bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-3">
                            <div class="flex items-center justify-between text-[11px] flex-wrap gap-2">
                                <span class="font-extrabold text-slate-800 flex items-center gap-1.5">
                                    <i class="ph-duotone ph-lightning text-amber-500 text-sm"></i>
                                    <span>Pilihan Cepat Jam Sesi Populer:</span>
                                    <span x-show="isLoadingSlots" x-cloak class="text-[10px] text-slate-500 font-normal flex items-center gap-1">
                                        <i class="ph-duotone ph-spinner animate-spin"></i> Mengecek ketersediaan...
                                    </span>
                                </span>
                                <div class="flex items-center gap-3 text-[10px] text-slate-500 font-semibold">
                                    <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-emerald-500 inline-block"></span> Tersedia</span>
                                    <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-amber-500 inline-block"></span> Terbatas</span>
                                    <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-rose-500 inline-block"></span> Penuh (<span x-text="maxTeams"></span> Tim)</span>
                                </div>
                            </div>

                            <div class="flex flex-wrap gap-2">
                                <template x-for="slot in popularSlots" :key="slot">
                                    <button type="button" 
                                        @click="if(!isPastTime(slot) && !isBooked(slot)) waktu = slot"
                                        :disabled="isPastTime(slot) || isBooked(slot)"
                                        class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all flex items-center gap-1.5 border"
                                        :class="{
                                            'bg-slate-900 text-white border-slate-900 shadow-sm': waktu === slot && !isPastTime(slot) && !isBooked(slot),
                                            'bg-white text-slate-700 border-slate-200 hover:border-slate-900 hover:bg-slate-100': waktu !== slot && !isPastTime(slot) && !isBooked(slot),
                                            'bg-slate-100 text-slate-300 border-slate-200 line-through cursor-not-allowed opacity-60': isPastTime(slot),
                                            'bg-rose-50 text-rose-500 border-rose-200 line-through cursor-not-allowed opacity-80': isBooked(slot) && !isPastTime(slot)
                                        }">
                                        <span x-text="slot"></span>
                                        <span x-show="isPastTime(slot)" class="text-[9px] font-normal no-underline text-slate-400">(lewat)</span>
                                        <span x-show="!isPastTime(slot) && !isBooked(slot) && remainingTeams(slot) < maxTeams"
                                              class="text-[9px] font-extrabold no-underline px-1.5 py-0.5 rounded-md"
                                              :class="waktu === slot ? 'bg-amber-400 text-slate-950' : 'bg-amber-100 text-amber-800'">
                                            Sisa <span x-text="remainingTeams(slot)"></span> Tim
                                        </span>
                                        <span x-show="isBooked(slot) && !isPastTime(slot)" class="text-[9px] font-bold no-underline text-rose-600 flex items-center gap-0.5">
                                            <i class="ph-duotone ph-lock-key text-[10px]"></i> (Penuh)
                                        </span>
                                    </button>
                                </template>
                            </div>

                            <!-- Booked Ranges Info Box -->
                            <template x-if="bookedRanges && bookedRanges.length > 0">
                                <div class="p-3 bg-white rounded-xl border border-slate-200 text-xs space-y-1.5 mt-2">
                                    <div class="flex items-center justify-between gap-2 font-bold text-slate-800 text-[11px]">
                                        <span class="flex items-center gap-1.5">
                                            <i class="ph-duotone ph-users-three text-amber-600 text-sm"></i>
                                            <span>Jadwal Tim Aktif pada Tanggal Ini:</span>
                                        </span>
                                        <span class="text-[10px] text-slate-500 font-semibold">Kapasitas: <span x-text="maxTeams"></span> Tim Paralel</span>
                                    </div>
                                    <div class="flex flex-wrap gap-2 pt-1">
                                        <template x-for="range in bookedRanges" :key="range.booking_id">
                                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-50 border border-slate-200 text-[11px] font-bold text-slate-800">
                                                <i class="ph-duotone ph-clock text-amber-600"></i>
                                                <span x-text="range.start + ' - ' + range.end + ' WIB'"></span>
                                                <span class="px-1.5 py-0.5 rounded bg-slate-900 text-white text-[9px]" x-text="range.tim"></span>
                                                <span class="text-[10px] text-slate-500 font-medium" x-text="'(' + range.jenis_lokasi + ' • ' + range.layanan + ')'"></span>
                                            </span>
                                        </template>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <!-- Jenis Lokasi: Indoor / Outdoor -->
                        <div class="md:col-span-2 space-y-2.5">
                            <label class="block text-slate-700 font-bold text-xs">Jenis Lokasi Pemotretan <span class="text-rose-500">*</span></label>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label @click="selectJenisLokasi('Indoor')"
                                       class="p-4 rounded-2xl border cursor-pointer flex items-center gap-3.5 transition-all hover:border-slate-400"
                                       :class="jenisLokasi === 'Indoor' ? 'border-slate-900 ring-2 ring-slate-900 ring-offset-1 bg-slate-50' : 'border-slate-200 bg-white'">
                                    <input type="radio" name="jenis_lokasi" value="Indoor" x-model="jenisLokasi" class="sr-only">
                                    <div class="w-10 h-10 rounded-xl flex items-center justify-center text-lg shrink-0"
                                         :class="jenisLokasi === 'Indoor' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600'">
                                        <i class="ph-duotone ph-house-line"></i>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="font-extrabold text-slate-900 text-xs flex items-center justify-between">
                                            <span>Indoor (Studio)</span>
                                            <i x-show="jenisLokasi === 'Indoor'" class="ph-duotone ph-check-circle text-emerald-600 text-sm"></i>
                                        </div>
                                        <p class="text-[11px] text-slate-500 font-medium mt-0.5">Sesi di dalam ruangan / Studio RanggaMotret.</p>
                                    </div>
                                </label>

                                <label @click="selectJenisLokasi('Outdoor')"
                                       class="p-4 rounded-2xl border cursor-pointer flex items-center gap-3.5 transition-all hover:border-slate-400"
                                       :class="jenisLokasi === 'Outdoor' ? 'border-slate-900 ring-2 ring-slate-900 ring-offset-1 bg-slate-50' : 'border-slate-200 bg-white'">
                                    <input type="radio" name="jenis_lokasi" value="Outdoor" x-model="jenisLokasi" class="sr-only">
                                    <div class="w-10 h-10 rounded-xl flex items-center justify-center text-lg shrink-0"
                                         :class="jenisLokasi === 'Outdoor' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600'">
                                        <i class="ph-duotone ph-sun-horizon"></i>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="font-extrabold text-slate-900 text-xs flex items-center justify-between">
                                            <span>Outdoor (Venue / Lokasi Klien)</span>
                                            <i x-show="jenisLokasi === 'Outdoor'" class="ph-duotone ph-check-circle text-emerald-600 text-sm"></i>
                                        </div>
                                        <p class="text-[11px] text-slate-500 font-medium mt-0.5">Sesi luar ruangan, taman, gedung, atau lokasi pilihan Anda.</p>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <!-- Venue Location -->
                        <div class="md:col-span-2">
                            <label class="block text-slate-700 font-bold mb-2 text-xs">Alamat Lokasi Pemotretan / Venue <span class="text-rose-500">*</span></label>
                            <input type="text" name="lokasi" required x-model="lokasi" placeholder="Nama Gedung / Hotel / Rumah / Alamat Lengkap Venue..."
                                class="w-full px-4 py-3 rounded-xl bg-slate-50 border border-slate-200 text-slate-900 font-medium placeholder-slate-400 focus:border-slate-900 focus:bg-white focus:outline-none transition-colors">
                        </div>

                        <!-- Special Request Notes -->
                        <div class="md:col-span-2">
                            <label class="block text-slate-700 font-bold mb-2 text-xs">Kebutuhan Khusus / Catatan Tema (Opsional)</label>
                            <textarea name="kebutuhan_khusus" rows="3" placeholder="Misal: Tema Adat Sunda Modern, Butuh cetak foto kanvas ukuran 60x90, atau permintaan dress code fotografer..."
                                class="w-full px-4 py-3 rounded-xl bg-slate-50 border border-slate-200 text-slate-900 font-medium placeholder-slate-400 focus:border-slate-900 focus:bg-white focus:outline-none transition-colors leading-relaxed"></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RIGHT COLUMN: Sticky Live Order Summary Sidebar (4 Cols) -->
            <div class="lg:col-span-4 lg:sticky lg:top-24 space-y-6">
                <div class="clean-card p-6 sm:p-7 rounded-3xl border border-slate-200 bg-white shadow-xl space-y-6">
                    <div class="border-b border-slate-100 pb-4">
                        <h3 class="text-lg font-black text-slate-900 mt-0.5">Ringkasan Pemesanan</h3>
                    </div>

                    <!-- Dynamic Service & Package Badge -->
                    <div class="space-y-3">
                        <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="text-[10px] font-bold text-slate-500 uppercase tracking-wider" x-text="getCurrentLayanan()?.kategori"></span>
                                <span class="px-2 py-0.5 rounded bg-slate-200 text-slate-800 text-[10px] font-extrabold">Aktif</span>
                            </div>
                            <div class="font-black text-slate-900 text-base" x-text="getCurrentLayanan()?.nama"></div>
                            
                            <div class="pt-2 border-t border-slate-200 flex justify-between items-center text-xs">
                                <span class="text-slate-600 font-semibold" x-text="'Paket ' + (getCurrentPaket()?.nama_paket || '-')"></span>
                                <span class="font-black text-slate-900 text-sm" x-text="getCurrentPaket()?.harga_formatted || 'Rp 0'"></span>
                            </div>
                        </div>

                        <!-- Schedule Mini Chip -->
                        <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 space-y-1 text-xs font-semibold text-slate-700">
                            <div class="flex items-center justify-between text-[11px]">
                                <span class="text-slate-500"><i class="ph-duotone ph-calendar-blank mr-1"></i> Jadwal:</span>
                                <span class="font-bold text-slate-900" x-text="tanggal"></span>
                            </div>
                            <div class="flex items-center justify-between text-[11px]">
                                <span class="text-slate-500"><i class="ph-duotone ph-clock mr-1"></i> Jam:</span>
                                <span class="font-bold text-slate-900" x-text="waktu ? waktu + ' WIB' : 'Belum dipilih'"></span>
                            </div>
                            <div class="flex items-center justify-between text-[11px]">
                                <span class="text-slate-500"><i class="ph-duotone ph-map-pin mr-1"></i> Tipe Lokasi:</span>
                                <span class="font-bold text-slate-900" x-text="jenisLokasi === 'Indoor' ? 'Indoor (Studio)' : 'Outdoor (Venue)'"></span>
                            </div>
                            <div class="flex items-center justify-between text-[11px]">
                                <span class="text-slate-500"><i class="ph-duotone ph-users mr-1"></i> Kru Foto:</span>
                                <span class="font-bold text-slate-900" x-text="(getCurrentPaket()?.jumlah_fotografer || 1) + ' Fotografer'"></span>
                            </div>
                        </div>
                    </div>

                    <!-- Price Calculation Total -->
                    <div class="pt-2 border-t border-slate-100 space-y-2">
                        <div class="flex items-baseline justify-between">
                            <span class="text-xs font-bold text-slate-500">Estimasi Total Tagihan:</span>
                            <span class="text-2xl font-black text-slate-900" x-text="getCurrentPaket()?.harga_formatted || 'Rp 0'"></span>
                        </div>
                        <p class="text-[10px] text-slate-400 font-medium">Pembayaran akan diselesaikan melalui Midtrans Snap</p>
                    </div>

                    <!-- Primary Submit Button -->
                    <button type="submit" 
                        :disabled="isPastTime(waktu) || isBooked(waktu)"
                        class="w-full py-4 rounded-2xl font-black text-xs uppercase tracking-wider shadow-xl transition-all flex items-center justify-center gap-2"
                        :class="(isPastTime(waktu) || isBooked(waktu)) ? 'bg-slate-200 text-slate-400 border border-slate-300 cursor-not-allowed shadow-none' : 'btn-dark shadow-slate-900/20 hover:scale-[1.02] active:scale-95'">
                        <i class="ph-duotone ph-warning-circle text-rose-500" x-show="isBooked(waktu) && !isPastTime(waktu)"></i>
                        <i class="ph-duotone ph-lock-key" x-show="!isPastTime(waktu) && !isBooked(waktu)"></i>
                        <span x-text="isPastTime(waktu) ? 'Pilih Jam Sesi yang Belum Terlewat' : (isBooked(waktu) ? 'Jadwal Bentrok — Pilih Jam Lain' : 'Buat Reservasi Fotografi')"></span>
                    </button>

                    <!-- Trust Guarantees -->
                    <div class="space-y-2 text-[11px] text-slate-500 font-medium pt-2 border-t border-slate-100">
                        <div class="flex items-center gap-2">
                            <i class="ph-duotone ph-check-circle text-emerald-600"></i>
                            <span>Konfirmasi Cepat Owner 1x24 Jam</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <i class="ph-duotone ph-check-circle text-emerald-600"></i>
                            <span>Bebas Reschedule Jadwal (Maks. H-7)</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <i class="ph-duotone ph-shield-check text-slate-700"></i>
                            <span>Enkripsi Transaksi Midtrans Resmi</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection
