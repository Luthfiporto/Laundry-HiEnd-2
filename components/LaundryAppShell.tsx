'use client';

import { useCallback, useState, useSyncExternalStore } from 'react';
import { AnimatePresence, motion } from 'motion/react';
import {
  Briefcase,
  User,
  Truck,
  RotateCcw,
  Sparkles,
} from 'lucide-react';
import {
  ConfirmDialogState,
  CourierName,
  LaundryOrder,
  OrderStatus,
  PaymentMethod,
  Role,
  ServiceType,
  ToastMessage,
} from '@/types/laundry';
import {
  calculateEstimatedFinish,
  formatRupiah,
  generateNextOrderId,
  SERVICE_CONFIG,
} from '@/lib/laundry-constants';
import {
  getOrdersServerSnapshot,
  getOrdersSnapshot,
  resetDemoOrdersStorage,
  saveOrdersToStorage,
  subscribeOrders,
} from '@/lib/laundry-seed';
import { KaryawanModule } from './karyawan/KaryawanModule';
import { PelangganModule } from './pelanggan/PelangganModule';
import { KurirModule } from './kurir/KurirModule';
import { ToastContainer } from './ui/ToastContainer';
import { ConfirmModal } from './ui/ConfirmModal';
import { DigitalNotaModal } from './ui/DigitalNotaModal';

const emptySubscribe = () => () => {};

