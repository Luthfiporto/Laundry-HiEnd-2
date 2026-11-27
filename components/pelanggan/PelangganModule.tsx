'use client';

import { useMemo, useState } from 'react';
import {
  Search,
  Truck,
  CheckCircle2,
  PackageCheck,
  AlertCircle,
  Clock,
  MapPin,
  Calendar,
  ArrowRight,
  Receipt,
} from 'lucide-react';
import {
  LaundryOrder,
  LogisticsType,
  ServiceType,
} from '@/types/laundry';
import {
  formatDateTime,
  formatRupiah,
  formatWeight,
  getTodayDateInput,
  SERVICE_CONFIG,
  validatePhoneInput,
} from '@/lib/laundry-constants';
import { ServiceBadge, StatusBadge } from '../ui/Badges';
import { OrderTimeline } from '../ui/OrderTimeline';
import { ProofImage } from '../ui/ProofImage';

type PelangganTab = 'lacak' | 'antar_jemput' | 'konfirmasi';

interface PelangganModuleProps {
  orders: LaundryOrder[];
  onCreatePickupOrder: (payload: {
    customerName: string;
    customerPhone: string;
    serviceType: ServiceType;
    date: string;
    time: string;
    address: string;
    notes: string;
  }) => LaundryOrder;
  onRequestDelivery: (payload: {
    orderId: string;
    date: string;
    time: string;
    address: string;
    notes: string;
  }) => void;
  onConfirmReceived: (orderId: string) => void;
  onOpenNota: (order: LaundryOrder) => void;
  onRequestConfirm: (opts: {
    title: string;
    description: string;
    confirmLabel: string;
    variant?: 'primary' | 'danger' | 'success';
    onConfirm: () => void;
  }) => void;
}

const PROGRESS_STEPS = [
  { key: 'masuk', label: 'Masuk / Jemput' },
  { key: 'ditimbang', label: 'Ditimbang' },
  { key: 'cuci', label: 'Dicuci' },
  { key: 'setrika', label: 'Disetrika' },
  { key: 'siap', label: 'Siap / Antar' },
  { key: 'selesai', label: 'Selesai' },
];

function getProgressStepIndex(order: LaundryOrder): number {
  switch (order.status) {
    case 'Menunggu Penjemputan':
    case 'Sedang Dijemput':
    case 'Tiba di Gerai (Siap Ditimbang)':
      return 0;
    case 'Kurir Ditetapkan':
      return order.logisticsTask?.type === 'pickup' ? 0 : 4;
    case 'Ditimbang':
      return 1;
    case 'Sedang Dicuci':
      return 2;
    case 'Sedang Disetrika':
      return 3;
    case 'Siap Diambil/Diantar':
    case 'Menunggu Penugasan Kurir':
    case 'Sedang Diantar':
    case 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)':
      return 4;
    case 'Diterima Pelanggan / Selesai':
    case 'Selesai (Terkonfirmasi Otomatis)':
      return 5;
    default:
      return 0;
  }
}

