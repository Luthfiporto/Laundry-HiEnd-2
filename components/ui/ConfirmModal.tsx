'use client';

import { AnimatePresence, motion } from 'motion/react';
import { AlertTriangle, CheckCircle2, HelpCircle, X } from 'lucide-react';
import { ConfirmDialogState } from '@/types/laundry';

interface ConfirmModalProps {
  dialog: ConfirmDialogState;
  onClose: () => void;
}

export function ConfirmModal({ dialog, onClose }: ConfirmModalProps) {
  const variant = dialog.variant ?? 'primary';

  const buttonClass =
    variant === 'danger'
      ? 'bg-rose-600 hover:bg-rose-700 text-white'
      : variant === 'success'
        ? 'bg-emerald-600 hover:bg-emerald-700 text-white'
        : 'bg-blue-600 hover:bg-blue-700 text-white';

  const Icon =
    variant === 'danger'
      ? AlertTriangle
      : variant === 'success'
        ? CheckCircle2
        : HelpCircle;

  const iconBgClass =
    variant === 'danger'
      ? 'bg-rose-50 text-rose-600 border-rose-100'
      : variant === 'success'
        ? 'bg-emerald-50 text-emerald-600 border-emerald-100'
        : 'bg-blue-50 text-blue-600 border-blue-100';

  return (
    <AnimatePresence>
      {dialog.isOpen && (
        <div
          role="dialog"
          aria-modal="true"
          className="fixed inset-0 z-50 flex items-center justify-center p-4"
        >
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            transition={{ duration: 0.15 }}
            onClick={onClose}
            className="fixed inset-0 bg-slate-900/40 backdrop-blur-[2px]"
          />
          <motion.div
            initial={{ opacity: 0, scale: 0.96, y: 8 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.96, y: 8 }}
            transition={{ duration: 0.16 }}
            className="relative z-10 w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-xl"
          >
            <button
              type="button"
              onClick={onClose}
              aria-label="Tutup dialog"
              className="absolute top-4 right-4 flex h-8 w-8 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-700"
            >
              <X className="h-4 w-4" />
            </button>

            <div className="flex items-start gap-4">
              <div
                className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border ${iconBgClass}`}
              >
                <Icon className="h-5 w-5" />
              </div>
              <div className="min-w-0 flex-1 pr-4">
                <h3 className="text-base font-semibold text-slate-900">
                  {dialog.title}
                </h3>
                <p className="mt-1.5 text-sm leading-relaxed text-slate-600">
                  {dialog.description}
                </p>
              </div>
            </div>

            <div className="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
              <button
                type="button"
                onClick={onClose}
                className="min-h-[40px] rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50"
              >
                Batal
              </button>
              <button
                type="button"
                onClick={() => {
                  dialog.onConfirm();
                  onClose();
                }}
                className={`min-h-[40px] rounded-lg px-4 py-2 text-sm font-semibold transition-colors ${buttonClass}`}
              >
                {dialog.confirmLabel}
              </button>
            </div>
          </motion.div>
        </div>
      )}
    </AnimatePresence>
  );
}
