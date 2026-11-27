'use client';

import { Zap, Clock, Layers, ArrowDownToLine, ArrowUpFromLine } from 'lucide-react';
import { LogisticsType, OrderStatus, ServiceType } from '@/types/laundry';
import { getStatusBadgeClass, SERVICE_CONFIG } from '@/lib/laundry-constants';

export function ServiceBadge({
  serviceType,
  showEstimate = false,
}: {
  serviceType: ServiceType;
  showEstimate?: boolean;
}) {
  const cfg = SERVICE_CONFIG[serviceType];
  const Icon =
    serviceType === 'Kilat' ? Zap : serviceType === 'Express' ? Clock : Layers;

  return (
    <span
      className={`inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 text-xs font-semibold whitespace-nowrap shrink-0 ${cfg.badgeClass}`}
    >
      <Icon className="h-3 w-3 shrink-0" />
      <span>{cfg.label}</span>
      {showEstimate && (
        <span className="font-normal opacity-80">· {cfg.estimatedHours}j</span>
      )}
    </span>
  );
}

export function StatusBadge({ status }: { status: OrderStatus }) {
  return (
    <span
      className={`inline-flex items-center rounded-md px-2.5 py-1 text-xs font-medium leading-tight ${getStatusBadgeClass(status)}`}
    >
      {status}
    </span>
  );
}

export function TaskTypeBadge({ type }: { type: LogisticsType }) {
  if (type === 'pickup') {
    return (
      <span className="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-800 whitespace-nowrap shrink-0">
        <ArrowDownToLine className="h-3 w-3 shrink-0" />
        <span>Ambil (Jemput)</span>
      </span>
    );
  }
  return (
    <span className="inline-flex items-center gap-1 rounded-md border border-blue-200 bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-800 whitespace-nowrap shrink-0">
      <ArrowUpFromLine className="h-3 w-3 shrink-0" />
      <span>Antar</span>
    </span>
  );
}
