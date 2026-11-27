'use client';

import { useState } from 'react';
import { ImageOff, Maximize2, X } from 'lucide-react';

interface ProofImageProps {
  src: string | null | undefined;
  alt: string;
  className?: string;
  allowZoom?: boolean;
}

export function ProofImage({
  src,
  alt,
  className = 'h-40 w-full object-cover',
  allowZoom = true,
}: ProofImageProps) {
  const [hasError, setHasError] = useState(false);
  const [isZoomed, setIsZoomed] = useState(false);

  if (!src || hasError) {
    return (
      <div
        className={`flex flex-col items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-center text-slate-400 ${className}`}
      >
        <ImageOff className="h-6 w-6" />
        <span className="text-xs font-medium text-slate-500">
          Foto bukti tidak tersedia
        </span>
      </div>
    );
  }

  return (
    <>
      <div className="group relative overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img
          src={src}
          alt={alt}
          referrerPolicy="no-referrer"
          onError={() => setHasError(true)}
          className={className}
        />
        {allowZoom && (
          <button
            type="button"
            onClick={() => setIsZoomed(true)}
            aria-label="Perbesar foto bukti"
            className="absolute right-2 bottom-2 inline-flex min-h-[34px] items-center gap-1.5 rounded-lg bg-slate-900/75 px-2.5 py-1 text-xs font-medium text-white backdrop-blur-sm transition-opacity hover:bg-slate-900"
          >
            <Maximize2 className="h-3.5 w-3.5" />
            <span>Perbesar</span>
          </button>
        )}
      </div>

      {isZoomed && (
        <div
          role="dialog"
          aria-modal="true"
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
          onClick={() => setIsZoomed(false)}
        >
          <div
            className="relative max-h-[90vh] w-full max-w-2xl overflow-hidden rounded-2xl border border-slate-700 bg-slate-900 p-2"
            onClick={(e) => e.stopPropagation()}
          >
            <button
              type="button"
              onClick={() => setIsZoomed(false)}
              aria-label="Tutup tampilan penuh"
              className="absolute top-4 right-4 z-10 flex h-9 w-9 items-center justify-center rounded-full bg-slate-900/80 text-white hover:bg-slate-800"
            >
              <X className="h-5 w-5" />
            </button>
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img
              src={src}
              alt={alt}
              referrerPolicy="no-referrer"
              className="max-h-[82vh] w-full rounded-xl object-contain"
            />
          </div>
        </div>
      )}
    </>
  );
}