export function LaundryAppShell() {
  const [role, setRole] = useState<Role>('karyawan');
  const orders = useSyncExternalStore(
    subscribeOrders,
    getOrdersSnapshot,
    getOrdersServerSnapshot
  );
  const hydrated = useSyncExternalStore(
    emptySubscribe,
    () => true,
    () => false
  );

  const [toasts, setToasts] = useState<ToastMessage[]>([]);
  const [notaOrder, setNotaOrder] = useState<LaundryOrder | null>(null);
  const [confirmDialog, setConfirmDialog] = useState<ConfirmDialogState>({
    isOpen: false,
    title: '',
    description: '',
    confirmLabel: 'Konfirmasi',
    variant: 'primary',
    onConfirm: () => {},
  });

  const pushToast = useCallback(
    (type: ToastMessage['type'], title: string, description?: string) => {
      const id = `toast-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;
      setToasts((prev) => [...prev, { id, type, title, description }]);
      setTimeout(() => {
        setToasts((prev) => prev.filter((t) => t.id !== id));
      }, 4200);
    },
    []
  );

  const dismissToast = useCallback((id: string) => {
    setToasts((prev) => prev.filter((t) => t.id !== id));
  }, []);

  const updateOrders = useCallback(
    (updater: (prev: LaundryOrder[]) => LaundryOrder[]) => {
      const current = getOrdersSnapshot();
      const next = updater(current);
      saveOrdersToStorage(next);
    },
    []
  );

  const requestConfirm = useCallback(
    (opts: Omit<ConfirmDialogState, 'isOpen'>) => {
      setConfirmDialog({ ...opts, isOpen: true });
    },
    []
  );

  // UC-01: Karyawan creates new walk-in order
  const handleCreateOrder = useCallback(
    (payload: {
      customerName: string;
      customerPhone: string;
      serviceType: ServiceType;
      weightKg: number;
      paymentMethod: PaymentMethod;
    }): LaundryOrder => {
      const now = new Date().toISOString();
      const pricePerKg = SERVICE_CONFIG[payload.serviceType].pricePerKg;
      const totalCost = Math.round(payload.weightKg * pricePerKg);

      const newId = generateNextOrderId(getOrdersSnapshot());
      const createdOrder: LaundryOrder = {
        id: newId,
        customerName: payload.customerName,
        customerPhone: payload.customerPhone,
        serviceType: payload.serviceType,
        weightKg: payload.weightKg,
        totalCost,
        paymentMethod: payload.paymentMethod,
        status: 'Ditimbang',
        createdAt: now,
        updatedAt: now,
        estimatedFinishAt: calculateEstimatedFinish(now, payload.serviceType),
        paidAt: now,
        logisticsTask: null,
        logisticsHistory: [],
        timeline: [
          {
            id: `tl-${Date.now()}`,
            timestamp: now,
            status: 'Ditimbang',
            actor: 'Karyawan',
            note: `Pesanan walk-in dicatat (${payload.weightKg.toFixed(1)} kg · ${payload.serviceType} · ${payload.paymentMethod} ${formatRupiah(totalCost)}).`,
          },
        ],
      };

      updateOrders((prev) => [createdOrder, ...prev]);

      pushToast(
        'success',
        'Pesanan berhasil disimpan',
        `Nota ${createdOrder.id} atas nama ${payload.customerName} telah diterbitkan.`
      );
      return createdOrder;
    },
    [updateOrders, pushToast]
  );

  // UC-03: Karyawan advances state machine step-by-step
  const handleAdvanceStage = useCallback(
    (orderId: string, nextStatus: OrderStatus) => {
      const now = new Date().toISOString();
      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId) return order;
          return {
            ...order,
            status: nextStatus,
            updatedAt: now,
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: nextStatus,
                actor: 'Karyawan',
                note: `Tahap proses dilanjutkan dari "${order.status}" ke "${nextStatus}".`,
              },
            ],
          };
        })
      );
      pushToast(
        'success',
        'Status diperbarui',
        `${orderId} sekarang berstatus "${nextStatus}".`
      );
    },
    [updateOrders, pushToast]
  );

  // Karyawan completes walk-in counter pickup
  const handleCompleteCounterPickup = useCallback(
    (orderId: string) => {
      const now = new Date().toISOString();
      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId) return order;
          return {
            ...order,
            status: 'Diterima Pelanggan / Selesai',
            updatedAt: now,
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: 'Diterima Pelanggan / Selesai',
                actor: 'Karyawan',
                note: 'Cucian diambil langsung oleh pelanggan di gerai.',
              },
            ],
          };
        })
      );
      pushToast(
        'success',
        'Pesanan selesai',
        `${orderId} telah diambil pelanggan di gerai.`
      );
    },
    [updateOrders, pushToast]
  );

  // Karyawan weighs a customer pickup order that arrived at the store
  const handleWeighPickupOrder = useCallback(
    (
      orderId: string,
      weightKg: number,
      serviceType: ServiceType,
      paymentMethod: PaymentMethod
    ) => {
      const now = new Date().toISOString();
      const pricePerKg = SERVICE_CONFIG[serviceType].pricePerKg;
      const totalCost = Math.round(weightKg * pricePerKg);

      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId) return order;
          return {
            ...order,
            serviceType,
            weightKg,
            totalCost,
            paymentMethod,
            status: 'Ditimbang',
            updatedAt: now,
            paidAt: now,
            estimatedFinishAt: calculateEstimatedFinish(now, serviceType),
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: 'Ditimbang',
                actor: 'Karyawan',
                note: `Berat & tagihan dilengkapi (${weightKg.toFixed(1)} kg · ${serviceType} · ${paymentMethod} ${formatRupiah(totalCost)}).`,
              },
            ],
          };
        })
      );
      pushToast(
        'success',
        'Berat & biaya dilengkapi',
        `${orderId} masuk antrean cuci dengan total ${formatRupiah(totalCost)}.`
      );
    },
    [updateOrders, pushToast]
  );

  // UC-05: Karyawan assigns courier
  const handleAssignCourier = useCallback(
    (orderId: string, courierName: CourierName) => {
      const now = new Date().toISOString();
      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId || !order.logisticsTask) return order;
          const isPickup = order.logisticsTask.type === 'pickup';
          return {
            ...order,
            status: 'Kurir Ditetapkan',
            updatedAt: now,
            logisticsTask: {
              ...order.logisticsTask,
              courierName,
              assignedAt: now,
            },
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: 'Kurir Ditetapkan',
                actor: 'Karyawan',
                note: `Kurir ${courierName} ditugaskan untuk ${isPickup ? 'penjemputan' : 'pengantaran'} (${order.logisticsTask.date} ${order.logisticsTask.time}).`,
              },
            ],
          };
        })
      );
      pushToast(
        'success',
        'Kurir berhasil ditugaskan',
        `${courierName} dijadwalkan untuk pesanan ${orderId}.`
      );
    },
    [updateOrders, pushToast]
  );

  // UC-05: Pelanggan creates pickup request (unweighed)
  const handleCreatePickupOrder = useCallback(
    (payload: {
      customerName: string;
      customerPhone: string;
      serviceType: ServiceType;
      date: string;
      time: string;
      address: string;
      notes: string;
    }): LaundryOrder => {
      const now = new Date().toISOString();
      const newId = generateNextOrderId(getOrdersSnapshot());
      const createdOrder: LaundryOrder = {
        id: newId,
        customerName: payload.customerName,
        customerPhone: payload.customerPhone,
        serviceType: payload.serviceType,
        weightKg: null,
        totalCost: null,
        paymentMethod: null,
        status: 'Menunggu Penjemputan',
        createdAt: now,
        updatedAt: now,
        estimatedFinishAt: null,
        paidAt: null,
        logisticsTask: {
          id: `task-${Date.now()}`,
          type: 'pickup',
          date: payload.date,
          time: payload.time,
          address: payload.address,
          notes: payload.notes,
          courierName: null,
          assignedAt: null,
          departedAt: null,
          completedAt: null,
          proofPhotoUrl: null,
        },
        logisticsHistory: [],
        timeline: [
          {
            id: `tl-${Date.now()}`,
            timestamp: now,
            status: 'Menunggu Penjemputan',
            actor: 'Pelanggan',
            note: `Permintaan jemput cucian kotor dibuat (${payload.date} · ${payload.time}). Berat & biaya Belum Ditimbang.`,
          },
        ],
      };

      updateOrders((prev) => [createdOrder, ...prev]);

      pushToast(
        'success',
        'Permintaan penjemputan dibuat',
        `Nomor Nota ${createdOrder.id} siap ditugaskan ke kurir oleh karyawan.`
      );
      return createdOrder;
    },
    [updateOrders, pushToast]
  );

  // UC-05: Pelanggan requests delivery for ready order
  const handleRequestDelivery = useCallback(
    (payload: {
      orderId: string;
      date: string;
      time: string;
      address: string;
      notes: string;
    }) => {
      const now = new Date().toISOString();
      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== payload.orderId) return order;
          return {
            ...order,
            status: 'Menunggu Penugasan Kurir',
            updatedAt: now,
            logisticsTask: {
              id: `task-${Date.now()}`,
              type: 'delivery',
              date: payload.date,
              time: payload.time,
              address: payload.address,
              notes: payload.notes,
              courierName: null,
              assignedAt: null,
              departedAt: null,
              completedAt: null,
              proofPhotoUrl: null,
            },
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: 'Menunggu Penugasan Kurir',
                actor: 'Pelanggan',
                note: `Permintaan pengantaran ke ${payload.address} (${payload.date} · ${payload.time}).`,
              },
            ],
          };
        })
      );
      pushToast(
        'success',
        'Jadwal pengantaran dikirim',
        `Permintaan antar untuk ${payload.orderId} menunggu penetapan kurir.`
      );
    },
    [updateOrders, pushToast]
  );

  // UC-07: Pelanggan confirms receipt
  const handleConfirmReceived = useCallback(
    (orderId: string) => {
      const now = new Date().toISOString();
      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId) return order;
          return {
            ...order,
            status: 'Diterima Pelanggan / Selesai',
            updatedAt: now,
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: 'Diterima Pelanggan / Selesai',
                actor: 'Pelanggan',
                note: 'Pelanggan mengonfirmasi cucian telah diterima dengan baik.',
              },
            ],
          };
        })
      );
      pushToast(
        'success',
        'Serah terima dikonfirmasi',
        `Pesanan ${orderId} telah selesai secara final.`
      );
    },
    [updateOrders, pushToast]
  );

  // UC-06: Kurir starts trip
  const handleStartTrip = useCallback(
    (orderId: string) => {
      const now = new Date().toISOString();
      let newStatusLabel: OrderStatus = 'Sedang Diantar';

      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId || !order.logisticsTask) return order;
          const isPickup = order.logisticsTask.type === 'pickup';
          newStatusLabel = isPickup ? 'Sedang Dijemput' : 'Sedang Diantar';
          const courier = order.logisticsTask.courierName ?? 'Kurir';

          return {
            ...order,
            status: newStatusLabel,
            updatedAt: now,
            logisticsTask: {
              ...order.logisticsTask,
              departedAt: now,
            },
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: newStatusLabel,
                actor: `Kurir (${courier})`,
                note: `Kurir berangkat menuju ${order.logisticsTask.address}.`,
              },
            ],
          };
        })
      );

      pushToast(
        'success',
        'Perjalanan dimulai',
        `Status ${orderId} diperbarui menjadi "${newStatusLabel}".`
      );
    },
    [updateOrders, pushToast]
  );

  // UC-07: Kurir uploads Base64 proof & completes pickup or delivery
  const handleCompleteTaskWithProof = useCallback(
    (orderId: string, proofBase64: string) => {
      const now = new Date().toISOString();
      let wasPickup = false;

      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId || !order.logisticsTask) return order;
          const courier = order.logisticsTask.courierName ?? 'Kurir';
          const completedTask = {
            ...order.logisticsTask,
            completedAt: now,
            proofPhotoUrl: proofBase64,
          };

          if (order.logisticsTask.type === 'pickup') {
            wasPickup = true;
            return {
              ...order,
              status: 'Tiba di Gerai (Siap Ditimbang)',
              updatedAt: now,
              logisticsTask: null,
              logisticsHistory: [...order.logisticsHistory, completedTask],
              timeline: [
                ...order.timeline,
                {
                  id: `tl-${Date.now()}`,
                  timestamp: now,
                  status: 'Tiba di Gerai (Siap Ditimbang)',
                  actor: `Kurir (${courier})`,
                  note: 'Cucian kotor dijemput beserta foto bukti dan telah tiba di gerai untuk ditimbang.',
                },
              ],
            };
          }

          return {
            ...order,
            status: 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)',
            updatedAt: now,
            logisticsTask: completedTask,
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)',
                actor: `Kurir (${courier})`,
                note: 'Cucian selesai diantar ke tujuan dan foto bukti serah terima telah diunggah.',
              },
            ],
          };
        })
      );

      pushToast(
        'success',
        wasPickup ? 'Cucian tiba di gerai' : 'Pengantaran selesai',
        wasPickup
          ? `${orderId} siap ditimbang oleh Karyawan di gerai.`
          : `Foto bukti ${orderId} tersimpan. Menunggu konfirmasi pelanggan.`
      );
    },
    [updateOrders, pushToast]
  );

  // UC-07: Kurir simulates 24 hours elapsed
  const handleSimulate24Hours = useCallback(
    (orderId: string) => {
      const now = new Date().toISOString();
      updateOrders((prev) =>
        prev.map((order) => {
          if (order.id !== orderId) return order;
          return {
            ...order,
            status: 'Selesai (Terkonfirmasi Otomatis)',
            updatedAt: now,
            timeline: [
              ...order.timeline,
              {
                id: `tl-${Date.now()}`,
                timestamp: now,
                status: 'Selesai (Terkonfirmasi Otomatis)',
                actor: 'Sistem (Simulasi > 24 Jam)',
                note: 'Batas waktu konfirmasi 24 jam telah terlewati tanpa kendala. Pesanan diselesaikan otomatis.',
              },
            ],
          };
        })
      );
      pushToast(
        'info',
        'Simulasi 24 jam selesai',
        `${orderId} otomatis berstatus "Selesai (Terkonfirmasi Otomatis)".`
      );
    },
    [updateOrders, pushToast]
  );

  const handleResetDemo = useCallback(() => {
    requestConfirm({
      title: 'Reset Data Demo?',
      description:
        'Seluruh perubahan pesanan, foto bukti yang diunggah, dan riwayat status akan dikembalikan ke 4 data dummy awal (INV-2026-001 s.d. INV-2026-004).',
      confirmLabel: 'Ya, Reset Data Demo',
      variant: 'danger',
      onConfirm: () => {
        resetDemoOrdersStorage();
        pushToast(
          'info',
          'Data demo direset',
          '4 pesanan awal (INV-2026-001 s.d. INV-2026-004) telah dipulihkan.'
        );
      },
    });
  }, [requestConfirm, pushToast]);

  const roleTabs: {
    id: Role;
    label: string;
    shortLabel: string;
    icon: typeof Briefcase;
  }[] = [
    {
      id: 'karyawan',
      label: 'Karyawan (Kasir & Operasional)',
      shortLabel: 'Karyawan',
      icon: Briefcase,
    },
    {
      id: 'pelanggan',
      label: 'Pelanggan',
      shortLabel: 'Pelanggan',
      icon: User,
    },
    {
      id: 'kurir',
      label: 'Kurir',
      shortLabel: 'Kurir',
      icon: Truck,
    },
  ];

  return (
    <div className="flex min-h-screen flex-col bg-slate-50">
      {/* Sticky Header Top-Bar with Prominent Role Switcher */}
      <header className="no-print sticky top-0 z-40 border-b border-slate-200 bg-white/95 backdrop-blur-md">
        <div className="mx-auto flex max-w-7xl flex-col gap-2.5 px-4 py-2.5 sm:px-6 md:h-16 md:flex-row md:items-center md:justify-between md:gap-6 md:py-0">
          <div className="flex items-center justify-between gap-3">
            <div className="flex items-center gap-2.5">
              <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-blue-600 text-white">
                <Sparkles className="h-4 w-4" />
              </div>
              <span className="text-base font-bold tracking-tight text-slate-900 whitespace-nowrap sm:text-lg">
                Sistem Laundry HiEnd 2
              </span>
            </div>
          </div>

          {/* Role Switcher */}
          <div
            role="tablist"
            aria-label="Role Switcher"
            className="grid grid-cols-3 gap-1 rounded-xl border border-slate-200 bg-slate-100 p-1 md:flex md:items-center"
          >
            {roleTabs.map((item) => {
              const Icon = item.icon;
              const active = role === item.id;
              return (
                <button
                  key={item.id}
                  role="tab"
                  aria-selected={active}
                  type="button"
                  onClick={() => setRole(item.id)}
                  className={`inline-flex min-h-[36px] items-center justify-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-semibold whitespace-nowrap transition-all sm:px-3.5 ${
                    active
                      ? 'bg-blue-600 text-white shadow-xs'
                      : 'text-slate-600 hover:bg-white/70 hover:text-slate-900'
                  }`}
                >
                  <Icon className="h-3.5 w-3.5 shrink-0" />
                  <span className="hidden lg:inline">{item.label}</span>
                  <span className="lg:hidden">{item.shortLabel}</span>
                </button>
              );
            })}
          </div>
        </div>
      </header>

      {/* Main Content Viewport */}
      <main className="mx-auto w-full max-w-7xl flex-1 px-4 py-6 sm:px-6 sm:py-8">
        {!hydrated ? (
          <div className="space-y-4">
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
              {[1, 2, 3, 4].map((n) => (
                <div
                  key={n}
                  className="h-28 animate-pulse rounded-xl border border-slate-200 bg-white"
                />
              ))}
            </div>
            <div className="h-96 animate-pulse rounded-xl border border-slate-200 bg-white" />
          </div>
        ) : (
          <AnimatePresence mode="wait">
            <motion.div
              key={role}
              initial={{ opacity: 0, y: 6 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -4 }}
              transition={{ duration: 0.15 }}
            >
              {role === 'karyawan' && (
                <KaryawanModule
                  orders={orders}
                  onCreateOrder={handleCreateOrder}
                  onAdvanceStage={handleAdvanceStage}
                  onCompleteCounterPickup={handleCompleteCounterPickup}
                  onWeighPickupOrder={handleWeighPickupOrder}
                  onAssignCourier={handleAssignCourier}
                  onOpenNota={setNotaOrder}
                  onRequestConfirm={requestConfirm}
                />
              )}

              {role === 'pelanggan' && (
                <PelangganModule
                  orders={orders}
                  onCreatePickupOrder={handleCreatePickupOrder}
                  onRequestDelivery={handleRequestDelivery}
                  onConfirmReceived={handleConfirmReceived}
                  onOpenNota={setNotaOrder}
                  onRequestConfirm={requestConfirm}
                />
              )}

              {role === 'kurir' && (
                <KurirModule
                  orders={orders}
                  onStartTrip={handleStartTrip}
                  onCompleteTaskWithProof={handleCompleteTaskWithProof}
                  onSimulate24Hours={handleSimulate24Hours}
                  onNotifyError={(title, desc) =>
                    pushToast('error', title, desc)
                  }
                  onRequestConfirm={requestConfirm}
                />
              )}
            </motion.div>
          </AnimatePresence>
        )}
      </main>

      {/* Clean Footer with Reset Data Demo */}
      <footer className="no-print border-t border-slate-200 bg-white">
        <div className="mx-auto flex max-w-7xl flex-col items-center justify-between gap-3 px-4 py-4 text-xs text-slate-500 sm:flex-row sm:px-6">
          <p>
            Sistem Laundry HiEnd 2 · Prototipe Manajemen Operasional Multi-Peran
          </p>
          <button
            type="button"
            onClick={handleResetDemo}
            className="inline-flex min-h-[38px] items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3.5 py-1.5 text-xs font-semibold text-slate-700 transition-colors hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700"
          >
            <RotateCcw className="h-3.5 w-3.5" />
            <span>Reset Data Demo</span>
          </button>
        </div>
      </footer>

      {/* Global Overlays */}
      <ToastContainer toasts={toasts} onDismiss={dismissToast} />
      <ConfirmModal
        dialog={confirmDialog}
        onClose={() => setConfirmDialog((prev) => ({ ...prev, isOpen: false }))}
      />
      <DigitalNotaModal
        order={notaOrder}
        onClose={() => setNotaOrder(null)}
        onCopySuccess={() =>
          pushToast('success', 'Nota disalin', 'Detail nota disalin ke clipboard.')
        }
      />
    </div>
  );
}
