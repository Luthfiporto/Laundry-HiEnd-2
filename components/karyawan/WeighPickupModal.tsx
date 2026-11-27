'use client';

import { useState } from 'react';
import { AnimatePresence, motion } from 'motion/react';
import { Scale, X, AlertCircle } from 'lucide-react';
import { LaundryOrder, PaymentMethod, ServiceType } from '@/types/laundry';
import {
  formatRupiah,
  SERVICE_CONFIG,
  validateWeightInput,
} from '@/lib/laundry-constants';
import { ServiceBadge } from '../ui/Badges';

interface WeighPickupModalProps {
  order: LaundryOrder | null;
  onClose: () => void;
  onSubmit: (
    orderId: string,
    weightKg: number,
    serviceType: ServiceType,
    paymentMethod: PaymentMethod
  ) => void;
}

export function WeighPickupModal({
  order,
  onClose,
  onSubmit,
}: WeighPickupModalProps) {
  const [weightStr, setWeightStr] = useState(
    order?.weightKg ? String(order.weightKg) : ''
  );
  const [serviceType, setServiceType] = useState<ServiceType>(
    order?.serviceType ?? 'Express'
  );
  const [paymentMethod, setPaymentMethod] = useState<PaymentMethod>(
    order?.paymentMethod ?? 'QRIS'
  );
  const [touched, setTouched] = useState(false);

  if (!order) return null;

  const weightError = validateWeightInput(weightStr);
  const parsedWeight = Number(weightStr);
  const isWeightValid =
    !weightError && !Number.isNaN(parsedWeight) && parsedWeight > 0;
  const pricePerKg = SERVICE_CONFIG[serviceType].pricePerKg;
  const computedCost = isWeightValid ? Math.round(parsedWeight * pricePerKg) : 0;

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setTouched(true);
    if (!isWeightValid) return;
    onSubmit(
      order.id,
      Number(parsedWeight.toFixed(2)),
      serviceType,
      paymentMethod
    );
    onClose();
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
          className="fixed inset-0 bg-slate-900/45 backdrop-blur-[2px]"
        />

        <motion.div
          initial={{ opacity: 0, scale: 0.96, y: 10 }}
          animate={{ opacity: 1, scale: 1, y: 0 }}
          exit={{ opacity: 0, scale: 0.96, y: 10 }}
          transition={{ duration: 0.16 }}
          className="relative z-10 w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-xl"
        >
          <div className="flex items-start justify-between gap-4 border-b border-slate-100 pb-4">
            <div className="flex items-center gap-3">
              <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-blue-50 text-blue-600">
                <Scale className="h-5 w-5" />
              </div>
              <div>
                <h3 className="text-base font-semibold text-slate-900">
                  Lengkapi Berat & Tagihan
                </h3>
                <p className="font-mono text-xs text-slate-500 tabular-nums">
                  {order.id} · {order.customerName}
                </p>
              </div>
            </div>
            <button
              type="button"
              onClick={onClose}
              aria-label="Tutup modal timbang"
              className="flex h-8 w-8 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700"
            >
              <X className="h-4 w-4" />
            </button>
          </div>

          <form onSubmit={handleSubmit} className="mt-5 space-y-4">
            <div>
              <label
                htmlFor="pickup-weight"
                className="block text-xs font-semibold text-slate-700"
              >
                Berat Cucian Aktual (kg) <span className="text-rose-600">*</span>
              </label>
              <input
                id="pickup-weight"
                type="number"
                step="0.1"
                min="0.1"
                placeholder="Contoh: 4.5"
                value={weightStr}
                onChange={(e) => {
                  setWeightStr(e.target.value);
                  setTouched(true);
                }}
                className={`mt-1.5 w-full rounded-xl border bg-white px-3.5 py-2.5 font-mono text-sm text-slate-900 tabular-nums transition-colors focus:outline-none ${
                  touched && weightError
                    ? 'border-rose-300 focus:border-rose-500'
                    : 'border-slate-200 focus:border-blue-600'
                }`}
              />
              {touched && weightError && (
                <p className="mt-1.5 flex items-center gap-1.5 text-xs font-medium text-rose-600">
                  <AlertCircle className="h-3.5 w-3.5 shrink-0" />
                  <span>{weightError}</span>
                </p>
              )}
            </div>

            <div>
              <span className="block text-xs font-semibold text-slate-700">
                Jenis Layanan
              </span>
              <div className="mt-1.5 grid grid-cols-3 gap-2">
                {(['Kilat', 'Express', 'Reguler'] as ServiceType[]).map(
                  (svc) => {
                    const active = serviceType === svc;
                    return (
                      <button
                        key={svc}
                        type="button"
                        onClick={() => setServiceType(svc)}
                        className={`flex flex-col items-start rounded-xl border p-2.5 text-left transition-colors ${
                          active
                            ? 'border-blue-600 bg-blue-50/60'
                            : 'border-slate-200 bg-white hover:border-slate-300'
                        }`}
                      >
                        <ServiceBadge serviceType={svc} />
                        <span className="mt-1.5 font-mono text-[11px] text-slate-600 tabular-nums">
                          {formatRupiah(SERVICE_CONFIG[svc].pricePerKg)}/kg
                        </span>
                      </button>
                    );
                  }
                )}
              </div>
            </div>

            <div>
              <span className="block text-xs font-semibold text-slate-700">
                Metode Pembayaran
              </span>
              <div className="mt-1.5 grid grid-cols-2 gap-2.5">
                {(['QRIS', 'Tunai'] as PaymentMethod[]).map((method) => {
                  const active = paymentMethod === method;
                  return (
                    <button
                      key={method}
                      type="button"
                      onClick={() => setPaymentMethod(method)}
                      className={`min-h-[42px] rounded-xl border px-3 py-2 text-sm font-semibold transition-colors ${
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

            <div className="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
              <div className="flex items-center justify-between text-xs text-slate-600">
                <span>Tarif {serviceType}</span>
                <span className="font-mono tabular-nums">
                  {formatRupiah(pricePerKg)}/kg
                </span>
              </div>
              <div className="mt-2 flex items-center justify-between border-t border-slate-200 pt-2">
                <span className="text-sm font-semibold text-slate-800">
                  Total Tagihan Otomatis
                </span>
                <span className="font-mono text-lg font-bold text-blue-700 tabular-nums">
                  {isWeightValid ? formatRupiah(computedCost) : 'Rp 0'}
                </span>
              </div>
            </div>

            <div className="flex justify-end gap-2.5 pt-2">
              <button
                type="button"
                onClick={onClose}
                className="min-h-[42px] rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
              >
                Batal
              </button>
              <button
                type="submit"
                disabled={!isWeightValid}
                className="min-h-[42px] rounded-xl bg-blue-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400"
              >
                Simpan & Masuk Antrean Cuci
              </button>
            </div>
          </form>
        </motion.div>
      </div>
    </AnimatePresence>
  );
}
