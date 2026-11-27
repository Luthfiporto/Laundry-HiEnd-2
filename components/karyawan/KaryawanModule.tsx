'use client';

import { useMemo, useState } from 'react';
import {
  Search,
  PlusCircle,
  ArrowRight,
  Truck,
  Image as ImageIcon,
  Receipt,
  Scale,
  AlertCircle,
  CheckCircle2,
  ListChecks,
  Clock,
  Calendar,
  MapPin,
  UserCheck,
  PackageCheck,
} from 'lucide-react';
import {
  CourierName,
  LaundryOrder,
  LogisticsTask,
  OrderStatus,
  PaymentMethod,
  ServiceType,
} from '@/types/laundry';
import {
  COURIERS,
  formatDateTime,
  formatRupiah,
  formatWeight,
  getNextWashStatus,
  isOrderCompleted,
  isSameLocalDate,
  SERVICE_CONFIG,
  sortOrdersByPriority,
  validatePhoneInput,
  validateWeightInput,
} from '@/lib/laundry-constants';
import { ServiceBadge, StatusBadge, TaskTypeBadge } from '../ui/Badges';
import { OrderTimeline } from '../ui/OrderTimeline';
import { ProofImage } from '../ui/ProofImage';
import { WeighPickupModal } from './WeighPickupModal';

type KaryawanTab = 'antrean' | 'catat' | 'penugasan' | 'arsip';

interface KaryawanModuleProps {
  orders: LaundryOrder[];
  onCreateOrder: (payload: {
    customerName: string;
    customerPhone: string;
    serviceType: ServiceType;
    weightKg: number;
    paymentMethod: PaymentMethod;
  }) => LaundryOrder;
  onAdvanceStage: (orderId: string, nextStatus: OrderStatus) => void;
  onCompleteCounterPickup: (orderId: string) => void;
  onWeighPickupOrder: (
    orderId: string,
    weightKg: number,
    serviceType: ServiceType,
    paymentMethod: PaymentMethod
  ) => void;
  onAssignCourier: (orderId: string, courierName: CourierName) => void;
  onOpenNota: (order: LaundryOrder) => void;
  onRequestConfirm: (opts: {
    title: string;
    description: string;
    confirmLabel: string;
    variant?: 'primary' | 'danger' | 'success';
    onConfirm: () => void;
  }) => void;
}

