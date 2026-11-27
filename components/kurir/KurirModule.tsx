'use client';

import { useMemo, useState } from 'react';
import {
  Truck,
  MessageCircle,
  Navigation,
  Upload,
  CheckCircle2,
  Clock,
  MapPin,
  Calendar,
  AlertCircle,
  TimerReset,
  History,
  Trash2,
} from 'lucide-react';
import { CourierName, LaundryOrder, LogisticsTask } from '@/types/laundry';
import {
  COURIERS,
  formatDateTime,
  formatRupiah,
  formatWeight,
  formatWhatsAppUrl,
} from '@/lib/laundry-constants';
import { ServiceBadge, StatusBadge, TaskTypeBadge } from '../ui/Badges';
import { OrderTimeline } from '../ui/OrderTimeline';
import { ProofImage } from '../ui/ProofImage';

type KurirTab = 'tugas_aktif' | 'menunggu_konfirmasi' | 'riwayat';

const MAX_FILE_SIZE_BYTES = 2 * 1024 * 1024; // 2MB
const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

interface KurirModuleProps {
  orders: LaundryOrder[];
  onStartTrip: (orderId: string) => void;
  onCompleteTaskWithProof: (orderId: string, proofBase64: string) => void;
  onSimulate24Hours: (orderId: string) => void;
  onNotifyError: (title: string, description: string) => void;
  onRequestConfirm: (opts: {
    title: string;
    description: string;
    confirmLabel: string;
    variant?: 'primary' | 'danger' | 'success';
    onConfirm: () => void;
  }) => void;
}

