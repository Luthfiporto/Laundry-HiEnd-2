import { LaundryOrder } from '@/types/laundry';
import { getTodayDateInput, STORAGE_KEY } from './laundry-constants';

function hoursAgo(hours: number): string {
  return new Date(Date.now() - hours * 60 * 60 * 1000).toISOString();
}

function hoursFrom(iso: string, hours: number): string {
  return new Date(new Date(iso).getTime() + hours * 60 * 60 * 1000).toISOString();
}

export function createInitialDummyOrders(): LaundryOrder[] {
  const today = getTodayDateInput();

  const inv1Created = hoursAgo(2.5);
  const inv2Created = hoursAgo(6);
  const inv3Created = hoursAgo(12);
  const inv4Created = hoursAgo(0.75);

  return [
    {
      id: 'INV-2026-001',
      customerName: 'Rina Wijaya',
      customerPhone: '081234567890',
      serviceType: 'Kilat',
      weightKg: 4.5,
      totalCost: 54000,
      paymentMethod: 'QRIS',
      status: 'Sedang Dicuci',
      createdAt: inv1Created,
      updatedAt: hoursAgo(1.5),
      estimatedFinishAt: hoursFrom(inv1Created, 6),
      paidAt: inv1Created,
      logisticsTask: null,
      logisticsHistory: [],
      timeline: [
        {
          id: 'tl-1-1',
          timestamp: inv1Created,
          status: 'Ditimbang',
          actor: 'Karyawan',
          note: 'Pesanan masuk di gerai (4,5 kg · Layanan Kilat · QRIS Rp 54.000).',
        },
        {
          id: 'tl-1-2',
          timestamp: hoursAgo(1.5),
          status: 'Sedang Dicuci',
          actor: 'Karyawan',
          note: 'Masuk mesin cuci prioritas Kilat.',
        },
      ],
    },
    {
      id: 'INV-2026-002',
      customerName: 'Bagus Pratama',
      customerPhone: '085678901234',
      serviceType: 'Express',
      weightKg: 6.0,
      totalCost: 54000,
      paymentMethod: 'Tunai',
      status: 'Siap Diambil/Diantar',
      createdAt: inv2Created,
      updatedAt: hoursAgo(0.5),
      estimatedFinishAt: hoursFrom(inv2Created, 24),
      paidAt: inv2Created,
      logisticsTask: null,
      logisticsHistory: [],
      timeline: [
        {
          id: 'tl-2-1',
          timestamp: inv2Created,
          status: 'Ditimbang',
          actor: 'Karyawan',
          note: 'Pesanan masuk di gerai (6,0 kg · Layanan Express · Tunai Rp 54.000).',
        },
        {
          id: 'tl-2-2',
          timestamp: hoursAgo(4.5),
          status: 'Sedang Dicuci',
          actor: 'Karyawan',
          note: 'Proses pencucian dimulai.',
        },
        {
          id: 'tl-2-3',
          timestamp: hoursAgo(2),
          status: 'Sedang Disetrika',
          actor: 'Karyawan',
          note: 'Masuk tahap setrika uap & pelipatan.',
        },
        {
          id: 'tl-2-4',
          timestamp: hoursAgo(0.5),
          status: 'Siap Diambil/Diantar',
          actor: 'Karyawan',
          note: 'Cucian selesai dikemas rapi dan siap diambil atau diantar.',
        },
      ],
    },
    {
      id: 'INV-2026-003',
      customerName: 'Siti Nurhaliza',
      customerPhone: '082198765432',
      serviceType: 'Reguler',
      weightKg: 8.0,
      totalCost: 48000,
      paymentMethod: 'QRIS',
      status: 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)',
      createdAt: inv3Created,
      updatedAt: hoursAgo(0.3),
      estimatedFinishAt: hoursFrom(inv3Created, 48),
      paidAt: inv3Created,
      logisticsTask: {
        id: 'task-3-del',
        type: 'delivery',
        date: today,
        time: '13:00',
        address: 'Jl. Wijaya II No. 18, Kebayoran Baru, Jakarta Selatan',
        notes: 'Letakkan di bangku teras depan jika tidak ada orang.',
        courierName: 'Budi',
        assignedAt: hoursAgo(1.2),
        departedAt: hoursAgo(0.8),
        completedAt: hoursAgo(0.3),
        proofPhotoUrl: '/images/laundry_delivery_proof.jpg',
      },
      logisticsHistory: [],
      timeline: [
        {
          id: 'tl-3-1',
          timestamp: inv3Created,
          status: 'Ditimbang',
          actor: 'Karyawan',
          note: 'Pesanan masuk (8,0 kg · Layanan Reguler · QRIS Rp 48.000).',
        },
        {
          id: 'tl-3-2',
          timestamp: hoursAgo(9),
          status: 'Sedang Dicuci',
          actor: 'Karyawan',
          note: 'Proses pencucian reguler.',
        },
        {
          id: 'tl-3-3',
          timestamp: hoursAgo(5),
          status: 'Sedang Disetrika',
          actor: 'Karyawan',
          note: 'Proses setrika & pengharum pakaian.',
        },
        {
          id: 'tl-3-4',
          timestamp: hoursAgo(2),
          status: 'Siap Diambil/Diantar',
          actor: 'Karyawan',
          note: 'Siap untuk dikirim ke alamat pelanggan.',
        },
        {
          id: 'tl-3-5',
          timestamp: hoursAgo(1.2),
          status: 'Kurir Ditetapkan',
          actor: 'Karyawan',
          note: 'Ditugaskan ke Kurir Budi untuk pengantaran.',
        },
        {
          id: 'tl-3-6',
          timestamp: hoursAgo(0.8),
          status: 'Sedang Diantar',
          actor: 'Kurir (Budi)',
          note: 'Kurir berangkat menuju Jl. Wijaya II No. 18.',
        },
        {
          id: 'tl-3-7',
          timestamp: hoursAgo(0.3),
          status: 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)',
          actor: 'Kurir (Budi)',
          note: 'Paket tiba di tujuan dan foto bukti serah terima telah diunggah.',
        },
      ],
    },
    {
      id: 'INV-2026-004',
      customerName: 'Dimas Saputra',
      customerPhone: '087811223344',
      serviceType: 'Express',
      weightKg: null,
      totalCost: null,
      paymentMethod: null,
      status: 'Menunggu Penjemputan',
      createdAt: inv4Created,
      updatedAt: inv4Created,
      estimatedFinishAt: null,
      paidAt: null,
      logisticsTask: {
        id: 'task-4-pick',
        type: 'pickup',
        date: today,
        time: '15:00',
        address: 'Jl. Kemang Raya No. 45, Mampang Prapatan, Jakarta Selatan',
        notes: 'Cucian 2 kantong besar, hubungi satpam gerbang depan.',
        courierName: null,
        assignedAt: null,
        departedAt: null,
        completedAt: null,
        proofPhotoUrl: null,
      },
      logisticsHistory: [],
      timeline: [
        {
          id: 'tl-4-1',
          timestamp: inv4Created,
          status: 'Menunggu Penjemputan',
          actor: 'Pelanggan',
          note: 'Permintaan jemput cucian kotor dibuat (Belum Ditimbang · Jadwal 15:00).',
        },
      ],
    },
  ];
}