export function PelangganModule({
  orders,
  onCreatePickupOrder,
  onRequestDelivery,
  onConfirmReceived,
  onOpenNota,
  onRequestConfirm,
}: PelangganModuleProps) {
  const [activeTab, setActiveTab] = useState<PelangganTab>('lacak');

  // UC-04 Search state (pre-filled with INV-2026-001 or empty? Let's show clean search with INV-2026-001 loaded on click or initial empty? Having INV-2026-001 or empty—let's start empty or with INV-2026-001? Wait: prompt says "Input pencarian berdasarkan Nomor Nota atau Nomor HP (berikan tombol klik cepat nomor nota dummy di bawah kolom cari untuk memudahkan pengujian). Jika tidak ditemukan, tampilkan pesan 'Data pesanan tidak ditemukan' dengan rapi." Starting with 'INV-2026-001' already searched OR empty? Starting empty makes the quick-click buttons super intuitive, OR starting with 'INV-2026-001' shows rich UI immediately. Actually, let's pre-fill searchInput with 'INV-2026-001' and activeSearchQuery with 'INV-2026-001' so initial view immediately demonstrates the progress bar, AND clicking any quick button or typing a nonexistent ID demonstrates both found & not-found states!)
  const [searchInput, setSearchInput] = useState('INV-2026-001');
  const [submittedQuery, setSubmittedQuery] = useState('INV-2026-001');

  // UC-05 Pickup / Delivery form state
  const [logisticsType, setLogisticsType] = useState<LogisticsType>('pickup');
  const [selectedDeliveryOrderId, setSelectedDeliveryOrderId] = useState('');
  const [pickupName, setPickupName] = useState('');
  const [pickupPhone, setPickupPhone] = useState('');
  const [pickupService, setPickupService] = useState<ServiceType>('Express');
  const [scheduleDate, setScheduleDate] = useState(getTodayDateInput());
  const [scheduleTime, setScheduleTime] = useState('14:00');
  const [address, setAddress] = useState('');
  const [notes, setNotes] = useState('');
  const [touched, setTouched] = useState<Record<string, boolean>>({});

  // Orders eligible for delivery request (Siap Diambil/Diantar)
  const eligibleDeliveryOrders = useMemo(
    () => orders.filter((o) => o.status === 'Siap Diambil/Diantar'),
    [orders]
  );

  // Orders waiting for customer confirmation (UC-07)
  const awaitingConfirmationOrders = useMemo(
    () =>
      orders.filter(
        (o) => o.status === 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)'
      ),
    [orders]
  );

  const completedOrders = useMemo(
    () =>
      orders.filter(
        (o) =>
          o.status === 'Diterima Pelanggan / Selesai' ||
          o.status === 'Selesai (Terkonfirmasi Otomatis)'
      ),
    [orders]
  );

  // Search results for UC-04
  const matchedOrders = useMemo(() => {
    const q = submittedQuery.trim().toLowerCase();
    if (!q) return [];
    return orders.filter(
      (o) =>
        o.id.toLowerCase() === q ||
        o.id.toLowerCase().includes(q) ||
        o.customerPhone === q ||
        o.customerPhone.includes(q)
    );
  }, [orders, submittedQuery]);

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setSubmittedQuery(searchInput.trim());
  };

  const handleQuickLookup = (notaId: string) => {
    setSearchInput(notaId);
    setSubmittedQuery(notaId);
  };

  // Validation for UC-05
  const nameError =
    logisticsType === 'pickup' && pickupName.trim().length < 2
      ? 'Nama lengkap wajib diisi (minimal 2 karakter).'
      : null;
  const phoneError =
    logisticsType === 'pickup' ? validatePhoneInput(pickupPhone) : null;
  const deliveryOrderError =
    logisticsType === 'delivery' && !selectedDeliveryOrderId
      ? 'Pilih nomor nota cucian yang siap diantar.'
      : null;
  const dateError = !scheduleDate ? 'Tanggal jadwal wajib dipilih.' : null;
  const timeError = !scheduleTime ? 'Jam jadwal wajib diisi.' : null;
  const addressError =
    address.trim().length < 8
      ? 'Alamat lengkap wajib diisi (minimal 8 karakter).'
      : null;

  const isLogisticsFormValid =
    !nameError &&
    !phoneError &&
    !deliveryOrderError &&
    !dateError &&
    !timeError &&
    !addressError;

  const handleLogisticsSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setTouched({
      name: true,
      phone: true,
      deliveryOrder: true,
      date: true,
      time: true,
      address: true,
    });
    if (!isLogisticsFormValid) return;

    if (logisticsType === 'pickup') {
      onRequestConfirm({
        title: 'Kirim Permintaan Penjemputan?',
        description: `Kurir akan dijadwalkan menjemput cucian kotor atas nama ${pickupName.trim()} pada ${scheduleDate} pukul ${scheduleTime}. Berat & biaya akan ditimbang setelah tiba di gerai.`,
        confirmLabel: 'Ya, Pesan Jemput',
        variant: 'primary',
        onConfirm: () => {
          const created = onCreatePickupOrder({
            customerName: pickupName.trim(),
            customerPhone: pickupPhone.trim(),
            serviceType: pickupService,
            date: scheduleDate,
            time: scheduleTime,
            address: address.trim(),
            notes: notes.trim(),
          });
          setPickupName('');
          setPickupPhone('');
          setAddress('');
          setNotes('');
          setTouched({});
          setSearchInput(created.id);
          setSubmittedQuery(created.id);
          setActiveTab('lacak');
        },
      });
    } else {
      onRequestConfirm({
        title: 'Kirim Permintaan Pengantaran?',
        description: `Pesanan ${selectedDeliveryOrderId} akan dijadwalkan untuk diantar ke ${address.trim()} pada ${scheduleDate} pukul ${scheduleTime}.`,
        confirmLabel: 'Ya, Jadwalkan Antar',
        variant: 'primary',
        onConfirm: () => {
          onRequestDelivery({
            orderId: selectedDeliveryOrderId,
            date: scheduleDate,
            time: scheduleTime,
            address: address.trim(),
            notes: notes.trim(),
          });
          setSearchInput(selectedDeliveryOrderId);
          setSubmittedQuery(selectedDeliveryOrderId);
          setSelectedDeliveryOrderId('');
          setAddress('');
          setNotes('');
          setTouched({});
          setActiveTab('lacak');
        },
      });
    }
  };

  return (
    <div className="space-y-6">
      {/* Sub-navigation Tabs */}
      <div className="overflow-x-auto border-b border-slate-200">
        <nav className="flex min-w-max gap-1" aria-label="Menu Pelanggan">
          <button
            type="button"
            onClick={() => setActiveTab('lacak')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'lacak'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <Search className="h-4 w-4 shrink-0" />
            <span>Lacak Status Pesanan</span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('antar_jemput')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'antar_jemput'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <Truck className="h-4 w-4 shrink-0" />
            <span>Jadwal Antar-Jemput</span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('konfirmasi')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'konfirmasi'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <PackageCheck className="h-4 w-4 shrink-0" />
            <span>Konfirmasi Serah Terima</span>
            {awaitingConfirmationOrders.length > 0 && (
              <span className="rounded-md bg-emerald-100 px-1.5 py-0.5 font-mono text-xs font-bold text-emerald-800 tabular-nums">
                {awaitingConfirmationOrders.length}
              </span>
            )}
          </button>
        </nav>
      </div>

      {/* TAB 1: LACAK STATUS PESANAN (UC-04) */}
      {activeTab === 'lacak' && (
        <div className="space-y-6">
          <div className="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
            <h2 className="text-lg font-semibold text-slate-900">
              Portal Lacak Status Cucian
            </h2>
            <p className="mt-1 text-xs text-slate-500">
              Masukkan Nomor Nota (contoh: INV-2026-001) atau Nomor WhatsApp yang
              terdaftar.
            </p>

            <form
              onSubmit={handleSearchSubmit}
              className="mt-4 flex flex-col gap-2.5 sm:flex-row"
            >
              <div className="relative flex-1">
                <Search className="pointer-events-none absolute top-1/2 left-3.5 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <input
                  type="text"
                  value={searchInput}
                  onChange={(e) => setSearchInput(e.target.value)}
                  placeholder="Ketik Nomor Nota atau Nomor HP..."
                  className="min-h-[46px] w-full rounded-xl border border-slate-200 bg-slate-50/50 py-2.5 pr-4 pl-10 font-mono text-sm text-slate-900 placeholder:font-sans placeholder:text-slate-400 focus:border-blue-600 focus:bg-white focus:outline-none"
                />
              </div>
              <button
                type="submit"
                className="inline-flex min-h-[46px] items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-blue-700"
              >
                <Search className="h-4 w-4" />
                <span>Lacak Pesanan</span>
              </button>
            </form>

            {/* Quick Dummy Nota Buttons */}
            <div className="mt-3.5 flex flex-wrap items-center gap-2">
              <span className="text-xs text-slate-500">Coba cepat:</span>
              {orders.slice(0, 6).map((o) => {
                const active = submittedQuery.toUpperCase() === o.id.toUpperCase();
                return (
                  <button
                    key={o.id}
                    type="button"
                    onClick={() => handleQuickLookup(o.id)}
                    className={`min-h-[34px] rounded-lg border px-2.5 py-1 font-mono text-xs font-medium tabular-nums transition-colors ${
                      active
                        ? 'border-blue-600 bg-blue-50 text-blue-700'
                        : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50 hover:text-slate-900'
                    }`}
                  >
                    {o.id}
                  </button>
                );
              })}
            </div>
          </div>

          {/* Search Results */}
          {!submittedQuery.trim() ? (
            <div className="rounded-xl border border-slate-200 bg-white p-10 text-center">
              <Search className="mx-auto h-8 w-8 text-slate-300" />
              <p className="mt-2 text-sm font-semibold text-slate-800">
                Masukkan Nomor Nota atau Nomor HP
              </p>
              <p className="mt-1 text-xs text-slate-500">
                Atau pilih salah satu nomor nota cepat di atas untuk melihat detail
                progres cucian.
              </p>
            </div>
          ) : matchedOrders.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-white p-10 text-center">
              <AlertCircle className="mx-auto h-9 w-9 text-slate-400" />
              <p className="mt-3 text-base font-semibold text-slate-900">
                Data pesanan tidak ditemukan
              </p>
              <p className="mt-1 text-xs text-slate-500">
                Tidak ada pesanan dengan Nomor Nota atau Nomor HP &quot;{submittedQuery}
                &quot;. Periksa kembali penulisan Anda.
              </p>
            </div>
          ) : (
            <div className="space-y-5">
              {matchedOrders.map((order) => {
                const currentStep = getProgressStepIndex(order);
                return (
                  <article
                    key={order.id}
                    className="rounded-xl border border-slate-200 bg-white p-5 sm:p-6 space-y-6"
                  >
                    {/* Header Info */}
                    <div className="flex flex-col gap-3 border-b border-slate-100 pb-4 sm:flex-row sm:items-start sm:justify-between">
                      <div>
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-mono text-lg font-bold text-slate-900 tabular-nums">
                            {order.id}
                          </span>
                          <ServiceBadge serviceType={order.serviceType} showEstimate />
                        </div>
                        <p className="mt-1 text-sm text-slate-700">
                          <span className="font-semibold">{order.customerName}</span>
                          <span className="mx-2 text-slate-300">·</span>
                          <span className="font-mono text-xs text-slate-500 tabular-nums">
                            WA: {order.customerPhone}
                          </span>
                        </p>
                      </div>

                      <div className="flex flex-col items-start gap-1.5 sm:items-end">
                        <StatusBadge status={order.status} />
                        <p className="font-mono text-[11px] text-slate-500 tabular-nums">
                          Pembaruan: {formatDateTime(order.updatedAt)}
                        </p>
                      </div>
                    </div>

                    {/* Progress Stepper Bar */}
                    <div>
                      <p className="mb-3 text-xs font-semibold text-slate-700">
                        Progres Tahapan Laundry
                      </p>
                      <div className="grid grid-cols-3 gap-2 sm:grid-cols-6">
                        {PROGRESS_STEPS.map((step, idx) => {
                          const done = idx < currentStep;
                          const active = idx === currentStep;
                          return (
                            <div key={step.key} className="space-y-1.5">
                              <div
                                className={`h-2 w-full rounded-full transition-colors ${
                                  done
                                    ? 'bg-emerald-500'
                                    : active
                                      ? 'bg-blue-600'
                                      : 'bg-slate-100'
                                }`}
                              />
                              <p
                                className={`text-[11px] leading-tight ${
                                  active
                                    ? 'font-semibold text-blue-700'
                                    : done
                                      ? 'font-medium text-emerald-700'
                                      : 'text-slate-400'
                                }`}
                              >
                                {step.label}
                              </p>
                            </div>
                          );
                        })}
                      </div>
                    </div>

                    {/* Rincian Biaya & Estimasi */}
                    <div className="grid grid-cols-2 gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 sm:grid-cols-4">
                      <div>
                        <span className="text-xs text-slate-500">Berat Pakaian</span>
                        <p className="mt-1 font-mono text-sm font-semibold text-slate-900 tabular-nums">
                          {formatWeight(order.weightKg)}
                        </p>
                      </div>
                      <div>
                        <span className="text-xs text-slate-500">Total Biaya</span>
                        <p className="mt-1 font-mono text-sm font-bold text-blue-700 tabular-nums">
                          {formatRupiah(order.totalCost)}
                        </p>
                      </div>
                      <div>
                        <span className="text-xs text-slate-500">Pembayaran</span>
                        <p className="mt-1 text-sm font-semibold text-slate-900">
                          {order.paymentMethod ?? 'Belum Ditentukan'}
                        </p>
                      </div>
                      <div>
                        <span className="text-xs text-slate-500">Estimasi Selesai</span>
                        <p className="mt-1 font-mono text-xs font-semibold text-slate-800 tabular-nums">
                          {order.estimatedFinishAt
                            ? formatDateTime(order.estimatedFinishAt)
                            : 'Menunggu ditimbang'}
                        </p>
                      </div>
                    </div>

                    {/* UC-07 Inline Banner if waiting customer confirmation */}
                    {order.status ===
                      'Selesai Diantar (Menunggu Konfirmasi Pelanggan)' && (
                      <div className="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4 sm:p-5">
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center">
                          {order.logisticsTask?.proofPhotoUrl && (
                            <div className="w-full sm:w-44 sm:shrink-0">
                              <ProofImage
                                src={order.logisticsTask.proofPhotoUrl}
                                alt={`Bukti pengantaran ${order.id}`}
                                className="h-32 w-full object-cover"
                              />
                            </div>
                          )}
                          <div className="flex-1 space-y-2">
                            <p className="text-sm font-semibold text-emerald-950">
                              Cucian Sudah Tiba di Tujuan
                            </p>
                            <p className="text-xs text-emerald-900/80">
                              Diantar oleh Kurir{' '}
                              <span className="font-semibold">
                                {order.logisticsTask?.courierName ?? '-'}
                              </span>{' '}
                              pada{' '}
                              <span className="font-mono tabular-nums">
                                {formatDateTime(order.logisticsTask?.completedAt)}
                              </span>
                              . Periksa foto bukti dan konfirmasi penerimaan Anda.
                            </p>
                            <button
                              type="button"
                              onClick={() =>
                                onRequestConfirm({
                                  title: 'Konfirmasi Cucian Diterima?',
                                  description: `Dengan menekan tombol ini, pesanan ${order.id} dinyatakan telah diterima dengan baik dan selesai secara final.`,
                                  confirmLabel: 'Ya, Cucian Diterima',
                                  variant: 'success',
                                  onConfirm: () => onConfirmReceived(order.id),
                                })
                              }
                              className="inline-flex min-h-[44px] items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                            >
                              <CheckCircle2 className="h-4 w-4" />
                              <span>Konfirmasi Cucian Diterima</span>
                            </button>
                          </div>
                        </div>
                      </div>
                    )}

                    {/* Shortcut to request delivery if Siap Diambil/Diantar */}
                    {order.status === 'Siap Diambil/Diantar' && (
                      <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-blue-200 bg-blue-50/60 p-4">
                        <div>
                          <p className="text-sm font-semibold text-blue-950">
                            Cucian Anda Sudah Selesai & Siap!
                          </p>
                          <p className="text-xs text-blue-800">
                            Anda dapat mengambil di gerai atau menjadwalkan kurir untuk
                            mengantar ke rumah.
                          </p>
                        </div>
                        <button
                          type="button"
                          onClick={() => {
                            setLogisticsType('delivery');
                            setSelectedDeliveryOrderId(order.id);
                            setActiveTab('antar_jemput');
                          }}
                          className="inline-flex min-h-[42px] items-center gap-1.5 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white hover:bg-blue-700"
                        >
                          <Truck className="h-4 w-4" />
                          <span>Pesan Kurir Antar</span>
                        </button>
                      </div>
                    )}

                    {/* Timeline & Nota Button */}
                    <div className="flex flex-col gap-4 border-t border-slate-100 pt-4 sm:flex-row sm:items-start sm:justify-between">
                      <div className="flex-1">
                        <OrderTimeline
                          events={order.timeline}
                          defaultExpanded
                          compactLimit={10}
                        />
                      </div>
                      <button
                        type="button"
                        onClick={() => onOpenNota(order)}
                        className="inline-flex min-h-[40px] shrink-0 items-center gap-1.5 self-start rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                      >
                        <Receipt className="h-3.5 w-3.5" />
                        <span>Nota Digital</span>
                      </button>
                    </div>
                  </article>
                );
              })}
            </div>
          )}
        </div>
      )}

      {/* TAB 2: FORM PERMINTAAN JADWAL ANTAR-JEMPUT (UC-05) */}
      {activeTab === 'antar_jemput' && (
        <div className="grid gap-6 lg:grid-cols-12">
          <form
            onSubmit={handleLogisticsSubmit}
            noValidate
            className="space-y-5 rounded-xl border border-slate-200 bg-white p-5 sm:p-6 lg:col-span-8"
          >
            <div className="border-b border-slate-100 pb-4">
              <h2 className="text-lg font-semibold text-slate-900">
                Permintaan Jadwal Antar-Jemput Kurir
              </h2>
              <p className="mt-1 text-xs text-slate-500">
                Pilih jemput cucian kotor baru atau pengantaran cucian yang sudah
                selesai dicuci.
              </p>
            </div>

            {/* Mode Switcher: Jemput vs Antar */}
            <div>
              <span className="block text-xs font-semibold text-slate-700">
                Jenis Permintaan Logistik
              </span>
              <div className="mt-2 grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                <button
                  type="button"
                  onClick={() => {
                    setLogisticsType('pickup');
                    setTouched({});
                  }}
                  className={`flex min-h-[52px] flex-col items-start rounded-xl border p-3.5 text-left transition-colors ${
                    logisticsType === 'pickup'
                      ? 'border-blue-600 bg-blue-50/70'
                      : 'border-slate-200 bg-white hover:bg-slate-50'
                  }`}
                >
                  <span className="text-sm font-semibold text-slate-900">
                    Jemput Cucian Kotor
                  </span>
                  <span className="mt-0.5 text-xs text-slate-500">
                    Buat pesanan baru · Ditimbang setelah tiba di gerai
                  </span>
                </button>

                <button
                  type="button"
                  onClick={() => {
                    setLogisticsType('delivery');
                    setTouched({});
                  }}
                  className={`flex min-h-[52px] flex-col items-start rounded-xl border p-3.5 text-left transition-colors ${
                    logisticsType === 'delivery'
                      ? 'border-blue-600 bg-blue-50/70'
                      : 'border-slate-200 bg-white hover:bg-slate-50'
                  }`}
                >
                  <span className="text-sm font-semibold text-slate-900">
                    Antar Cucian Selesai
                  </span>
                  <span className="mt-0.5 text-xs text-slate-500">
                    Pilih Nomor Nota yang berstatus Siap Diambil/Diantar
                  </span>
                </button>
              </div>
            </div>

            {logisticsType === 'pickup' ? (
              <>
                <div className="grid gap-4 sm:grid-cols-2">
                  <div>
                    <label
                      htmlFor="pickup-name"
                      className="block text-xs font-semibold text-slate-700"
                    >
                      Nama Pelanggan <span className="text-rose-600">*</span>
                    </label>
                    <input
                      id="pickup-name"
                      type="text"
                      value={pickupName}
                      onChange={(e) => {
                        setPickupName(e.target.value);
                        setTouched((p) => ({ ...p, name: true }));
                      }}
                      onBlur={() => setTouched((p) => ({ ...p, name: true }))}
                      placeholder="Contoh: Maya Putri"
                      className={`mt-1.5 min-h-[44px] w-full rounded-lg border px-3.5 py-2 text-sm text-slate-900 focus:outline-none ${
                        touched.name && nameError
                          ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500'
                          : 'border-slate-200 bg-white focus:border-blue-600'
                      }`}
                    />
                    {touched.name && nameError && (
                      <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600">
                        <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                        <span>{nameError}</span>
                      </p>
                    )}
                  </div>

                  <div>
                    <label
                      htmlFor="pickup-phone"
                      className="block text-xs font-semibold text-slate-700"
                    >
                      Nomor WhatsApp <span className="text-rose-600">*</span>
                    </label>
                    <input
                      id="pickup-phone"
                      type="tel"
                      inputMode="numeric"
                      value={pickupPhone}
                      onChange={(e) => {
                        setPickupPhone(e.target.value);
                        setTouched((p) => ({ ...p, phone: true }));
                      }}
                      onBlur={() => setTouched((p) => ({ ...p, phone: true }))}
                      placeholder="081234567890"
                      className={`mt-1.5 min-h-[44px] w-full rounded-lg border px-3.5 py-2 font-mono text-sm text-slate-900 tabular-nums focus:outline-none ${
                        touched.phone && phoneError
                          ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500'
                          : 'border-slate-200 bg-white focus:border-blue-600'
                      }`}
                    />
                    {touched.phone && phoneError && (
                      <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600">
                        <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                        <span>{phoneError}</span>
                      </p>
                    )}
                  </div>
                </div>

                <div>
                  <span className="block text-xs font-semibold text-slate-700">
                    Pilih Layanan Cuci
                  </span>
                  <div className="mt-2 grid grid-cols-3 gap-2">
                    {(['Kilat', 'Express', 'Reguler'] as ServiceType[]).map((svc) => (
                      <button
                        key={svc}
                        type="button"
                        onClick={() => setPickupService(svc)}
                        className={`flex flex-col items-start rounded-xl border p-3 text-left transition-colors ${
                          pickupService === svc
                            ? 'border-blue-600 bg-blue-50/60'
                            : 'border-slate-200 bg-white hover:bg-slate-50'
                        }`}
                      >
                        <ServiceBadge serviceType={svc} />
                        <span className="mt-1.5 font-mono text-xs font-semibold text-slate-800 tabular-nums">
                          {formatRupiah(SERVICE_CONFIG[svc].pricePerKg)}/kg
                        </span>
                      </button>
                    ))}
                  </div>
                </div>
              </>
            ) : (
              <div>
                <label
                  htmlFor="delivery-order-select"
                  className="block text-xs font-semibold text-slate-700"
                >
                  Pilih Nomor Nota Siap Antar <span className="text-rose-600">*</span>
                </label>
                <select
                  id="delivery-order-select"
                  value={selectedDeliveryOrderId}
                  onChange={(e) => {
                    setSelectedDeliveryOrderId(e.target.value);
                    setTouched((p) => ({ ...p, deliveryOrder: true }));
                  }}
                  className={`mt-1.5 min-h-[44px] w-full rounded-lg border bg-white px-3.5 py-2 text-sm text-slate-900 focus:outline-none ${
                    touched.deliveryOrder && deliveryOrderError
                      ? 'border-rose-300 focus:border-rose-500'
                      : 'border-slate-200 focus:border-blue-600'
                  }`}
                >
                  <option value="">-- Pilih Nomor Nota --</option>
                  {eligibleDeliveryOrders.map((o) => (
                    <option key={o.id} value={o.id}>
                      {o.id} — {o.customerName} ({o.serviceType} ·{' '}
                      {formatWeight(o.weightKg)})
                    </option>
                  ))}
                </select>
                {eligibleDeliveryOrders.length === 0 && (
                  <p className="mt-1.5 text-xs text-amber-700">
                    Saat ini belum ada pesanan berstatus &quot;Siap
                    Diambil/Diantar&quot;. Anda dapat memilih layanan Jemput Cucian
                    Kotor.
                  </p>
                )}
                {touched.deliveryOrder && deliveryOrderError && (
                  <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600">
                    <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                    <span>{deliveryOrderError}</span>
                  </p>
                )}
              </div>
            )}

            <div className="grid gap-4 sm:grid-cols-2">
              <div>
                <label
                  htmlFor="sched-date"
                  className="block text-xs font-semibold text-slate-700"
                >
                  Tanggal <span className="text-rose-600">*</span>
                </label>
                <input
                  id="sched-date"
                  type="date"
                  min={getTodayDateInput()}
                  value={scheduleDate}
                  onChange={(e) => {
                    setScheduleDate(e.target.value);
                    setTouched((p) => ({ ...p, date: true }));
                  }}
                  className="mt-1.5 min-h-[44px] w-full rounded-lg border border-slate-200 bg-white px-3.5 py-2 font-mono text-sm text-slate-900 focus:border-blue-600 focus:outline-none"
                />
                {touched.date && dateError && (
                  <p className="mt-1.5 text-xs font-medium text-rose-600">
                    {dateError}
                  </p>
                )}
              </div>

              <div>
                <label
                  htmlFor="sched-time"
                  className="block text-xs font-semibold text-slate-700"
                >
                  Jam Kedatangan <span className="text-rose-600">*</span>
                </label>
                <input
                  id="sched-time"
                  type="time"
                  value={scheduleTime}
                  onChange={(e) => {
                    setScheduleTime(e.target.value);
                    setTouched((p) => ({ ...p, time: true }));
                  }}
                  className="mt-1.5 min-h-[44px] w-full rounded-lg border border-slate-200 bg-white px-3.5 py-2 font-mono text-sm text-slate-900 focus:border-blue-600 focus:outline-none"
                />
                {touched.time && timeError && (
                  <p className="mt-1.5 text-xs font-medium text-rose-600">
                    {timeError}
                  </p>
                )}
              </div>
            </div>

            <div>
              <label
                htmlFor="sched-address"
                className="block text-xs font-semibold text-slate-700"
              >
                Alamat Lengkap <span className="text-rose-600">*</span>
              </label>
              <textarea
                id="sched-address"
                rows={3}
                value={address}
                onChange={(e) => {
                  setAddress(e.target.value);
                  setTouched((p) => ({ ...p, address: true }));
                }}
                onBlur={() => setTouched((p) => ({ ...p, address: true }))}
                placeholder="Nama jalan, nomor rumah/apartemen, patokan terdekat..."
                className={`mt-1.5 w-full rounded-lg border px-3.5 py-2.5 text-sm text-slate-900 focus:outline-none ${
                  touched.address && addressError
                    ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500'
                    : 'border-slate-200 bg-white focus:border-blue-600'
                }`}
              />
              {touched.address && addressError && (
                <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600">
                  <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                  <span>{addressError}</span>
                </p>
              )}
            </div>

            <div>
              <label
                htmlFor="sched-notes"
                className="block text-xs font-semibold text-slate-700"
              >
                Catatan untuk Kurir (Opsional)
              </label>
              <input
                id="sched-notes"
                type="text"
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
                placeholder="Contoh: Bel rumah rusak, telepon jika sudah di depan pagar"
                className="mt-1.5 min-h-[44px] w-full rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm text-slate-900 focus:border-blue-600 focus:outline-none"
              />
            </div>

            <button
              type="submit"
              disabled={!isLogisticsFormValid}
              className="inline-flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400"
            >
              <span>
                {logisticsType === 'pickup'
                  ? 'Ajukan Permintaan Penjemputan'
                  : 'Ajukan Permintaan Pengantaran'}
              </span>
              <ArrowRight className="h-4 w-4" />
            </button>
          </form>

          <aside className="space-y-4 rounded-xl border border-slate-200 bg-white p-5 sm:p-6 lg:col-span-4 lg:self-start">
            <h3 className="text-base font-semibold text-slate-900">
              Alur Layanan Antar-Jemput
            </h3>
            <ol className="space-y-3 text-xs leading-relaxed text-slate-600">
              <li className="flex gap-2.5">
                <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-blue-50 font-mono text-[11px] font-bold text-blue-700">
                  1
                </span>
                <span>
                  <strong className="text-slate-800">Penjemputan Awal:</strong>{' '}
                  Pesanan jemput cucian kotor berstatus{' '}
                  <em>&quot;Menunggu Penjemputan&quot;</em> dengan berat & biaya{' '}
                  <em>&quot;Belum Ditimbang&quot;</em>.
                </span>
              </li>
              <li className="flex gap-2.5">
                <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-blue-50 font-mono text-[11px] font-bold text-blue-700">
                  2
                </span>
                <span>
                  <strong className="text-slate-800">Penimbangan di Gerai:</strong>{' '}
                  Setelah kurir mengantar cucian ke gerai, kasir menimbang berat
                  aktual sehingga total tagihan tampil otomatis.
                </span>
              </li>
              <li className="flex gap-2.5">
                <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-blue-50 font-mono text-[11px] font-bold text-blue-700">
                  3
                </span>
                <span>
                  <strong className="text-slate-800">Bukti Pengantaran:</strong>{' '}
                  Saat cucian selesai diantar, kurir mengunggah foto bukti agar
                  Anda dapat mengonfirmasi penerimaan.
                </span>
              </li>
            </ol>
          </aside>
        </div>
      )}

      {/* TAB 3: KONFIRMASI SERAH TERIMA (UC-07) */}
      {activeTab === 'konfirmasi' && (
        <div className="space-y-6">
          <div className="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
            <h2 className="text-lg font-semibold text-slate-900">
              Menunggu Konfirmasi Penerimaan ({awaitingConfirmationOrders.length})
            </h2>
            <p className="mt-1 text-xs text-slate-500">
              Periksa foto bukti serah terima dari kurir sebelum menekan tombol
              konfirmasi.
            </p>

            {awaitingConfirmationOrders.length === 0 ? (
              <div className="py-10 text-center">
                <CheckCircle2 className="mx-auto h-8 w-8 text-slate-300" />
                <p className="mt-2 text-sm font-semibold text-slate-800">
                  Tidak ada cucian yang menunggu konfirmasi saat ini
                </p>
                <p className="mt-1 text-xs text-slate-500">
                  Pesanan yang baru selesai diantar kurir akan muncul di sini.
                </p>
              </div>
            ) : (
              <div className="mt-5 grid gap-5 md:grid-cols-2">
                {awaitingConfirmationOrders.map((order) => (
                  <article
                    key={order.id}
                    className="flex flex-col justify-between gap-4 rounded-xl border border-slate-200 p-4 sm:p-5"
                  >
                    <div className="space-y-3">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-mono text-base font-bold text-slate-900 tabular-nums">
                          {order.id}
                        </span>
                        <ServiceBadge serviceType={order.serviceType} />
                      </div>

                      <StatusBadge status={order.status} />

                      <ProofImage
                        src={order.logisticsTask?.proofPhotoUrl}
                        alt={`Foto bukti serah terima ${order.id}`}
                        className="h-48 w-full object-cover"
                      />

                      <div className="space-y-1 text-xs text-slate-600">
                        <p>
                          Pelanggan:{' '}
                          <span className="font-semibold text-slate-900">
                            {order.customerName}
                          </span>
                        </p>
                        <p>
                          Kurir Pengantar:{' '}
                          <span className="font-semibold text-slate-900">
                            {order.logisticsTask?.courierName ?? '-'}
                          </span>
                        </p>
                        <p className="inline-flex items-center gap-1.5 font-mono tabular-nums">
                          <Clock className="h-3.5 w-3.5 text-slate-400" />
                          Waktu Antar:{' '}
                          {formatDateTime(order.logisticsTask?.completedAt)}
                        </p>
                        {order.logisticsTask?.address && (
                          <p className="inline-flex items-start gap-1.5">
                            <MapPin className="mt-0.5 h-3.5 w-3.5 shrink-0 text-slate-400" />
                            <span>{order.logisticsTask.address}</span>
                          </p>
                        )}
                      </div>
                    </div>

                    <button
                      type="button"
                      onClick={() =>
                        onRequestConfirm({
                          title: 'Konfirmasi Cucian Diterima?',
                          description: `Pesanan ${order.id} (${order.customerName}) akan diselesaikan secara final dengan status "Diterima Pelanggan / Selesai".`,
                          confirmLabel: 'Konfirmasi Cucian Diterima',
                          variant: 'success',
                          onConfirm: () => onConfirmReceived(order.id),
                        })
                      }
                      className="inline-flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                    >
                      <CheckCircle2 className="h-4 w-4" />
                      <span>Konfirmasi Cucian Diterima</span>
                    </button>
                  </article>
                ))}
              </div>
            )}
          </div>

          {completedOrders.length > 0 && (
            <div className="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
              <h3 className="text-base font-semibold text-slate-900">
                Riwayat Pesanan Selesai ({completedOrders.length})
              </h3>
              <div className="mt-4 grid gap-3 sm:grid-cols-2">
                {completedOrders.map((order) => (
                  <div
                    key={order.id}
                    className="rounded-xl border border-slate-200 p-4 space-y-2"
                  >
                    <div className="flex items-center justify-between gap-2">
                      <span className="font-mono text-sm font-bold text-slate-900 tabular-nums">
                        {order.id}
                      </span>
                      <ServiceBadge serviceType={order.serviceType} />
                    </div>
                    <p className="text-sm font-semibold text-slate-900">
                      {order.customerName} · {formatRupiah(order.totalCost)}
                    </p>
                    <StatusBadge status={order.status} />
                    <p className="inline-flex items-center gap-1.5 font-mono text-[11px] text-slate-500 tabular-nums">
                      <Calendar className="h-3 w-3" />
                      Selesai: {formatDateTime(order.updatedAt)}
                    </p>
                  </div>
                ))}
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
