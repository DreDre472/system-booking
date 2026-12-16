import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "PPCC Booking",
  description: "Booking and task monitoring",
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html lang="en">
      <body>{children}</body>
    </html>
  );
}
