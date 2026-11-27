export type Role = 'karyawan' | 'pelanggan' | 'kurir';

export type ServiceType = 'Kilat' | 'Express' | 'Reguler';

export type PaymentMethod = 'Tunai' | 'QRIS';

export type CourierName = 'Budi' | 'Andi' | 'Reza';

export type OrderStatus =
  | 'Menunggu Penjemputan'
  | 'Kurir Ditetapkan'
  | 'Sedang Dijemput'
  | 'Tiba di Gerai (Siap Ditimbang)'
  | 'Ditimbang'
  | 'Sedang Dicuci'
  | 'Sedang Disetrika'
  | 'Siap Diambil/Diantar'
  | 'Menunggu Penugasan Kurir'
  | 'Sedang Diantar'
  | 'Selesai Diantar (Menunggu Konfirmasi Pelanggan)'
  | 'Diterima Pelanggan / Selesai'
  | 'Selesai (Terkonfirmasi Otomatis)';

export type LogisticsType = 'pickup' | 'delivery';

export interface LogisticsTask {
  id: string;
  type: LogisticsType;
  date: string; // YYYY-MM-DD
  time: string; // HH:mm
  address: string;
  notes: string;
  courierName: CourierName | null;
  assignedAt: string | null;
  departedAt: string | null;
  completedAt: string | null;
  proofPhotoUrl: string | null;
}

export interface TimelineEvent {
  id: string;
  timestamp: string;
  status: string;
  actor: string;
  note: string;
}

export interface LaundryOrder {
  id: string; // INV-2026-001
  customerName: string;
  customerPhone: string;
  serviceType: ServiceType;
  weightKg: number | null;
  totalCost: number | null;
  paymentMethod: PaymentMethod | null;
  status: OrderStatus;
  createdAt: string;
  updatedAt: string;
  estimatedFinishAt: string | null;
  paidAt: string | null;
  logisticsTask: LogisticsTask | null;
  logisticsHistory: LogisticsTask[];
  timeline: TimelineEvent[];
}

export interface ToastMessage {
  id: string;
  type: 'success' | 'error' | 'info';
  title: string;
  description?: string;
}

export interface ConfirmDialogState {
  isOpen: boolean;
  title: string;
  description: string;
  confirmLabel: string;
  variant?: 'primary' | 'danger' | 'success';
  onConfirm: () => void;
}
