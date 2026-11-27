import { CourierName, LaundryOrder, OrderStatus, ServiceType } from '@/types/laundry';

export const STORAGE_KEY = 'hiend_laundry_2_orders_v1';

export interface ServiceConfig {
  label: ServiceType;
  pricePerKg: number;
  estimatedHours: number;
  estimationLabel: string;
  priorityRank: number;
  badgeClass: string;
  dotClass: string;
}

export const SERVICE_CONFIG: Record<ServiceType, ServiceConfig> = {
  Kilat: {
    label: 'Kilat',
    pricePerKg: 12000,
    estimatedHours: 6,
    estimationLabel: 'Estimasi 6 jam',
    priorityRank: 1,
    badgeClass: 'bg-rose-50 text-rose-700 border border-rose-200',
    dotClass: 'bg-rose-600',
  },
  Express: {
    label: 'Express',
    pricePerKg: 9000,
    estimatedHours: 24,
    estimationLabel: 'Estimasi 24 jam',
    priorityRank: 2,
    badgeClass: 'bg-blue-50 text-blue-700 border border-blue-200',
    dotClass: 'bg-blue-600',
  },
  Reguler: {
    label: 'Reguler',
    pricePerKg: 6000,
    estimatedHours: 48,
    estimationLabel: 'Estimasi 48 jam',
    priorityRank: 3,
    badgeClass: 'bg-slate-100 text-slate-700 border border-slate-200',
    dotClass: 'bg-slate-500',
  },
};

export const COURIERS: { name: CourierName; vehicle: string; zone: string }[] = [
  { name: 'Budi', vehicle: 'Motor Box A', zone: 'Jakarta Selatan & Pusat' },
  { name: 'Andi', vehicle: 'Motor Box B', zone: 'Jakarta Barat & Selatan' },
  { name: 'Reza', vehicle: 'Motor Box C', zone: 'Jakarta Timur & Selatan' },
];

export const WASH_SEQUENCE: OrderStatus[] = [
  'Ditimbang',
  'Sedang Dicuci',
  'Sedang Disetrika',
  'Siap Diambil/Diantar',
];

export function getNextWashStatus(current: OrderStatus): OrderStatus | null {
  const idx = WASH_SEQUENCE.indexOf(current);
  if (idx === -1 || idx >= WASH_SEQUENCE.length - 1) return null;
  return WASH_SEQUENCE[idx + 1];
}

export function isOrderCompleted(status: OrderStatus): boolean {
  return (
    status === 'Diterima Pelanggan / Selesai' ||
    status === 'Selesai (Terkonfirmasi Otomatis)'
  );
}

export function getStatusBadgeClass(status: OrderStatus): string {
  switch (status) {
    case 'Menunggu Penjemputan':
    case 'Menunggu Penugasan Kurir':
    case 'Tiba di Gerai (Siap Ditimbang)':
      return 'bg-amber-50 text-amber-800 border border-amber-200';
    case 'Kurir Ditetapkan':
    case 'Sedang Dijemput':
    case 'Sedang Diantar':
      return 'bg-sky-50 text-sky-800 border border-sky-200';
    case 'Ditimbang':
    case 'Sedang Dicuci':
    case 'Sedang Disetrika':
      return 'bg-blue-50 text-blue-800 border border-blue-200';
    case 'Siap Diambil/Diantar':
      return 'bg-indigo-50 text-indigo-800 border border-indigo-200';
    case 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)':
      return 'bg-amber-50 text-amber-800 border border-amber-200';
    case 'Diterima Pelanggan / Selesai':
    case 'Selesai (Terkonfirmasi Otomatis)':
      return 'bg-emerald-50 text-emerald-800 border border-emerald-200';
    default:
      return 'bg-slate-100 text-slate-700 border border-slate-200';
  }
}

