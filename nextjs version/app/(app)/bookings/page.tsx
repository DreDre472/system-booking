import { prisma } from "@/lib/prisma";
import { BookingForm } from "./booking-form";

export const dynamic = "force-dynamic";

export default async function BookingsPage() {
  const [clients, tasks, forms, bookings] = await Promise.all([
    prisma.client.findMany({
      orderBy: { clientName: "asc" },
      select: { id: true, clientName: true },
    }),
    prisma.task.findMany({
      orderBy: { taskName: "asc" },
      select: { id: true, agency: true, taskName: true, requiredFormsDocuments: true },
    }),
    prisma.form.findMany({
      orderBy: { formName: "asc" },
      select: { id: true, formName: true },
    }),
    prisma.taskMonitoring.findMany({
      orderBy: { createdAt: "desc" },
      take: 50,
      select: {
        id: true,
        dateTaskReceived: true,
        clientId: true,
        taskId: true,
        taskIds: true,
        requiredFormsDocuments: true,
        requiredFormsQuantities: true,
        submissionStatus: true,
      },
    }),
  ]);

  const allTaskIds = new Set<string>();
  const allClientIds = new Set<string>();
  for (const booking of bookings) {
    allClientIds.add(String(booking.clientId));
    const taskIds = normalizeJsonIds(booking.taskIds);
    for (const id of taskIds.length ? taskIds : [String(booking.taskId)]) allTaskIds.add(id);
  }

  const [bookingClients, bookingTasks] = await Promise.all([
    prisma.client.findMany({
      where: { id: { in: [...allClientIds].map(BigInt) } },
      select: { id: true, clientName: true },
    }),
    prisma.task.findMany({
      where: { id: { in: [...allTaskIds].map(BigInt) } },
      select: { id: true, taskName: true },
    }),
  ]);
  const clientNames = new Map(bookingClients.map((client) => [String(client.id), client.clientName]));
  const taskNames = new Map(bookingTasks.map((task) => [String(task.id), task.taskName]));
  const formNames = new Map(forms.map((form) => [String(form.id), form.formName]));

  return (
    <>
      <div className="page-heading">
        <div>
          <h1>Bookings</h1>
          <p>Create and review task monitoring records.</p>
        </div>
      </div>

      <section aria-labelledby="create-heading" className="card">
        <div className="section-heading" style={{ marginTop: 0 }}>
          <h2 id="create-heading">New booking</h2>
        </div>
        <BookingForm
          clients={clients.map((client) => ({ id: String(client.id), name: client.clientName }))}
          tasks={tasks.map((task) => ({
            id: String(task.id),
            agency: task.agency,
            name: task.taskName,
            requiredFormIds: normalizeJsonIds(task.requiredFormsDocuments),
          }))}
          forms={forms.map((form) => ({ id: String(form.id), name: form.formName }))}
        />
      </section>

      <section aria-labelledby="bookings-heading">
        <div className="section-heading">
          <h2 id="bookings-heading">Recent bookings</h2>
          <span className="muted">Showing the latest {bookings.length}</span>
        </div>
        <div className="card table-wrap">
          {bookings.length === 0 ? (
            <p className="muted">No bookings yet.</p>
          ) : (
            <table>
              <thead>
                <tr><th>Received</th><th>Client</th><th>Task(s)</th><th>Documents</th><th>Status</th></tr>
              </thead>
              <tbody>
                {bookings.map((booking) => {
                  const taskIds = normalizeJsonIds(booking.taskIds);
                  const formIds = normalizeJsonIds(booking.requiredFormsDocuments);
                  return (
                    <tr key={String(booking.id)}>
                      <td>{formatDate(booking.dateTaskReceived)}</td>
                      <td>{clientNames.get(String(booking.clientId)) ?? "Unknown client"}</td>
                      <td>{(taskIds.length ? taskIds : [String(booking.taskId)]).map((id) => taskNames.get(id) ?? "Unknown task").join(", ")}</td>
                      <td>
                        {formIds.length
                          ? formIds.map((id) => {
                              const quantities = booking.requiredFormsQuantities;
                              const quantity = quantities && typeof quantities === "object" && !Array.isArray(quantities)
                                ? Number((quantities as Record<string, unknown>)[id] ?? 1)
                                : 1;
                              return `${formNames.get(id) ?? "Unknown form"}${quantity > 1 ? ` × ${quantity}` : ""}`;
                            }).join(", ")
                          : "—"}
                      </td>
                      <td><span className={`status-pill ${booking.submissionStatus === "completed" ? "completed" : ""}`}>{booking.submissionStatus}</span></td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
        </div>
      </section>
    </>
  );
}

function normalizeJsonIds(value: unknown): string[] {
  if (!Array.isArray(value)) return [];
  return value.map((item) => String(item)).filter((item) => /^\d+$/.test(item));
}

function formatDate(value: Date): string {
  return new Intl.DateTimeFormat("en", { dateStyle: "medium", timeZone: "UTC" }).format(value);
}
