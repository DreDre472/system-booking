import Link from "next/link";
import { logout } from "./actions";
import { requireUser } from "@/lib/auth";

export default async function AppLayout({
  children,
}: Readonly<{ children: React.ReactNode }>) {
  const user = await requireUser();

  return (
    <div className="app-shell">
      <aside className="sidebar">
        <Link aria-label="PPCC Booking home" className="brand" href="/dashboard">
          <span aria-hidden="true" className="brand-mark">◷</span>
          <span>PPCC Booking</span>
        </Link>
        <div>
          <p className="nav-label">Workspace</p>
          <nav aria-label="Main navigation" className="nav-links">
            <Link href="/dashboard">Dashboard</Link>
            <Link href="/bookings">Bookings</Link>
          </nav>
        </div>
        <div className="sidebar-user">
          {user.name}
          <span>{user.role}</span>
        </div>
      </aside>
      <div className="main">
        <header className="topbar">
          <form action={logout}>
            <button className="logout-button" type="submit">Sign out</button>
          </form>
        </header>
        <main className="content">{children}</main>
      </div>
    </div>
  );
}
