'use client';

import { useState } from 'react';
import { ChevronDown, ChevronUp, History } from 'lucide-react';
import { TimelineEvent } from '@/types/laundry';
import { formatDateTime } from '@/lib/laundry-constants';

interface OrderTimelineProps {
  events: TimelineEvent[];
  defaultExpanded?: boolean;
  compactLimit?: number;
}

export function OrderTimeline({
  events,
  defaultExpanded = false,
  compactLimit = 2,
}: OrderTimelineProps) {
  const [expanded, setExpanded] = useState(defaultExpanded);

  if (!events || events.length === 0) {
    return (
      <p className="text-xs text-slate-400">Belum ada riwayat aktivitas.</p>
    );
  }

  const ordered = [...events].reverse(); // Terbaru di atas
  const visible = expanded ? ordered : ordered.slice(0, compactLimit);
  const hasMore = ordered.length > compactLimit;

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between gap-2">
        <span className="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500">
          <History className="h-3.5 w-3.5 text-slate-400" />
          <span>Riwayat Waktu ({ordered.length})</span>
        </span>
        {hasMore && (
          <button
            type="button"
            onClick={() => setExpanded((prev) => !prev)}
            className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 hover:text-blue-700"
          >
            <span>{expanded ? 'Ringkas' : `Lihat semua (${ordered.length})`}</span>
            {expanded ? (
              <ChevronUp className="h-3.5 w-3.5" />
            ) : (
              <ChevronDown className="h-3.5 w-3.5" />
            )}
          </button>
        )}
      </div>

      <ol className="space-y-1.5 border-l border-slate-200 pl-3">
        {visible.map((ev, index) => (
          <li key={ev.id} className="relative text-xs leading-relaxed">
            <span
              aria-hidden="true"
              className={`absolute -left-[16.5px] top-1.5 h-2 w-2 rounded-full border border-white ${
                index === 0 ? 'bg-blue-600' : 'bg-slate-300'
              }`}
            />
            <div className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
              <span className="font-semibold text-slate-800">{ev.status}</span>
              <span className="font-mono text-[11px] text-slate-500 tabular-nums">
                {formatDateTime(ev.timestamp)}
              </span>
              <span className="text-[11px] text-slate-400">· {ev.actor}</span>
            </div>
            {ev.note && (
              <p className="text-[11px] text-slate-600">{ev.note}</p>
            )}
          </li>
        ))}
      </ol>
    </div>
  );
}
