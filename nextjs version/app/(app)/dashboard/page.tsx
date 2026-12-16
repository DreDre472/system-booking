import Link from "next/link";
import { prisma } from "@/lib/prisma";

export const dynamic = "force-dynamic";

export default async function DashboardPage() {
  const [bookingTotal, completedBookings, todayBookings, latestBookings] = await Promise.all([
    prisma.taskMonitoring.count(),
    prisma.taskMonitoring.count({ where: { submissionStatus: "completed" } }),
    prisma.taskMonitoring.count({
      where: { dateTaskReceived: new Date(new Date().toISOString().slice(0, 10)) },
    }),
    prisma.taskMonitoring.findMany({
      orderBy: { createdAt: "desc" },
      take: 6,
      select: {
        id: true,
        clientId: true,
        taskId: true,
        dateTaskReceived: true,
        submissionStatus: true,
      },
    }),
  ]);

  const [clients, tasks] = await Promise.all([
    prisma.client.findMany({
      where: { id: { in: latestBookings.map((booking) => booking.clientId) } },
      select: { id: true, clientName: true },
    }),
    prisma.task.findMany({
      where: { id: { in: latestBookings.map((booking) => booking.taskId) } },
      select: { id: true, taskName: true },
    }),
  ]);
  const clientNames = new Map(clients.map((client) => [String(client.id), client.clientName]));
  const taskNames = new Map(tasks.map((task) => [String(task.id), task.taskName]));
  const pendingBookings = bookingTotal - completedBookings;
  const completionRate = bookingTotal ? Math.round((completedBookings / bookingTotal) * 100) : 0;

  return (
    <>
      <div className="page-heading">
        <div>
          <h1>Dashboard</h1>
          <p>A current view of bookings and task progress.</p>
        </div>
        <Link className="primary-button" href="/bookings">Manage bookings</Link>
      </div>

      <section aria-label="Booking summary" className="stats-grid">
        <Stat label="Total bookings" value={bookingTotal} />
        <Stat label="Pending" value={pendingBookings} />
        <Stat label="Completed" value={completedBookings} />
        <Stat label="Received today" value={todayBookings} />
      </section>

      <section aria-labelledby="recent-heading" className="section-heading">
        <h2 id="recent-heading">Recent bookings</h2>
        <span className="muted">{completionRate}% completed</span>
      </section>
      <section className="card table-wrap">
        {latestBookings.length === 0 ? (
          <p className="muted">No bookings yet. Create one to get started.</p>
        ) : (
          <table>
            <thead>
              <tr><th>Received</th><th>Client</th><th>Task</th><th>Status</th></tr>
            </thead>
            <tbody>
              {latestBookings.map((booking) => (
                <tr key={String(booking.id)}>
                  <td>{formatDate(booking.dateTaskReceived)}</td>
                  <td>{clientNames.get(String(booking.clientId)) ?? "Unknown client"}</td>
                  <td>{taskNames.get(String(booking.taskId)) ?? "Unknown task"}</td>
                  <td><span className={`status-pill ${booking.submissionStatus === "completed" ? "completed" : ""}`}>{booking.submissionStatus}</span></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </>
  );
}

function Stat({ label, value }: { label: string; value: number }) {
  return (
    <div className="stat-card">
      <div className="stat-label">{label}</div>
      <div className="stat-value">{value.toLocaleString()}</div>
    </div>
  );
}

function formatDate(value: Date): string {
  return new Intl.DateTimeFormat("en", { dateStyle: "medium", timeZone: "UTC" }).format(value);
}
