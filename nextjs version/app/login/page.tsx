import { redirect } from "next/navigation";
import { getCurrentUser } from "@/lib/auth";
import { LoginForm } from "./login-form";

export const dynamic = "force-dynamic";

export default async function LoginPage() {
  if (await getCurrentUser()) redirect("/dashboard");

  return (
    <main className="auth-shell">
      <section aria-labelledby="login-title" className="auth-card">
        <div className="brand" style={{ padding: 0, color: "var(--brand)" }}>
          <span aria-hidden="true" className="brand-mark" style={{ borderColor: "var(--brand)", color: "var(--brand)" }}>◷</span>
          <span>PPCC Booking</span>
        </div>
        <h1 id="login-title">Welcome back</h1>
        <p>Sign in with your existing booking account.</p>
        <LoginForm />
      </section>
    </main>
  );
}
