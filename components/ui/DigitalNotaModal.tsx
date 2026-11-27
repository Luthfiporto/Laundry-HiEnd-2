'use client';

import { useState } from 'react';
import { motion, AnimatePresence } from 'motion/react';
import { Check, Copy, Printer, X, Receipt } from 'lucide-react';
import { LaundryOrder } from '@/types/laundry';
import {
  formatDateTime,
  formatRupiah,
  formatWeight,
  SERVICE_CONFIG,
} from '@/lib/laundry-constants';
import { ServiceBadge, StatusBadge } from './Badges';

interface DigitalNotaModalProps {
  order: LaundryOrder | null;
  onClose: () => void;
  onCopySuccess: () => void;
}

export function DigitalNotaModal({
  order,
  onClose,
  onCopySuccess,
}: DigitalNotaModalProps) {
  const [copied, setCopied] = useState(false);

  if (!order) return null;

  const cfg = SERVICE_CONFIG[order.serviceType];

  const handleCopy = async () => {
    const summaryText = [
      '=== NOTA DIGITAL LAUNDRY HiEnd 2 ===',
      `No. Nota      : ${order.id}`,
      `Pelanggan     : ${order.customerName} (${order.customerPhone})`,
      `Layanan       : ${order.serviceType} (${formatRupiah(cfg.pricePerKg)}/kg · ${cfg.estimationLabel})`,
      `Berat         : ${formatWeight(order.weightKg)}`,
      `Total Biaya   : ${formatRupiah(order.totalCost)}`,
      `Pembayaran    : ${order.paymentMethod ?? 'Belum Ditentukan'}`,
      `Status        : ${order.status}`,
      `Waktu Masuk   : ${formatDateTime(order.createdAt)}`,
      `Estimasi Jadi : ${order.estimatedFinishAt ? formatDateTime(order.estimatedFinishAt) : '-'}`,
      '======================================',
      'Gunakan Nomor Nota di atas pada Portal Pelanggan untuk melacak cucian Anda.',
    ].join('\n');

    try {
      await navigator.clipboard.writeText(summaryText);
      setCopied(true);
      onCopySuccess();
      setTimeout(() => setCopied(false), 2000);
    } catch {
      onCopySuccess();
    }
  };

  return (
    <AnimatePresence>
      <div
        role="dialog"
        aria-modal="true"
        className="fixed inset-0 z-50 flex items-center justify-center p-4"
      >
        <motion.div
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          exit={{ opacity: 0 }}
          onClick={onClose}
          className="no-print fixed inset-0 bg-slate-900/45 backdrop-blur-[2px]"
        />

        <motion.div
          initial={{ opacity: 0, scale: 0.96, y: 12 }}
          animate={{ opacity: 1, scale: 1, y: 0 }}
          exit={{ opacity: 0, scale: 0.96, y: 12 }}
          transition={{ duration: 0.18 }}
          className="relative z-10 w-full max-w-lg rounded-2xl border border-slate-200 bg-white shadow-2xl"
        >
          <div className="no-print flex items-center justify-between border-b border-slate-100 px-6 py-4">
            <div className="flex items-center gap-2.5">
              <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-blue-50 text-blue-600">
                <Receipt className="h-4 w-4" />
              </div>
              <h3 className="text-base font-semibold text-slate-900">
                Nota Digital Resmi
              </h3>
            </div>
            <button
              type="button"
              onClick={onClose}
              aria-label="Tutup nota"
              className="flex h-8 w-8 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700"
            >
              <X className="h-4 w-4" />
            </button>
          </div>

          <div id="printable-nota" className="space-y-5 p-6">
            <div className="flex flex-wrap items-start justify-between gap-3 border-b border-dashed border-slate-200 pb-4">
              <div>
                <p className="text-xs font-medium text-slate-500">
                  Sistem Laundry HiEnd 2
                </p>
                <p className="mt-1 font-mono text-xl font-bold tracking-tight text-slate-900 tabular-nums">
                  {order.id}
                </p>
                <p className="mt-0.5 text-xs text-slate-500 tabular-nums">
                  Diterbitkan: {formatDateTime(order.createdAt)}
                </p>
              </div>
              <div className="flex flex-col items-end gap-1.5">
                <ServiceBadge serviceType={order.serviceType} showEstimate />
                <StatusBadge status={order.status} />
              </div>
            </div>

            <div className="grid grid-cols-2 gap-4 text-sm">
              <div>
                <p className="text-xs text-slate-500">Nama Pelanggan</p>
                <p className="mt-0.5 font-semibold text-slate-900">
                  {order.customerName}
                </p>
              </div>
              <div>
                <p className="text-xs text-slate-500">Nomor WhatsApp</p>
                <p className="mt-0.5 font-mono font-medium text-slate-900 tabular-nums">
                  {order.customerPhone}
                </p>
              </div>
              <div>
                <p className="text-xs text-slate-500">Berat Pakaian</p>
                <p className="mt-0.5 font-mono font-semibold text-slate-900 tabular-nums">
                  {formatWeight(order.weightKg)}
                </p>
              </div>
              <div>
                <p className="text-xs text-slate-500">Tarif Layanan</p>
                <p className="mt-0.5 font-mono text-slate-900 tabular-nums">
                  {formatRupiah(cfg.pricePerKg)}/kg
                </p>
              </div>
              <div>
                <p className="text-xs text-slate-500">Metode Pembayaran</p>
                <p className="mt-0.5 font-semibold text-slate-900">
                  {order.paymentMethod ?? 'Belum Ditentukan'}
                </p>
              </div>
              <div>
                <p className="text-xs text-slate-500">Estimasi Selesai</p>
                <p className="mt-0.5 font-mono text-xs font-medium text-slate-800 tabular-nums">
                  {order.estimatedFinishAt
                    ? formatDateTime(order.estimatedFinishAt)
                    : '-'}
                </p>
              </div>
            </div>

            <div className="flex items-center justify-between rounded-xl border border-slate-200 bg-slate-50 px-4 py-3.5">
              <span className="text-sm font-medium text-slate-700">
                Total Biaya Tagihan
              </span>
              <span className="font-mono text-xl font-bold text-blue-700 tabular-nums">
                {formatRupiah(order.totalCost)}
              </span>
            </div>

            <p className="text-center text-xs text-slate-500">
              Simpan nomor nota ini untuk melacak progres pencucian secara
              real-time di Portal Pelanggan.
            </p>
          </div>

          <div className="no-print flex flex-wrap items-center justify-end gap-2.5 border-t border-slate-100 px-6 py-4">
            <button
              type="button"
              onClick={handleCopy}
              className="inline-flex min-h-[40px] items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50"
            >
              {copied ? (
                <>
                  <Check className="h-4 w-4 text-emerald-600" />
                  <span>Tersalin</span>
                </>
              ) : (
                <>
                  <Copy className="h-4 w-4" />
                  <span>Salin Nota</span>
                </>
              )}
            </button>
            <button
              type="button"
              onClick={() => window.print()}
              className="inline-flex min-h-[40px] items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-blue-700"
            >
              <Printer className="h-4 w-4" />
              <span>Cetak Nota</span>
            </button>
          </div>
        </motion.div>
      </div>
    </AnimatePresence>
  );
}