export function KurirModule({
  orders,
  onStartTrip,
  onCompleteTaskWithProof,
  onSimulate24Hours,
  onNotifyError,
  onRequestConfirm,
}: KurirModuleProps) {
  const [activeTab, setActiveTab] = useState<KurirTab>('tugas_aktif');
  const [courierFilter, setCourierFilter] = useState<'ALL' | CourierName>('ALL');

  // Uploaded Base64 photo drafts keyed by orderId
  const [photoDrafts, setPhotoDrafts] = useState<Record<string, string>>({});
  const [uploadErrors, setUploadErrors] = useState<Record<string, string>>({});
  const [fileNames, setFileNames] = useState<Record<string, string>>({});

  const activeTasks = useMemo(() => {
    return orders.filter((o) => {
      const isStatusMatch = [
        'Kurir Ditetapkan',
        'Sedang Dijemput',
        'Sedang Diantar',
      ].includes(o.status);
      if (!isStatusMatch || !o.logisticsTask) return false;
      if (courierFilter !== 'ALL' && o.logisticsTask.courierName !== courierFilter) {
        return false;
      }
      return true;
    });
  }, [orders, courierFilter]);

  const waitingConfirmationTasks = useMemo(() => {
    return orders.filter((o) => {
      if (o.status !== 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)') return false;
      if (
        courierFilter !== 'ALL' &&
        o.logisticsTask?.courierName !== courierFilter
      ) {
        return false;
      }
      return true;
    });
  }, [orders, courierFilter]);

  const completedHistoryTasks = useMemo(() => {
    const items: {
      key: string;
      order: LaundryOrder;
      task: LogisticsTask;
    }[] = [];

    for (const order of orders) {
      if (
        (order.status === 'Diterima Pelanggan / Selesai' ||
          order.status === 'Selesai (Terkonfirmasi Otomatis)') &&
        order.logisticsTask
      ) {
        if (
          courierFilter === 'ALL' ||
          order.logisticsTask.courierName === courierFilter
        ) {
          items.push({
            key: `${order.id}-${order.logisticsTask.id}`,
            order,
            task: order.logisticsTask,
          });
        }
      }

      for (const past of order.logisticsHistory) {
        if (courierFilter === 'ALL' || past.courierName === courierFilter) {
          items.push({
            key: `${order.id}-${past.id}`,
            order,
            task: past,
          });
        }
      }
    }

    return items.sort((a, b) => {
      const ta = a.task.completedAt ? new Date(a.task.completedAt).getTime() : 0;
      const tb = b.task.completedAt ? new Date(b.task.completedAt).getTime() : 0;
      return tb - ta;
    });
  }, [orders, courierFilter]);

  const handleFileSelect = (orderId: string, file: File | undefined) => {
    if (!file) return;

    const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
    const validExt = ['jpg', 'jpeg', 'png', 'webp'].includes(ext);
    const validMime = ALLOWED_MIME_TYPES.includes(file.type);

    if (!validMime && !validExt) {
      const msg =
        'Format file ditolak. Hanya gambar JPG, PNG, atau WEBP yang diperbolehkan.';
      setUploadErrors((prev) => ({ ...prev, [orderId]: msg }));
      onNotifyError('Format File Tidak Valid', msg);
      return;
    }

    if (file.size > MAX_FILE_SIZE_BYTES) {
      const sizeMb = (file.size / (1024 * 1024)).toFixed(2);
      const msg = `Ukuran file (${sizeMb} MB) melebihi batas maksimal 2 MB. Silakan pilih foto yang lebih kecil.`;
      setUploadErrors((prev) => ({ ...prev, [orderId]: msg }));
      onNotifyError('Ukuran Foto Terlalu Besar', msg);
      return;
    }

    const reader = new FileReader();
    reader.onload = () => {
      const result = typeof reader.result === 'string' ? reader.result : '';
      if (!result.startsWith('data:image/')) {
        const msg = 'File tidak terbaca sebagai gambar yang valid.';
        setUploadErrors((prev) => ({ ...prev, [orderId]: msg }));
        onNotifyError('Gagal Membaca Gambar', msg);
        return;
      }
      setUploadErrors((prev) => {
        const next = { ...prev };
        delete next[orderId];
        return next;
      });
      setPhotoDrafts((prev) => ({ ...prev, [orderId]: result }));
      setFileNames((prev) => ({ ...prev, [orderId]: file.name }));
    };
    reader.onerror = () => {
      const msg = 'Terjadi kesalahan saat memproses file gambar.';
      setUploadErrors((prev) => ({ ...prev, [orderId]: msg }));
      onNotifyError('Gagal Mengunggah Foto', msg);
    };
    reader.readAsDataURL(file);
  };

  return (
    <div className="space-y-5">
      {/* Courier Identity Filter Bar (Mobile-friendly) */}
      <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 className="text-base font-semibold text-slate-900">
            Operasional Kurir Lapangan
          </h2>
          <p className="text-xs text-slate-500">
            Filter tugas berdasarkan nama kurir atau tampilkan semua tugas aktif.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-1.5">
          <button
            type="button"
            onClick={() => setCourierFilter('ALL')}
            className={`min-h-[38px] rounded-lg border px-3 py-1.5 text-xs font-semibold transition-colors ${
              courierFilter === 'ALL'
                ? 'border-blue-600 bg-blue-600 text-white'
                : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
            }`}
          >
            Semua Kurir
          </button>
          {COURIERS.map((c) => (
            <button
              key={c.name}
              type="button"
              onClick={() => setCourierFilter(c.name)}
              className={`min-h-[38px] rounded-lg border px-3 py-1.5 text-xs font-semibold transition-colors ${
                courierFilter === c.name
                  ? 'border-blue-600 bg-blue-600 text-white'
                  : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
              }`}
            >
              {c.name}
            </button>
          ))}
        </div>
      </div>

      {/* Sub-navigation Tabs */}
      <div className="overflow-x-auto border-b border-slate-200">
        <nav className="flex min-w-max gap-1" aria-label="Menu Kurir">
          <button
            type="button"
            onClick={() => setActiveTab('tugas_aktif')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'tugas_aktif'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <Truck className="h-4 w-4 shrink-0" />
            <span>Tugas Aktif</span>
            <span className="font-mono text-xs text-slate-400 tabular-nums">
              ({activeTasks.length})
            </span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('menunggu_konfirmasi')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'menunggu_konfirmasi'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <TimerReset className="h-4 w-4 shrink-0" />
            <span>Menunggu Konfirmasi</span>
            {waitingConfirmationTasks.length > 0 && (
              <span className="rounded-md bg-amber-100 px-1.5 py-0.5 font-mono text-xs font-bold text-amber-800 tabular-nums">
                {waitingConfirmationTasks.length}
              </span>
            )}
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('riwayat')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'riwayat'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <History className="h-4 w-4 shrink-0" />
            <span>Riwayat Tugas</span>
            <span className="font-mono text-xs text-slate-400 tabular-nums">
              ({completedHistoryTasks.length})
            </span>
          </button>
        </nav>
      </div>

      {/* TAB 1: TUGAS AKTIF (UC-06 & UC-07) */}
      {activeTab === 'tugas_aktif' && (
        <>
          {activeTasks.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-white p-10 text-center">
              <Truck className="mx-auto h-9 w-9 text-slate-300" />
              <p className="mt-2.5 text-sm font-semibold text-slate-900">
                Belum ada tugas aktif untuk kurir ini
              </p>
              <p className="mt-1 text-xs text-slate-500">
                Karyawan dapat menetapkan kurir pada tab &quot;Penugasan Kurir&quot;
                untuk pesanan yang membutuhkan jemput atau antar.
              </p>
            </div>
          ) : (
            <div className="grid gap-4 md:grid-cols-2">
              {activeTasks.map((order) => {
                const task = order.logisticsTask!;
                const isInTransit =
                  order.status === 'Sedang Dijemput' ||
                  order.status === 'Sedang Diantar';
                const draftPhoto = photoDrafts[order.id];
                const uploadError = uploadErrors[order.id];
                const waUrl = formatWhatsAppUrl(
                  order.customerPhone,
                  `Halo ${order.customerName}, saya Kurir ${task.courierName ?? ''} dari Laundry HiEnd 2 terkait pesanan ${order.id}.`
                );

                return (
                  <article
                    key={order.id}
                    className="flex flex-col justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 sm:p-5"
                  >
                    <div className="space-y-3.5">
                      {/* Card Header */}
                      <div className="flex flex-wrap items-start justify-between gap-2 border-b border-slate-100 pb-3">
                        <div>
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="font-mono text-base font-bold text-slate-900 tabular-nums">
                              {order.id}
                            </span>
                            <TaskTypeBadge type={task.type} />
                            <ServiceBadge serviceType={order.serviceType} />
                          </div>
                          <p className="mt-1 text-xs font-medium text-slate-500">
                            Kurir:{' '}
                            <span className="font-semibold text-slate-800">
                              {task.courierName}
                            </span>
                          </p>
                        </div>
                        <StatusBadge status={order.status} />
                      </div>

                      {/* Customer & Address Details */}
                      <div className="space-y-2 text-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <div>
                            <p className="font-semibold text-slate-900">
                              {order.customerName}
                            </p>
                            <p className="font-mono text-xs text-slate-500 tabular-nums">
                              {order.customerPhone}
                            </p>
                          </div>
                          <a
                            href={waUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex min-h-[42px] items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-700 transition-colors hover:bg-emerald-100"
                          >
                            <MessageCircle className="h-4 w-4 shrink-0" />
                            <span>Hubungi WA Pelanggan</span>
                          </a>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3 text-xs text-slate-700 space-y-1.5">
                          <p className="flex items-start gap-2">
                            <MapPin className="mt-0.5 h-3.5 w-3.5 shrink-0 text-slate-500" />
                            <span className="leading-relaxed">{task.address}</span>
                          </p>
                          <p className="flex items-center gap-2 font-mono text-slate-600 tabular-nums">
                            <Calendar className="h-3.5 w-3.5 shrink-0 text-slate-400" />
                            <span>
                              Jadwal: {task.date} · {task.time}
                            </span>
                          </p>
                          {task.notes && (
                            <p className="text-slate-600">
                              <span className="font-semibold text-slate-800">
                                Catatan:
                              </span>{' '}
                              {task.notes}
                            </p>
                          )}
                        </div>
                      </div>

                      {/* Structured Financial & Timestamp Summary */}
                      <div className="grid grid-cols-3 gap-2 rounded-lg border border-slate-100 bg-slate-50/40 p-2.5 text-xs">
                        <div>
                          <span className="text-slate-500">Berat</span>
                          <p className="mt-0.5 font-mono font-semibold text-slate-900 tabular-nums">
                            {formatWeight(order.weightKg)}
                          </p>
                        </div>
                        <div>
                          <span className="text-slate-500">Tagihan</span>
                          <p className="mt-0.5 font-mono font-semibold text-slate-900 tabular-nums">
                            {formatRupiah(order.totalCost)}
                          </p>
                        </div>
                        <div>
                          <span className="text-slate-500">Bayar</span>
                          <p className="mt-0.5 font-semibold text-slate-900">
                            {order.paymentMethod ?? 'Belum Ada'}
                          </p>
                        </div>
                      </div>

                      {/* Short Timeline */}
                      <div className="border-t border-slate-100 pt-3">
                        <OrderTimeline events={order.timeline} compactLimit={2} />
                      </div>
                    </div>

                    {/* Action Area */}
                    <div className="border-t border-slate-100 pt-4">
                      {!isInTransit ? (
                        <button
                          type="button"
                          onClick={() =>
                            onRequestConfirm({
                              title: 'Mulai Perjalanan Kurir?',
                              description: `Status pesanan ${order.id} akan diubah menjadi "${task.type === 'pickup' ? 'Sedang Dijemput' : 'Sedang Diantar'}" dan mencatat waktu keberangkatan.`,
                              confirmLabel: 'Mulai Perjalanan',
                              variant: 'primary',
                              onConfirm: () => onStartTrip(order.id),
                            })
                          }
                          className="inline-flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-blue-700"
                        >
                          <Navigation className="h-4 w-4" />
                          <span>Mulai Perjalanan</span>
                        </button>
                      ) : (
                        <div className="space-y-3">
                          <div className="flex items-center justify-between text-xs">
                            <span className="font-semibold text-slate-800">
                              Upload Foto Bukti Serah Terima (JPG/PNG/WEBP, maks 2MB)
                            </span>
                            {task.departedAt && (
                              <span className="font-mono text-[11px] text-slate-500 tabular-nums">
                                Berangkat: {formatDateTime(task.departedAt)}
                              </span>
                            )}
                          </div>

                          {/* Upload Dropzone */}
                          {!draftPhoto ? (
                            <label className="flex min-h-[88px] cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border border-dashed border-slate-300 bg-slate-50/70 p-4 text-center transition-colors hover:border-blue-500 hover:bg-blue-50/40">
                              <Upload className="h-5 w-5 text-blue-600" />
                              <span className="text-xs font-semibold text-slate-700">
                                Pilih atau Ambil Foto Bukti
                              </span>
                              <span className="text-[11px] text-slate-500">
                                Format JPG, PNG, atau WEBP · Maksimal 2 MB
                              </span>
                              <input
                                type="file"
                                accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
                                className="sr-only"
                                onChange={(e) => {
                                  handleFileSelect(order.id, e.target.files?.[0]);
                                  e.target.value = '';
                                }}
                              />
                            </label>
                          ) : (
                            <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                              <ProofImage
                                src={draftPhoto}
                                alt={`Preview foto bukti ${order.id}`}
                                className="h-44 w-full object-cover"
                              />
                              <div className="flex items-center justify-between gap-2 text-xs">
                                <span className="truncate font-mono text-slate-600">
                                  {fileNames[order.id] ?? 'foto-bukti.jpg'}
                                </span>
                                <button
                                  type="button"
                                  onClick={() =>
                                    setPhotoDrafts((prev) => {
                                      const next = { ...prev };
                                      delete next[order.id];
                                      return next;
                                    })
                                  }
                                  className="inline-flex min-h-[34px] items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-rose-600 hover:bg-rose-50"
                                >
                                  <Trash2 className="h-3.5 w-3.5" />
                                  <span>Ganti Foto</span>
                                </button>
                              </div>
                            </div>
                          )}

                          {uploadError && (
                            <div
                              role="alert"
                              className="flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs font-medium text-rose-700"
                            >
                              <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                              <span>{uploadError}</span>
                            </div>
                          )}

                          <button
                            type="button"
                            disabled={!draftPhoto}
                            onClick={() => {
                              if (!draftPhoto) return;
                              const isPickup = task.type === 'pickup';
                              onRequestConfirm({
                                title: isPickup
                                  ? 'Konfirmasi Selesai Jemput?'
                                  : 'Konfirmasi Selesai Antar?',
                                description: isPickup
                                  ? `Cucian kotor ${order.id} telah tiba di gerai bersama foto bukti dan siap ditimbang oleh Karyawan.`
                                  : `Foto bukti pengantaran ${order.id} akan dikirim ke Pelanggan untuk konfirmasi penerimaan.`,
                                confirmLabel: isPickup
                                  ? 'Selesai Jemput (Tiba di Gerai)'
                                  : 'Konfirmasi Selesai Antar',
                                variant: 'success',
                                onConfirm: () => {
                                  onCompleteTaskWithProof(order.id, draftPhoto);
                                  setPhotoDrafts((prev) => {
                                    const next = { ...prev };
                                    delete next[order.id];
                                    return next;
                                  });
                                },
                              });
                            }}
                            className="inline-flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400"
                          >
                            <CheckCircle2 className="h-4 w-4" />
                            <span>
                              {task.type === 'pickup'
                                ? 'Konfirmasi Selesai Jemput (Tiba di Gerai)'
                                : 'Konfirmasi Selesai Antar'}
                            </span>
                          </button>
                        </div>
                      )}
                    </div>
                  </article>
                );
              })}
            </div>
          )}
        </>
      )}

      {/* TAB 2: MENUNGGU KONFIRMASI PELANGGAN & SIMULASI 24 JAM (UC-07) */}
      {activeTab === 'menunggu_konfirmasi' && (
        <div className="space-y-4">
          <div className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
            <h3 className="text-base font-semibold text-slate-900">
              Menunggu Konfirmasi Pelanggan ({waitingConfirmationTasks.length})
            </h3>
            <p className="mt-1 text-xs text-slate-500">
              Pesanan berikut telah selesai diantar dan memiliki foto bukti. Jika
              pelanggan tidak merespons dalam 24 jam, sistem otomatis menutup
              pesanan.
            </p>
          </div>

          {waitingConfirmationTasks.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-white p-10 text-center">
              <CheckCircle2 className="mx-auto h-8 w-8 text-emerald-500" />
              <p className="mt-2 text-sm font-semibold text-slate-800">
                Tidak ada pengantaran yang menunggu konfirmasi
              </p>
            </div>
          ) : (
            <div className="grid gap-4 md:grid-cols-2">
              {waitingConfirmationTasks.map((order) => (
                <article
                  key={order.id}
                  className="flex flex-col justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 sm:p-5"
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
                      alt={`Bukti pengantaran ${order.id}`}
                      className="h-44 w-full object-cover"
                    />

                    <div className="space-y-1 text-xs text-slate-600">
                      <p>
                        Pelanggan:{' '}
                        <span className="font-semibold text-slate-900">
                          {order.customerName}
                        </span>{' '}
                        <span className="font-mono tabular-nums">
                          ({order.customerPhone})
                        </span>
                      </p>
                      <p>
                        Kurir:{' '}
                        <span className="font-semibold text-slate-900">
                          {order.logisticsTask?.courierName ?? '-'}
                        </span>
                      </p>
                      <p className="inline-flex items-center gap-1.5 font-mono tabular-nums">
                        <Clock className="h-3.5 w-3.5 text-slate-400" />
                        Diantar: {formatDateTime(order.logisticsTask?.completedAt)}
                      </p>
                    </div>
                  </div>

                  <button
                    type="button"
                    onClick={() =>
                      onRequestConfirm({
                        title: 'Simulasikan Lewat 24 Jam?',
                        description: `Simulasi ini menganggap 24 jam telah berlalu tanpa keluhan pelanggan, sehingga status ${order.id} otomatis menjadi "Selesai (Terkonfirmasi Otomatis)".`,
                        confirmLabel: 'Ya, Simulasikan Lewat 24 Jam',
                        variant: 'primary',
                        onConfirm: () => onSimulate24Hours(order.id),
                      })
                    }
                    className="inline-flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm font-semibold text-amber-900 transition-colors hover:bg-amber-100"
                  >
                    <TimerReset className="h-4 w-4" />
                    <span>Simulasikan Lewat 24 Jam</span>
                  </button>
                </article>
              ))}
            </div>
          )}
        </div>
      )}

      {/* TAB 3: RIWAYAT TUGAS */}
      {activeTab === 'riwayat' && (
        <div className="rounded-xl border border-slate-200 bg-white p-5">
          <h3 className="text-base font-semibold text-slate-900">
            Riwayat Tugas Kurir Selesai ({completedHistoryTasks.length})
          </h3>
          {completedHistoryTasks.length === 0 ? (
            <div className="py-10 text-center">
              <History className="mx-auto h-8 w-8 text-slate-300" />
              <p className="mt-2 text-sm font-semibold text-slate-800">
                Belum ada riwayat tugas selesai
              </p>
            </div>
          ) : (
            <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              {completedHistoryTasks.map(({ key, order, task }) => (
                <article
                  key={key}
                  className="rounded-xl border border-slate-200 p-4 space-y-3"
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-mono text-sm font-bold text-slate-900 tabular-nums">
                      {order.id}
                    </span>
                    <TaskTypeBadge type={task.type} />
                  </div>
                  <ProofImage
                    src={task.proofPhotoUrl}
                    alt={`Bukti tugas ${order.id}`}
                    className="h-36 w-full object-cover"
                  />
                  <div className="space-y-1 text-xs text-slate-600">
                    <p className="font-semibold text-slate-900">
                      {order.customerName} · Kurir {task.courierName}
                    </p>
                    <StatusBadge status={order.status} />
                    <p className="font-mono text-[11px] text-slate-500 tabular-nums">
                      Selesai: {formatDateTime(task.completedAt)}
                    </p>
                  </div>
                </article>
              ))}
            </div>
          )}
        </div>
      )}
    </div>
  );
}
