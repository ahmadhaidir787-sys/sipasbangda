import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "SIPAS-BANGDA | Sistem Informasi Pengelolaan Administrasi Surat",
  description:
    "Aplikasi pengelolaan surat masuk, surat keluar, disposisi, dan monitoring tindak lanjut Ditjen Bina Pembangunan Daerah.",
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html lang="id">
      <body className="min-h-screen bg-slate-50 text-slate-900 antialiased">
        {children}
      </body>
    </html>
  );
}