export function sortOrdersByPriority(orders: LaundryOrder[]): LaundryOrder[] {
  return [...orders].sort((a, b) => {
    const aDone = isOrderCompleted(a.status) ? 1 : 0;
    const bDone = isOrderCompleted(b.status) ? 1 : 0;
    if (aDone !== bDone) return aDone - bDone;

    const rankDiff =
      SERVICE_CONFIG[a.serviceType].priorityRank -
      SERVICE_CONFIG[b.serviceType].priorityRank;
    if (rankDiff !== 0) return rankDiff;

    return new Date(b.createdAt).getTime() - new Date(a.createdAt).getTime();
  });
}

export function formatRupiah(amount: number | null | undefined): string {
  if (amount === null || amount === undefined) return 'Belum Ditimbang';
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
  }).format(amount);
}

export function formatWeight(weight: number | null | undefined): string {
  if (weight === null || weight === undefined) return 'Belum Ditimbang';
  return `${weight.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 2 })} kg`;
}

export function formatDateTime(isoString: string | null | undefined): string {
  if (!isoString) return '-';
  const date = new Date(isoString);
  if (Number.isNaN(date.getTime())) return '-';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(date);
}

export function formatTimeOnly(isoString: string | null | undefined): string {
  if (!isoString) return '-';
  const date = new Date(isoString);
  if (Number.isNaN(date.getTime())) return '-';
  return new Intl.DateTimeFormat('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
  }).format(date);
}

export function getTodayDateInput(): string {
  const now = new Date();
  const year = now.getFullYear();
  const month = String(now.getMonth() + 1).padStart(2, '0');
  const day = String(now.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

export function isSameLocalDate(isoString: string | null | undefined, refDate = new Date()): boolean {
  if (!isoString) return false;
  const d = new Date(isoString);
  if (Number.isNaN(d.getTime())) return false;
  return (
    d.getFullYear() === refDate.getFullYear() &&
    d.getMonth() === refDate.getMonth() &&
    d.getDate() === refDate.getDate()
  );
}

export function validatePhoneInput(phone: string): string | null {
  const trimmed = phone.trim();
  if (!trimmed) {
    return 'Nomor WhatsApp wajib diisi.';
  }
  if (!/^[0-9]+$/.test(trimmed)) {
    return 'Nomor WhatsApp hanya boleh berisi angka (tanpa spasi, huruf, atau simbol).';
  }
  if (trimmed.length < 9 || trimmed.length > 15) {
    return 'Nomor WhatsApp harus terdiri dari 9 hingga 15 digit angka.';
  }
  return null;
}

export function validateWeightInput(rawWeight: string): string | null {
  if (!rawWeight.trim()) {
    return 'Berat pakaian wajib diisi.';
  }
  const parsed = Number(rawWeight);
  if (Number.isNaN(parsed)) {
    return 'Berat pakaian harus berupa angka yang valid.';
  }
  if (parsed <= 0) {
    return 'Berat pakaian tidak boleh 0 atau bernilai negatif.';
  }
  if (parsed > 500) {
    return 'Berat pakaian maksimal 500 kg per nota.';
  }
  return null;
}

export function formatWhatsAppUrl(phone: string, message: string): string {
  const digits = phone.replace(/\D/g, '');
  const normalized = digits.startsWith('0')
    ? `62${digits.slice(1)}`
    : digits.startsWith('62')
      ? digits
      : `62${digits}`;
  return `https://wa.me/${normalized}?text=${encodeURIComponent(message)}`;
}

export function generateNextOrderId(orders: LaundryOrder[]): string {
  const year = new Date().getFullYear();
  let maxSeq = 4;
  for (const order of orders) {
    const match = order.id.match(/INV-\d{4}-(\d+)/);
    if (match) {
      const num = parseInt(match[1], 10);
      if (!Number.isNaN(num) && num > maxSeq) {
        maxSeq = num;
      }
    }
  }
  return `INV-${year}-${String(maxSeq + 1).padStart(3, '0')}`;
}

export function calculateEstimatedFinish(startIso: string, serviceType: ServiceType): string {
  const start = new Date(startIso);
  const hours = SERVICE_CONFIG[serviceType].estimatedHours;
  return new Date(start.getTime() + hours * 60 * 60 * 1000).toISOString();
}