export function KaryawanModule({
  orders,
  onCreateOrder,
  onAdvanceStage,
  onCompleteCounterPickup,
  onWeighPickupOrder,
  onAssignCourier,
  onOpenNota,
  onRequestConfirm,
}: KaryawanModuleProps) {
  const [activeTab, setActiveTab] = useState<KaryawanTab>('antrean');

  // Search & Filter states
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState<string>('all');

  // Weigh modal state
  const [weighTarget, setWeighTarget] = useState<LaundryOrder | null>(null);

  // UC-01 New Order form state
  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [serviceType, setServiceType] = useState<ServiceType>('Express');
  const [weightStr, setWeightStr] = useState('');
  const [paymentMethod, setPaymentMethod] = useState<PaymentMethod>('QRIS');
  const [formTouched, setFormTouched] = useState<{
    name?: boolean;
    phone?: boolean;
    weight?: boolean;
  }>({});

  // Courier assignment state per order
  const [selectedCouriers, setSelectedCouriers] = useState<Record<string, CourierName>>({});

  // Metrics Calculation
  const metrics = useMemo(() => {
    const activeOrders = orders.filter((o) => !isOrderCompleted(o.status));
    const kilatQueue = activeOrders.filter((o) => o.serviceType === 'Kilat');
    const courierRunning = orders.filter((o) =>
      [
        'Menunggu Penjemputan',
        'Menunggu Penugasan Kurir',
        'Kurir Ditetapkan',
        'Sedang Dijemput',
        'Sedang Diantar',
        'Selesai Diantar (Menunggu Konfirmasi Pelanggan)',
      ].includes(o.status)
    );
    const todayRevenue = orders.reduce((acc, order) => {
      if (order.totalCost === null) return acc;
      const dateRef = order.paidAt || order.createdAt;
      if (isSameLocalDate(dateRef)) {
        return acc + order.totalCost;
      }
      return acc;
    }, 0);

    return {
      totalActive: activeOrders.length,
      kilatCount: kilatQueue.length,
      courierCount: courierRunning.length,
      todayRevenue,
    };
  }, [orders]);

  // Filtered & Priority-Sorted Orders
  const filteredOrders = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    const sorted = sortOrdersByPriority(orders);

    return sorted.filter((order) => {
      const matchesQuery =
        !q ||
        order.id.toLowerCase().includes(q) ||
        order.customerName.toLowerCase().includes(q) ||
        order.customerPhone.includes(q);

      if (!matchesQuery) return false;

      if (statusFilter === 'all') return true;
      if (statusFilter === 'active') return !isOrderCompleted(order.status);
      if (statusFilter === 'needs_weighing')
        return (
          order.status === 'Tiba di Gerai (Siap Ditimbang)' ||
          order.status === 'Menunggu Penjemputan'
        );
      if (statusFilter === 'washing')
        return ['Ditimbang', 'Sedang Dicuci', 'Sedang Disetrika'].includes(order.status);
      if (statusFilter === 'ready') return order.status === 'Siap Diambil/Diantar';
      if (statusFilter === 'completed') return isOrderCompleted(order.status);

      return order.status === statusFilter;
    });
  }, [orders, searchQuery, statusFilter]);

  // Pending courier assignments & active courier assignments
  const pendingLogisticsOrders = useMemo(
    () =>
      sortOrdersByPriority(
        orders.filter(
          (o) =>
            (o.status === 'Menunggu Penjemputan' ||
              o.status === 'Menunggu Penugasan Kurir') &&
            o.logisticsTask !== null
        )
      ),
    [orders]
  );

  const activeCourierOrders = useMemo(
    () =>
      sortOrdersByPriority(
        orders.filter((o) =>
          [
            'Kurir Ditetapkan',
            'Sedang Dijemput',
            'Sedang Diantar',
            'Selesai Diantar (Menunggu Konfirmasi Pelanggan)',
          ].includes(o.status)
        )
      ),
    [orders]
  );

  // Proof archive items from both active logisticsTask and logisticsHistory
  const proofArchive = useMemo(() => {
    const items: {
      key: string;
      orderId: string;
      customerName: string;
      customerPhone: string;
      serviceType: ServiceType;
      task: LogisticsTask;
    }[] = [];

    for (const order of orders) {
      if (order.logisticsTask?.proofPhotoUrl) {
        items.push({
          key: `${order.id}-${order.logisticsTask.id}`,
          orderId: order.id,
          customerName: order.customerName,
          customerPhone: order.customerPhone,
          serviceType: order.serviceType,
          task: order.logisticsTask,
        });
      }
      for (const past of order.logisticsHistory) {
        if (past.proofPhotoUrl) {
          items.push({
            key: `${order.id}-${past.id}`,
            orderId: order.id,
            customerName: order.customerName,
            customerPhone: order.customerPhone,
            serviceType: order.serviceType,
            task: past,
          });
        }
      }
    }

    return items.sort((a, b) => {
      const timeA = a.task.completedAt ? new Date(a.task.completedAt).getTime() : 0;
      const timeB = b.task.completedAt ? new Date(b.task.completedAt).getTime() : 0;
      return timeB - timeA;
    });
  }, [orders]);

  // Schedule conflict checker for UC-05
  const getCourierConflict = (
    courierName: CourierName,
    targetDate: string,
    targetTime: string,
    excludeOrderId: string
  ): LaundryOrder | null => {
    return (
      orders.find((o) => {
        if (o.id === excludeOrderId) return false;
        if (
          !['Kurir Ditetapkan', 'Sedang Dijemput', 'Sedang Diantar'].includes(
            o.status
          )
        ) {
          return false;
        }
        if (!o.logisticsTask) return false;
        return (
          o.logisticsTask.courierName === courierName &&
          o.logisticsTask.date === targetDate &&
          o.logisticsTask.time === targetTime
        );
      }) ?? null
    );
  };

  // Validation for UC-01
  const nameError =
    customerName.trim().length < 2
      ? 'Nama pelanggan wajib diisi (minimal 2 karakter).'
      : null;
  const phoneError = validatePhoneInput(customerPhone);
  const weightError = validateWeightInput(weightStr);
  const isNewOrderValid = !nameError && !phoneError && !weightError;

  const parsedWeight = Number(weightStr);
  const serviceCfg = SERVICE_CONFIG[serviceType];
  const calculatedCost =
    !weightError && !Number.isNaN(parsedWeight) && parsedWeight > 0
      ? Math.round(parsedWeight * serviceCfg.pricePerKg)
      : 0;

  const handleNewOrderSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setFormTouched({ name: true, phone: true, weight: true });
    if (!isNewOrderValid) return;

    onRequestConfirm({
      title: 'Simpan Pesanan Baru?',
      description: `Pesanan atas nama ${customerName.trim()} (${parsedWeight.toFixed(1)} kg · Layanan ${serviceType} · ${formatRupiah(calculatedCost)} via ${paymentMethod}) akan dicatat dan diterbitkan Nota Digital.`,
      confirmLabel: 'Ya, Simpan & Terbitkan Nota',
      variant: 'primary',
      onConfirm: () => {
        const created = onCreateOrder({
          customerName: customerName.trim(),
          customerPhone: customerPhone.trim(),
          serviceType,
          weightKg: Number(parsedWeight.toFixed(2)),
          paymentMethod,
        });
        setCustomerName('');
        setCustomerPhone('');
        setWeightStr('');
        setFormTouched({});
        onOpenNota(created);
      },
    });
  };

  return (
    <div className="space-y-6">
      {/* Top 4 Summary Metrics */}
      <section aria-label="Ringkasan Operasional">
        <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
          <div className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
            <p className="text-xs font-medium text-slate-500">Total Pesanan Aktif</p>
            <p className="mt-2 font-mono text-2xl font-bold tracking-tight text-slate-900 tabular-nums sm:text-3xl">
              {metrics.totalActive}
            </p>
            <p className="mt-1 text-xs text-slate-500">Sedang diproses atau dikirim</p>
          </div>

          <div className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
            <p className="text-xs font-medium text-slate-500">Antrean Prioritas Kilat</p>
            <p className="mt-2 font-mono text-2xl font-bold tracking-tight text-rose-600 tabular-nums sm:text-3xl">
              {metrics.kilatCount}
            </p>
            <p className="mt-1 text-xs text-slate-500">Target selesai 6 jam</p>
          </div>

          <div className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
            <p className="text-xs font-medium text-slate-500">Tugas Kurir Berjalan</p>
            <p className="mt-2 font-mono text-2xl font-bold tracking-tight text-blue-600 tabular-nums sm:text-3xl">
              {metrics.courierCount}
            </p>
            <p className="mt-1 text-xs text-slate-500">
              {pendingLogisticsOrders.length > 0
                ? `${pendingLogisticsOrders.length} menunggu penugasan`
                : 'Semua terjadwal'}
            </p>
          </div>

          <div className="rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
            <p className="text-xs font-medium text-slate-500">Total Pemasukan Hari Ini</p>
            <p className="mt-2 font-mono text-xl font-bold tracking-tight text-emerald-700 tabular-nums sm:text-2xl">
              {formatRupiah(metrics.todayRevenue)}
            </p>
            <p className="mt-1 text-xs text-slate-500">Akumulasi nota terbayar</p>
          </div>
        </div>
      </section>

      {/* Sub-navigation Tabs */}
      <div className="overflow-x-auto border-b border-slate-200">
        <nav className="flex min-w-max gap-1" aria-label="Menu Karyawan">
          <button
            type="button"
            onClick={() => setActiveTab('antrean')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'antrean'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <ListChecks className="h-4 w-4 shrink-0" />
            <span>Antrean & Proses</span>
            <span className="font-mono text-xs text-slate-400 tabular-nums">
              ({orders.length})
            </span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('catat')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'catat'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <PlusCircle className="h-4 w-4 shrink-0" />
            <span>Catat Pesanan Baru</span>
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('penugasan')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'penugasan'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <Truck className="h-4 w-4 shrink-0" />
            <span>Penugasan Kurir</span>
            {pendingLogisticsOrders.length > 0 && (
              <span className="rounded-md bg-amber-100 px-1.5 py-0.5 font-mono text-xs font-bold text-amber-800 tabular-nums">
                {pendingLogisticsOrders.length}
              </span>
            )}
          </button>

          <button
            type="button"
            onClick={() => setActiveTab('arsip')}
            className={`inline-flex min-h-[44px] items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold whitespace-nowrap transition-colors ${
              activeTab === 'arsip'
                ? 'border-blue-600 text-blue-600'
                : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
            }`}
          >
            <ImageIcon className="h-4 w-4 shrink-0" />
            <span>Arsip Bukti Kurir</span>
            <span className="font-mono text-xs text-slate-400 tabular-nums">
              ({proofArchive.length})
            </span>
          </button>
        </nav>
      </div>

      {/* TAB 1: ANTREAN & PROSES (UC-02 & UC-03) */}
      {activeTab === 'antrean' && (
        <div className="space-y-4">
          {/* Search & Filter Toolbar */}
          <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between">
            <div className="relative flex-1">
              <Search className="pointer-events-none absolute top-1/2 left-3.5 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <input
                type="text"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Cari Nomor Nota (INV-2026-...) atau Nama Pelanggan..."
                className="min-h-[42px] w-full rounded-lg border border-slate-200 bg-slate-50/50 py-2 pr-4 pl-10 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-600 focus:bg-white focus:outline-none"
              />
            </div>

            <div className="flex flex-wrap items-center gap-2">
              <select
                value={statusFilter}
                onChange={(e) => setStatusFilter(e.target.value)}
                aria-label="Filter status pesanan"
                className="min-h-[42px] rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 focus:border-blue-600 focus:outline-none"
              >
                <option value="all">Semua Status</option>
                <option value="active">Pesanan Aktif</option>
                <option value="needs_weighing">Perlu Penjemputan / Timbang</option>
                <option value="washing">Tahap Cuci & Setrika</option>
                <option value="ready">Siap Diambil/Diantar</option>
                <option value="completed">Selesai</option>
              </select>

              <button
                type="button"
                onClick={() => setActiveTab('catat')}
                className="inline-flex min-h-[42px] items-center gap-1.5 rounded-lg bg-blue-600 px-3.5 py-2 text-sm font-semibold text-white whitespace-nowrap transition-colors hover:bg-blue-700"
              >
                <PlusCircle className="h-4 w-4" />
                <span>Pesanan Baru</span>
              </button>
            </div>
          </div>

          <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
            <span>
              Urutan prioritas otomatis: <strong className="text-slate-700">Kilat</strong>{' '}
              → <strong className="text-slate-700">Express</strong> →{' '}
              <strong className="text-slate-700">Reguler</strong>
            </span>
            <span className="font-mono tabular-nums">
              Menampilkan {filteredOrders.length} dari {orders.length} pesanan
            </span>
          </div>

          {filteredOrders.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-white p-10 text-center">
              <p className="text-sm font-semibold text-slate-900">
                Tidak ada pesanan yang sesuai filter
              </p>
              <p className="mt-1 text-xs text-slate-500">
                Coba ubah kata kunci pencarian atau pilih filter &quot;Semua Status&quot;.
              </p>
              <button
                type="button"
                onClick={() => {
                  setSearchQuery('');
                  setStatusFilter('all');
                }}
                className="mt-4 inline-flex min-h-[40px] items-center rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
              >
                Reset Filter
              </button>
            </div>
          ) : (
            <>
              {/* Desktop Structured Table */}
              <div className="hidden overflow-hidden rounded-xl border border-slate-200 bg-white lg:block">
                <div className="overflow-x-auto">
                  <table className="w-full border-collapse text-left text-sm">
                    <thead>
                      <tr className="border-b border-slate-200 bg-slate-50/80 text-xs font-semibold text-slate-600">
                        <th className="px-4 py-3.5">Nota & Layanan</th>
                        <th className="px-4 py-3.5">Pelanggan</th>
                        <th className="px-4 py-3.5">Berat & Biaya</th>
                        <th className="px-4 py-3.5">Status & Pembaruan</th>
                        <th className="px-4 py-3.5">Riwayat Log Waktu</th>
                        <th className="px-4 py-3.5 text-right">Aksi Proses</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-200">
                      {filteredOrders.map((order) => {
                        const nextStage = getNextWashStatus(order.status);
                        return (
                          <tr
                            key={order.id}
                            className="align-top transition-colors hover:bg-slate-50/60"
                          >
                            <td className="px-4 py-4 whitespace-nowrap">
                              <button
                                type="button"
                                onClick={() => onOpenNota(order)}
                                className="font-mono text-sm font-bold text-blue-600 tabular-nums hover:underline"
                              >
                                {order.id}
                              </button>
                              <div className="mt-1.5">
                                <ServiceBadge serviceType={order.serviceType} showEstimate />
                              </div>
                            </td>

                            <td className="px-4 py-4">
                              <p className="font-semibold text-slate-900">
                                {order.customerName}
                              </p>
                              <p className="mt-0.5 font-mono text-xs text-slate-500 tabular-nums">
                                WA: {order.customerPhone}
                              </p>
                              {order.logisticsTask && (
                                <p className="mt-1 text-xs text-slate-500">
                                  Kurir:{' '}
                                  <span className="font-medium text-slate-700">
                                    {order.logisticsTask.courierName ?? 'Belum ditetapkan'}
                                  </span>
                                </p>
                              )}
                            </td>

                            <td className="px-4 py-4 whitespace-nowrap">
                              <p className="font-mono text-xs font-medium text-slate-700 tabular-nums">
                                Berat: {formatWeight(order.weightKg)}
                              </p>
                              <p className="mt-1 font-mono text-sm font-bold text-slate-900 tabular-nums">
                                {formatRupiah(order.totalCost)}
                              </p>
                              <p className="mt-0.5 text-xs text-slate-500">
                                Bayar: {order.paymentMethod ?? 'Belum Ditentukan'}
                              </p>
                            </td>

                            <td className="px-4 py-4">
                              <StatusBadge status={order.status} />
                              <p className="mt-1.5 font-mono text-[11px] text-slate-500 tabular-nums">
                                Update: {formatDateTime(order.updatedAt)}
                              </p>
                              {order.estimatedFinishAt && (
                                <p className="mt-0.5 font-mono text-[11px] text-slate-400 tabular-nums">
                                  Est. Selesai: {formatDateTime(order.estimatedFinishAt)}
                                </p>
                              )}
                            </td>

                            <td className="min-w-[270px] max-w-[340px] px-4 py-4">
                              <OrderTimeline events={order.timeline} compactLimit={2} />
                            </td>

                            <td className="px-4 py-4 text-right whitespace-nowrap">
                              <div className="flex flex-col items-end gap-2">
                                {nextStage && (
                                  <button
                                    type="button"
                                    onClick={() =>
                                      onRequestConfirm({
                                        title: 'Lanjutkan Tahap Proses?',
                                        description: `Pesanan ${order.id} (${order.customerName}) akan dipindahkan dari "${order.status}" ke "${nextStage}".`,
                                        confirmLabel: `Lanjut ke ${nextStage}`,
                                        variant: 'primary',
                                        onConfirm: () => onAdvanceStage(order.id, nextStage),
                                      })
                                    }
                                    className="inline-flex min-h-[38px] items-center gap-1.5 rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white transition-colors hover:bg-blue-700"
                                  >
                                    <span>Lanjut ke Tahap Berikutnya</span>
                                    <ArrowRight className="h-3.5 w-3.5" />
                                  </button>
                                )}

                                {nextStage && (
                                  <span className="text-[11px] text-slate-500">
                                    Berikutnya: {nextStage}
                                  </span>
                                )}

                                {order.status === 'Tiba di Gerai (Siap Ditimbang)' && (
                                  <button
                                    type="button"
                                    onClick={() => setWeighTarget(order)}
                                    className="inline-flex min-h-[38px] items-center gap-1.5 rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white transition-colors hover:bg-amber-700"
                                  >
                                    <Scale className="h-3.5 w-3.5" />
                                    <span>Lengkapi Berat & Biaya</span>
                                  </button>
                                )}

                                {(order.status === 'Menunggu Penjemputan' ||
                                  order.status === 'Menunggu Penugasan Kurir') && (
                                  <button
                                    type="button"
                                    onClick={() => setActiveTab('penugasan')}
                                    className="inline-flex min-h-[36px] items-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-100"
                                  >
                                    <Truck className="h-3.5 w-3.5" />
                                    <span>Tetapkan Kurir</span>
                                  </button>
                                )}

                                {order.status === 'Siap Diambil/Diantar' && (
                                  <button
                                    type="button"
                                    onClick={() =>
                                      onRequestConfirm({
                                        title: 'Konfirmasi Pengambilan di Gerai?',
                                        description: `Tandai pesanan ${order.id} (${order.customerName}) telah diambil langsung oleh pelanggan di kasir.`,
                                        confirmLabel: 'Ya, Pesanan Selesai',
                                        variant: 'success',
                                        onConfirm: () => onCompleteCounterPickup(order.id),
                                      })
                                    }
                                    className="inline-flex min-h-[36px] items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                                  >
                                    <PackageCheck className="h-3.5 w-3.5" />
                                    <span>Diambil Langsung</span>
                                  </button>
                                )}

                                <button
                                  type="button"
                                  onClick={() => onOpenNota(order)}
                                  className="inline-flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-blue-600"
                                >
                                  <Receipt className="h-3.5 w-3.5" />
                                  <span>Lihat Nota</span>
                                </button>
                              </div>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </div>

              {/* Mobile & Tablet Card View */}
              <div className="space-y-3 lg:hidden">
                {filteredOrders.map((order) => {
                  const nextStage = getNextWashStatus(order.status);
                  return (
                    <article
                      key={order.id}
                      className="rounded-xl border border-slate-200 bg-white p-4 space-y-3.5"
                    >
                      <div className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                          <button
                            type="button"
                            onClick={() => onOpenNota(order)}
                            className="font-mono text-sm font-bold text-blue-600 tabular-nums"
                          >
                            {order.id}
                          </button>
                          <h3 className="mt-0.5 text-base font-semibold text-slate-900">
                            {order.customerName}
                          </h3>
                          <p className="font-mono text-xs text-slate-500 tabular-nums">
                            WA: {order.customerPhone}
                          </p>
                        </div>
                        <ServiceBadge serviceType={order.serviceType} showEstimate />
                      </div>

                      <div className="grid grid-cols-3 gap-2 border-y border-slate-100 py-3 text-xs">
                        <div>
                          <span className="text-slate-500">Berat</span>
                          <p className="mt-0.5 font-mono font-semibold text-slate-900 tabular-nums">
                            {formatWeight(order.weightKg)}
                          </p>
                        </div>
                        <div>
                          <span className="text-slate-500">Total Biaya</span>
                          <p className="mt-0.5 font-mono font-bold text-slate-900 tabular-nums">
                            {formatRupiah(order.totalCost)}
                          </p>
                        </div>
                        <div>
                          <span className="text-slate-500">Pembayaran</span>
                          <p className="mt-0.5 font-semibold text-slate-900">
                            {order.paymentMethod ?? 'Belum Ada'}
                          </p>
                        </div>
                      </div>

                      <div className="space-y-1.5">
                        <StatusBadge status={order.status} />
                        <p className="font-mono text-[11px] text-slate-500 tabular-nums">
                          Pembaruan terakhir: {formatDateTime(order.updatedAt)}
                        </p>
                      </div>

                      <div className="border-t border-slate-100 pt-3">
                        <OrderTimeline events={order.timeline} compactLimit={2} />
                      </div>

                      <div className="flex flex-wrap items-center gap-2 pt-1">
                        {nextStage && (
                          <button
                            type="button"
                            onClick={() =>
                              onRequestConfirm({
                                title: 'Lanjutkan Tahap Proses?',
                                description: `Pesanan ${order.id} akan dilanjutkan ke tahap "${nextStage}".`,
                                confirmLabel: `Lanjut ke ${nextStage}`,
                                variant: 'primary',
                                onConfirm: () => onAdvanceStage(order.id, nextStage),
                              })
                            }
                            className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-blue-700"
                          >
                            <span>Lanjut ke Tahap Berikutnya ({nextStage})</span>
                            <ArrowRight className="h-3.5 w-3.5" />
                          </button>
                        )}

                        {order.status === 'Tiba di Gerai (Siap Ditimbang)' && (
                          <button
                            type="button"
                            onClick={() => setWeighTarget(order)}
                            className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg bg-amber-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-amber-700"
                          >
                            <Scale className="h-3.5 w-3.5" />
                            <span>Lengkapi Berat & Biaya</span>
                          </button>
                        )}

                        {(order.status === 'Menunggu Penjemputan' ||
                          order.status === 'Menunggu Penugasan Kurir') && (
                          <button
                            type="button"
                            onClick={() => setActiveTab('penugasan')}
                            className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2 text-xs font-semibold text-amber-800"
                          >
                            <Truck className="h-3.5 w-3.5" />
                            <span>Tetapkan Kurir</span>
                          </button>
                        )}

                        {order.status === 'Siap Diambil/Diantar' && (
                          <button
                            type="button"
                            onClick={() =>
                              onRequestConfirm({
                                title: 'Konfirmasi Pengambilan di Gerai?',
                                description: `Tandai pesanan ${order.id} telah diambil langsung oleh pelanggan.`,
                                confirmLabel: 'Ya, Selesai',
                                variant: 'success',
                                onConfirm: () => onCompleteCounterPickup(order.id),
                              })
                            }
                            className="inline-flex min-h-[44px] flex-1 items-center justify-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3.5 py-2 text-xs font-semibold text-emerald-700"
                          >
                            <PackageCheck className="h-3.5 w-3.5" />
                            <span>Diambil Langsung</span>
                          </button>
                        )}

                        <button
                          type="button"
                          onClick={() => onOpenNota(order)}
                          className="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700"
                        >
                          <Receipt className="h-3.5 w-3.5" />
                          <span>Nota</span>
                        </button>
                      </div>
                    </article>
                  );
                })}
              </div>
            </>
          )}
        </div>
      )}

      {/* TAB 2: CATAT PESANAN BARU (UC-01) */}
      {activeTab === 'catat' && (
        <div className="grid gap-6 lg:grid-cols-12">
          <form
            onSubmit={handleNewOrderSubmit}
            noValidate
            className="space-y-5 rounded-xl border border-slate-200 bg-white p-5 sm:p-6 lg:col-span-7"
          >
            <div className="border-b border-slate-100 pb-4">
              <h2 className="text-lg font-semibold text-slate-900">
                Catat Pesanan Baru (Walk-In / Kasir)
              </h2>
              <p className="mt-1 text-xs text-slate-500">
                Isi data pelanggan dan berat cucian. Sistem akan menerbitkan nomor
                nota otomatis setelah dikonfirmasi.
              </p>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
              <div>
                <label
                  htmlFor="new-name"
                  className="block text-xs font-semibold text-slate-700"
                >
                  Nama Pelanggan <span className="text-rose-600">*</span>
                </label>
                <input
                  id="new-name"
                  type="text"
                  value={customerName}
                  onChange={(e) => {
                    setCustomerName(e.target.value);
                    setFormTouched((p) => ({ ...p, name: true }));
                  }}
                  onBlur={() => setFormTouched((p) => ({ ...p, name: true }))}
                  placeholder="Contoh: Nadia Kusuma"
                  className={`mt-1.5 min-h-[44px] w-full rounded-lg border px-3.5 py-2 text-sm text-slate-900 focus:outline-none ${
                    formTouched.name && nameError
                      ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500'
                      : 'border-slate-200 bg-white focus:border-blue-600'
                  }`}
                />
                {formTouched.name && nameError && (
                  <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600">
                    <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                    <span>{nameError}</span>
                  </p>
                )}
              </div>

              <div>
                <label
                  htmlFor="new-phone"
                  className="block text-xs font-semibold text-slate-700"
                >
                  Nomor WhatsApp <span className="text-rose-600">*</span>
                </label>
                <input
                  id="new-phone"
                  type="tel"
                  inputMode="numeric"
                  value={customerPhone}
                  onChange={(e) => {
                    setCustomerPhone(e.target.value);
                    setFormTouched((p) => ({ ...p, phone: true }));
                  }}
                  onBlur={() => setFormTouched((p) => ({ ...p, phone: true }))}
                  placeholder="081234567890"
                  className={`mt-1.5 min-h-[44px] w-full rounded-lg border px-3.5 py-2 font-mono text-sm text-slate-900 tabular-nums focus:outline-none ${
                    formTouched.phone && phoneError
                      ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500'
                      : 'border-slate-200 bg-white focus:border-blue-600'
                  }`}
                />
                {formTouched.phone && phoneError && (
                  <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600">
                    <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                    <span>{phoneError}</span>
                  </p>
                )}
              </div>
            </div>

            <div>
              <span className="block text-xs font-semibold text-slate-700">
                Pilih Jenis Layanan <span className="text-rose-600">*</span>
              </span>
              <div className="mt-2 grid gap-2.5 sm:grid-cols-3">
                {(['Kilat', 'Express', 'Reguler'] as ServiceType[]).map((svc) => {
                  const cfg = SERVICE_CONFIG[svc];
                  const active = serviceType === svc;
                  return (
                    <button
                      key={svc}
                      type="button"
                      onClick={() => setServiceType(svc)}
                      className={`flex flex-col items-start rounded-xl border p-3.5 text-left transition-colors ${
                        active
                          ? 'border-blue-600 bg-blue-50/60'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <ServiceBadge serviceType={svc} />
                      <p className="mt-2.5 font-mono text-sm font-bold text-slate-900 tabular-nums">
                        {formatRupiah(cfg.pricePerKg)}
                        <span className="font-sans text-xs font-normal text-slate-500">
                          /kg
                        </span>
                      </p>
                      <p className="mt-0.5 text-xs text-slate-500">
                        {cfg.estimationLabel}
                      </p>
                    </button>
                  );
                })}
              </div>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
              <div>
                <label
                  htmlFor="new-weight"
                  className="block text-xs font-semibold text-slate-700"
                >
                  Berat Pakaian (kg) <span className="text-rose-600">*</span>
                </label>
                <input
                  id="new-weight"
                  type="number"
                  step="0.1"
                  min="0.1"
                  value={weightStr}
                  onChange={(e) => {
                    setWeightStr(e.target.value);
                    setFormTouched((p) => ({ ...p, weight: true }));
                  }}
                  onBlur={() => setFormTouched((p) => ({ ...p, weight: true }))}
                  placeholder="Contoh: 3.5"
                  className={`mt-1.5 min-h-[44px] w-full rounded-lg border px-3.5 py-2 font-mono text-sm text-slate-900 tabular-nums focus:outline-none ${
                    formTouched.weight && weightError
                      ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500'
                      : 'border-slate-200 bg-white focus:border-blue-600'
                  }`}
                />
                {formTouched.weight && weightError && (
                  <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600">
                    <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                    <span>{weightError}</span>
                  </p>
                )}
              </div>

              <div>
                <span className="block text-xs font-semibold text-slate-700">
                  Metode Pembayaran <span className="text-rose-600">*</span>
                </span>
                <div className="mt-1.5 grid grid-cols-2 gap-2.5">
                  {(['QRIS', 'Tunai'] as PaymentMethod[]).map((method) => {
                    const active = paymentMethod === method;
                    return (
                      <button
                        key={method}
                        type="button"
                        onClick={() => setPaymentMethod(method)}
                        className={`min-h-[44px] rounded-lg border px-3 py-2 text-sm font-semibold transition-colors ${
                          active
                            ? 'border-blue-600 bg-blue-600 text-white'
                            : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                        }`}
                      >
                        {method}
                      </button>
                    );
                  })}
                </div>
              </div>
            </div>

            <div className="border-t border-slate-100 pt-4">
              <button
                type="submit"
                disabled={!isNewOrderValid}
                className="inline-flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400"
              >
                <Receipt className="h-4 w-4" />
                <span>Simpan Pesanan & Terbitkan Nota</span>
              </button>
              {!isNewOrderValid && (
                <p className="mt-2 text-center text-xs text-slate-500">
                  Lengkapi seluruh kolom wajib dengan format yang benar untuk
                  mengaktifkan tombol simpan.
                </p>
              )}
            </div>
          </form>

          {/* Real-time Calculator Summary Card */}
          <aside className="space-y-4 rounded-xl border border-slate-200 bg-white p-5 sm:p-6 lg:col-span-5 lg:self-start">
            <h3 className="text-base font-semibold text-slate-900">
              Kalkulator Biaya Real-Time
            </h3>
            <p className="text-xs text-slate-500">
              Rincian tagihan dihitung otomatis berdasarkan layanan dan berat
              timbangan.
            </p>

            <div className="divide-y divide-slate-100 border-y border-slate-100 text-sm">
              <div className="flex items-center justify-between py-3">
                <span className="text-slate-600">Jenis Layanan</span>
                <ServiceBadge serviceType={serviceType} showEstimate />
              </div>
              <div className="flex items-center justify-between py-3">
                <span className="text-slate-600">Tarif per Kilogram</span>
                <span className="font-mono font-semibold text-slate-900 tabular-nums">
                  {formatRupiah(serviceCfg.pricePerKg)}
                </span>
              </div>
              <div className="flex items-center justify-between py-3">
                <span className="text-slate-600">Berat Input</span>
                <span className="font-mono font-semibold text-slate-900 tabular-nums">
                  {!weightError && parsedWeight > 0
                    ? `${parsedWeight.toFixed(1)} kg`
                    : '0,0 kg'}
                </span>
              </div>
              <div className="flex items-center justify-between py-3">
                <span className="text-slate-600">Metode Pembayaran</span>
                <span className="font-semibold text-slate-900">{paymentMethod}</span>
              </div>
            </div>

            <div className="rounded-xl border border-blue-100 bg-blue-50/70 p-4">
              <p className="text-xs font-medium text-blue-700">
                Total Tagihan Pembayaran
              </p>
              <p className="mt-1 font-mono text-3xl font-bold tracking-tight text-blue-800 tabular-nums">
                {formatRupiah(calculatedCost)}
              </p>
              <p className="mt-1.5 flex items-center gap-1.5 text-xs text-blue-700/80">
                <Clock className="h-3.5 w-3.5" />
                <span>Estimasi selesai dalam {serviceCfg.estimatedHours} jam</span>
              </p>
            </div>
          </aside>
        </div>
      )}

      {/* TAB 3: PENUGASAN KURIR (UC-05) */}
      {activeTab === 'penugasan' && (
        <div className="space-y-6">
          <div className="rounded-xl border border-slate-200 bg-white p-5">
            <div className="border-b border-slate-100 pb-4">
              <h2 className="text-base font-semibold text-slate-900">
                Permintaan Antar-Jemput Menunggu Kurir ({pendingLogisticsOrders.length})
              </h2>
              <p className="mt-1 text-xs text-slate-500">
                Pilih kurir tersedia (Budi, Andi, Reza). Sistem otomatis mengecek
                bentrok jadwal pada tanggal & jam yang sama.
              </p>
            </div>

            {pendingLogisticsOrders.length === 0 ? (
              <div className="py-10 text-center">
                <CheckCircle2 className="mx-auto h-8 w-8 text-emerald-500" />
                <p className="mt-2 text-sm font-semibold text-slate-900">
                  Semua permintaan antar-jemput sudah ditugaskan
                </p>
                <p className="mt-1 text-xs text-slate-500">
                  Permintaan baru dari Portal Pelanggan akan muncul otomatis di sini.
                </p>
              </div>
            ) : (
              <div className="mt-4 space-y-4">
                {pendingLogisticsOrders.map((order) => {
                  const task = order.logisticsTask!;
                  const chosen = selectedCouriers[order.id] ?? '';

                  return (
                    <div
                      key={order.id}
                      className="rounded-xl border border-slate-200 bg-slate-50/40 p-4 sm:p-5"
                    >
                      <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                        <div className="space-y-2">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="font-mono text-sm font-bold text-slate-900 tabular-nums">
                              {order.id}
                            </span>
                            <TaskTypeBadge type={task.type} />
                            <ServiceBadge serviceType={order.serviceType} />
                            <StatusBadge status={order.status} />
                          </div>

                          <div className="text-sm">
                            <span className="font-semibold text-slate-900">
                              {order.customerName}
                            </span>
                            <span className="mx-2 text-slate-300">·</span>
                            <span className="font-mono text-xs text-slate-600 tabular-nums">
                              {order.customerPhone}
                            </span>
                          </div>

                          <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600">
                            <span className="inline-flex items-center gap-1.5 font-mono tabular-nums">
                              <Calendar className="h-3.5 w-3.5 text-slate-400" />
                              {task.date} · {task.time}
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                              <MapPin className="h-3.5 w-3.5 text-slate-400" />
                              {task.address}
                            </span>
                          </div>

                          {task.notes && (
                            <p className="text-xs text-slate-600">
                              <span className="font-medium text-slate-700">Catatan:</span>{' '}
                              {task.notes}
                            </p>
                          )}
                        </div>

                        {/* Courier Selector + Conflict Check */}
                        <div className="w-full space-y-3 rounded-xl border border-slate-200 bg-white p-3.5 lg:w-[360px] lg:shrink-0">
                          <p className="text-xs font-semibold text-slate-700">
                            Pilih Kurir Tersedia
                          </p>
                          <div className="space-y-1.5">
                            {COURIERS.map((c) => {
                              const conflict = getCourierConflict(
                                c.name,
                                task.date,
                                task.time,
                                order.id
                              );
                              const isSelected = chosen === c.name;
                              return (
                                <button
                                  key={c.name}
                                  type="button"
                                  disabled={Boolean(conflict)}
                                  onClick={() =>
                                    setSelectedCouriers((prev) => ({
                                      ...prev,
                                      [order.id]: c.name,
                                    }))
                                  }
                                  className={`flex min-h-[42px] w-full items-center justify-between rounded-lg border px-3 py-2 text-left text-xs transition-colors ${
                                    conflict
                                      ? 'cursor-not-allowed border-rose-200 bg-rose-50/50 text-rose-700'
                                      : isSelected
                                        ? 'border-blue-600 bg-blue-50 text-blue-900'
                                        : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                                  }`}
                                >
                                  <div>
                                    <span className="font-semibold">{c.name}</span>
                                    <span className="ml-1.5 text-[11px] opacity-75">
                                      ({c.vehicle})
                                    </span>
                                  </div>
                                  {conflict ? (
                                    <span className="font-mono text-[11px] font-semibold text-rose-600 tabular-nums">
                                      Bentrok ({conflict.id})
                                    </span>
                                  ) : (
                                    <span className="text-[11px] font-medium text-emerald-700">
                                      Tersedia
                                    </span>
                                  )}
                                </button>
                              );
                            })}
                          </div>

                          <button
                            type="button"
                            disabled={!chosen}
                            onClick={() => {
                              if (!chosen) return;
                              onRequestConfirm({
                                title: 'Konfirmasi Penugasan Kurir?',
                                description: `Tugaskan Kurir ${chosen} untuk ${task.type === 'pickup' ? 'menjemput cucian kotor' : 'mengantar cucian selesai'} pesanan ${order.id} pada ${task.date} pukul ${task.time}.`,
                                confirmLabel: `Tugaskan ${chosen}`,
                                variant: 'primary',
                                onConfirm: () => {
                                  onAssignCourier(order.id, chosen);
                                  setSelectedCouriers((prev) => {
                                    const copy = { ...prev };
                                    delete copy[order.id];
                                    return copy;
                                  });
                                },
                              });
                            }}
                            className="inline-flex min-h-[42px] w-full items-center justify-center gap-1.5 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white transition-colors hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400"
                          >
                            <UserCheck className="h-4 w-4" />
                            <span>Konfirmasi Penugasan</span>
                          </button>
                        </div>
                      </div>
                    </div>
                  );
                })}
              </div>
            )}
          </div>

          {/* Active Scheduled Courier Tasks */}
          <div className="rounded-xl border border-slate-200 bg-white p-5">
            <h3 className="text-base font-semibold text-slate-900">
              Jadwal Kurir Sedang Berjalan ({activeCourierOrders.length})
            </h3>
            {activeCourierOrders.length === 0 ? (
              <p className="mt-2 text-xs text-slate-500">
                Belum ada kurir yang sedang bertugas saat ini.
              </p>
            ) : (
              <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {activeCourierOrders.map((order) => {
                  const t = order.logisticsTask!;
                  return (
                    <div
                      key={order.id}
                      className="rounded-xl border border-slate-200 p-4 space-y-2"
                    >
                      <div className="flex items-center justify-between gap-2">
                        <span className="font-mono text-xs font-bold text-slate-900 tabular-nums">
                          {order.id}
                        </span>
                        <TaskTypeBadge type={t.type} />
                      </div>
                      <p className="text-sm font-semibold text-slate-900">
                        Kurir: {t.courierName} · {order.customerName}
                      </p>
                      <p className="font-mono text-xs text-slate-500 tabular-nums">
                        Jadwal: {t.date} · {t.time}
                      </p>
                      <StatusBadge status={order.status} />
                    </div>
                  );
                })}
              </div>
            )}
          </div>
        </div>
      )}

      {/* TAB 4: ARSIP BUKTI KURIR */}
      {activeTab === 'arsip' && (
        <div className="rounded-xl border border-slate-200 bg-white p-5">
          <div className="border-b border-slate-100 pb-4">
            <h2 className="text-base font-semibold text-slate-900">
              Arsip Foto Bukti Serah Terima Kurir ({proofArchive.length})
            </h2>
            <p className="mt-1 text-xs text-slate-500">
              Dokumentasi foto yang diunggah kurir saat penjemputan maupun
              pengantaran ke pelanggan.
            </p>
          </div>

          {proofArchive.length === 0 ? (
            <div className="py-12 text-center">
              <ImageIcon className="mx-auto h-8 w-8 text-slate-300" />
              <p className="mt-2 text-sm font-semibold text-slate-800">
                Belum ada foto bukti tersimpan
              </p>
              <p className="mt-1 text-xs text-slate-500">
                Foto bukti yang diunggah kurir pada Role Kurir akan tersimpan di sini.
              </p>
            </div>
          ) : (
            <div className="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              {proofArchive.map((item) => (
                <article
                  key={item.key}
                  className="overflow-hidden rounded-xl border border-slate-200 bg-white p-3.5 space-y-3"
                >
                  <ProofImage
                    src={item.task.proofPhotoUrl}
                    alt={`Bukti ${item.task.type} pesanan ${item.orderId}`}
                    className="h-44 w-full object-cover"
                  />
                  <div className="space-y-1.5">
                    <div className="flex items-center justify-between gap-2">
                      <span className="font-mono text-xs font-bold text-blue-600 tabular-nums">
                        {item.orderId}
                      </span>
                      <TaskTypeBadge type={item.task.type} />
                    </div>
                    <p className="text-sm font-semibold text-slate-900">
                      {item.customerName}
                    </p>
                    <p className="text-xs text-slate-600">
                      Kurir: <span className="font-medium">{item.task.courierName}</span>
                    </p>
                    <p className="font-mono text-[11px] text-slate-500 tabular-nums">
                      Selesai: {formatDateTime(item.task.completedAt)}
                    </p>
                  </div>
                </article>
              ))}
            </div>
          )}
        </div>
      )}

      {/* Modal Timbang untuk Order Jemputan */}
      <WeighPickupModal
        key={weighTarget?.id ?? 'weigh-closed'}
        order={weighTarget}
        onClose={() => setWeighTarget(null)}
        onSubmit={onWeighPickupOrder}
      />
    </div>
  );
}
