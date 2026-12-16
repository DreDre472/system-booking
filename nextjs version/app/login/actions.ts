"use server";

import { compare } from "bcryptjs";
import { redirect } from "next/navigation";
import { z } from "zod";
import { createSession } from "@/lib/auth";
import { prisma } from "@/lib/prisma";

export type LoginState = { error?: string };

const loginSchema = z.object({
  email: z.email().max(255),
  password: z.string().min(1).max(255),
});

export async function login(
  _previousState: LoginState,
  formData: FormData,
): Promise<LoginState> {
  const parsed = loginSchema.safeParse({
    email: String(formData.get("email") ?? "").trim().toLowerCase(),
    password: String(formData.get("password") ?? ""),
  });

  if (!parsed.success) return { error: "Enter a valid email and password." };

  const user = await prisma.user.findUnique({
    where: { email: parsed.data.email },
    select: { id: true, password: true, status: true },
  });

  if (!user || user.status !== "active") {
    return { error: "The email or password is incorrect." };
  }

  const hash = user.password.replace(/^\$2y\$/, "$2b$");
  const passwordMatches = await compare(parsed.data.password, hash);
  if (!passwordMatches) return { error: "The email or password is incorrect." };

  await createSession(user.id);
  redirect("/dashboard");
}