const EMPTY_SNAPSHOT: LaundryOrder[] = [];
let cachedOrders: LaundryOrder[] | null = null;
const listeners = new Set<() => void>();

function emitOrdersChange() {
  for (const listener of listeners) {
    listener();
  }
}

export function subscribeOrders(listener: () => void): () => void {
  listeners.add(listener);
  if (typeof window !== 'undefined') {
    const onStorage = (e: StorageEvent) => {
      if (e.key === STORAGE_KEY) {
        cachedOrders = null;
        emitOrdersChange();
      }
    };
    window.addEventListener('storage', onStorage);
    return () => {
      listeners.delete(listener);
      window.removeEventListener('storage', onStorage);
    };
  }
  return () => {
    listeners.delete(listener);
  };
}

export function getOrdersSnapshot(): LaundryOrder[] {
  if (typeof window === 'undefined') return EMPTY_SNAPSHOT;
  if (cachedOrders !== null) return cachedOrders;
  cachedOrders = loadOrdersFromStorage();
  return cachedOrders;
}

export function getOrdersServerSnapshot(): LaundryOrder[] {
  return EMPTY_SNAPSHOT;
}

export function loadOrdersFromStorage(): LaundryOrder[] {
  if (typeof window === 'undefined') return EMPTY_SNAPSHOT;
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) {
      const seed = createInitialDummyOrders();
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify(seed));
      return seed;
    }
    const parsed = JSON.parse(raw);
    if (!Array.isArray(parsed) || parsed.length === 0) {
      const seed = createInitialDummyOrders();
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify(seed));
      return seed;
    }
    return parsed as LaundryOrder[];
  } catch {
    return createInitialDummyOrders();
  }
}

export function saveOrdersToStorage(orders: LaundryOrder[]): void {
  cachedOrders = orders;
  if (typeof window !== 'undefined') {
    try {
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify(orders));
    } catch {
      // Storage quota or restricted mode fallback
    }
  }
  emitOrdersChange();
}

export function resetDemoOrdersStorage(): LaundryOrder[] {
  const fresh = createInitialDummyOrders();
  saveOrdersToStorage(fresh);
  return fresh;
}
