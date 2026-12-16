"use client";

import { useActionState } from "react";
import { login, type LoginState } from "./actions";

const initialState: LoginState = {};

export function LoginForm() {
  const [state, formAction, pending] = useActionState(login, initialState);

  return (
    <form action={formAction} className="stack">
      {state.error && <p className="feedback" role="alert">{state.error}</p>}
      <label className="field">
        Email
        <input autoComplete="username" autoFocus maxLength={255} name="email" required type="email" />
      </label>
      <label className="field">
        Password
        <input autoComplete="current-password" maxLength={255} name="password" required type="password" />
      </label>
      <button className="primary-button" disabled={pending} type="submit">
        {pending ? "Signing in..." : "Sign in"}
      </button>
    </form>
  );
}
