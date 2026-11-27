import type { Metadata } from 'next';
import { Plus_Jakarta_Sans, JetBrains_Mono } from 'next/font/google';
import './globals.css';

const plusJakarta = Plus_Jakarta_Sans({
  subsets: ['latin'],
  weight: ['400', '500', '600', '700'],
  variable: '--font-sans',
  display: 'swap',
});

const jetbrainsMono = JetBrains_Mono({
  subsets: ['latin'],
  weight: ['400', '500', '600'],
  variable: '--font-mono',
  display: 'swap',
});

export const metadata: Metadata = {
  title: 'Sistem Laundry HiEnd 2',
  description:
    'Sistem manajemen operasional laundry terpadu untuk Karyawan, Pelanggan, dan Kurir.',
  openGraph: {
    title: 'Sistem Laundry HiEnd 2',
    description:
      'Sistem manajemen operasional laundry terpadu untuk Karyawan, Pelanggan, dan Kurir.',
    type: 'website',
  },
  twitter: {
    card: 'summary_large_image',
    title: 'Sistem Laundry HiEnd 2',
    description:
      'Sistem manajemen operasional laundry terpadu untuk Karyawan, Pelanggan, dan Kurir.',
  },
};

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="id" className={`${plusJakarta.variable} ${jetbrainsMono.variable}`}>
      <body
        suppressHydrationWarning
        className="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased selection:bg-blue-100 selection:text-blue-900"
      >
        {children}
      </body>
    </html>
  );
}
