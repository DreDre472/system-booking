"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { z } from "zod";
import { destroySession, requireUser } from "@/lib/auth";
import { prisma } from "@/lib/prisma";

export type BookingState = { error?: string; success?: boolean };

const bookingSchema = z.object({
  receivedDate: z.iso.date(),
  clientId: z.coerce.bigint().positive(),
  taskIds: z.array(z.coerce.bigint().positive()).min(1).max(20)
    .transform((ids) => Array.from(new Set(ids))),
  formIds: z.array(z.coerce.bigint().positive()).max(100)
    .transform((ids) => Array.from(new Set(ids))),
  quantities: z.record(z.string(), z.coerce.number().int().min(1).max(999)),
});

export async function createBooking(
  _previousState: BookingState,
  formData: FormData,
): Promise<BookingState> {
  const user = await requireUser();

  const rawQuantities: Record<string, string> = {};
  for (const [key, value] of formData.entries()) {
    if (key.startsWith("quantity_")) rawQuantities[key.slice("quantity_".length)] = String(value);
  }

  const parsed = bookingSchema.safeParse({
    receivedDate: formData.get("receivedDate"),
    clientId: formData.get("clientId"),
    taskIds: formData.getAll("taskIds"),
    formIds: formData.getAll("formIds"),
    quantities: rawQuantities,
  });

  if (!parsed.success) return { error: "Check the date, client, task, and document selections." };

  const [clientCount, taskRows, formCount] = await Promise.all([
    prisma.client.count({ where: { id: parsed.data.clientId } }),
    prisma.task.findMany({
      where: { id: { in: parsed.data.taskIds } },
      select: { id: true },
    }),
    prisma.form.count({ where: { id: { in: parsed.data.formIds } } }),
  ]);

  if (
    clientCount !== 1 ||
    taskRows.length !== new Set(parsed.data.taskIds.map(String)).size ||
    formCount !== new Set(parsed.data.formIds.map(String)).size
  ) {
    return { error: "One or more selected records no longer exist. Reload and try again." };
  }

  const quantities: Record<string, number> = {};
  for (const formId of parsed.data.formIds) {
    quantities[String(formId)] = parsed.data.quantities[String(formId)] ?? 1;
  }

  await prisma.$transaction(async (transaction) => {
    const booking = await transaction.taskMonitoring.create({
      data: {
        dateTaskReceived: new Date(`${parsed.data.receivedDate}T00:00:00.000Z`),
        clientId: parsed.data.clientId,
        taskId: parsed.data.taskIds[0],
        taskIds: parsed.data.taskIds.map(String),
        assignedResponsiblePersonId: parsed.data.clientId,
        requiredFormsDocuments: parsed.data.formIds.map(String),
        requiredFormsQuantities: quantities,
        submissionStatus: "pending",
      },
    });

    await transaction.auditLog.create({
      data: {
        actorId: user.id,
        actorName: user.name,
        event: "created",
        subjectType: "App\\Models\\TaskMonitoring",
        subjectId: String(booking.id),
        changedFields: [
          "date_task_received",
          "client_id",
          "task_id",
          "task_ids",
          "required_forms_documents",
          "required_forms_quantities",
        ],
        routeName: "bookings.store",
      },
    });
  });

  revalidatePath("/dashboard");
  revalidatePath("/bookings");
  return { success: true };
}

export async function logout(): Promise<void> {
  await destroySession();
  redirect("/login");
}
