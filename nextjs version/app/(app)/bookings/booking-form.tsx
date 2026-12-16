"use client";

import { useActionState, useState } from "react";
import { createBooking, type BookingState } from "../actions";

type TaskOption = {
  id: string;
  agency: string;
  name: string;
  requiredFormIds: string[];
};

type FormOption = { id: string; name: string };
type ClientOption = { id: string; name: string };

const initialState: BookingState = {};

export function BookingForm({
  clients,
  tasks,
  forms,
}: {
  clients: ClientOption[];
  tasks: TaskOption[];
  forms: FormOption[];
}) {
  const [state, formAction, pending] = useActionState(createBooking, initialState);
  const [selectedTasks, setSelectedTasks] = useState<string[]>([]);
  const [selectedForms, setSelectedForms] = useState<string[]>([]);

  function toggleTask(task: TaskOption) {
    const wasSelected = selectedTasks.includes(task.id);
    setSelectedTasks((current) =>
      wasSelected ? current.filter((id) => id !== task.id) : [...current, task.id],
    );
    if (!wasSelected) {
      setSelectedForms((current) => Array.from(new Set([...current, ...task.requiredFormIds])));
    }
  }

  function toggleForm(formId: string) {
    setSelectedForms((current) =>
      current.includes(formId) ? current.filter((id) => id !== formId) : [...current, formId],
    );
  }

  return (
    <form action={formAction} className="stack">
      {state.error && <p className="feedback" role="alert">{state.error}</p>}
      {state.success && <p className="feedback success" role="status">Booking created.</p>}

      <div className="form-grid">
        <label className="field">
          Date received
          <input defaultValue={new Date().toISOString().slice(0, 10)} name="receivedDate" required type="date" />
        </label>
        <label className="field">
          Client
          <select defaultValue="" name="clientId" required>
            <option disabled value="">Select a client</option>
            {clients.map((client) => <option key={client.id} value={client.id}>{client.name}</option>)}
          </select>
        </label>
      </div>

      <div>
        <p className="field" id="tasks-label">Tasks</p>
        <div aria-labelledby="tasks-label" className="checklist">
          {tasks.map((task) => (
            <label className="check-row" key={task.id}>
              <input
                checked={selectedTasks.includes(task.id)}
                name="taskIds"
                onChange={() => toggleTask(task)}
                type="checkbox"
                value={task.id}
              />
              <span>{task.agency ? `${task.agency} — ` : ""}{task.name}</span>
            </label>
          ))}
          {tasks.length === 0 && <span className="muted">Add tasks in Laravel before migrating settings.</span>}
        </div>
      </div>

      <div>
        <p className="field" id="forms-label">Required forms and documents</p>
        <div aria-labelledby="forms-label" className="checklist">
          {forms.map((form) => (
            <label className="check-row" key={form.id}>
              <input
                checked={selectedForms.includes(form.id)}
                name="formIds"
                onChange={() => toggleForm(form.id)}
                type="checkbox"
                value={form.id}
              />
              <span>{form.name}</span>
              {selectedForms.includes(form.id) && (
                <input
                  aria-label={`Quantity for ${form.name}`}
                  defaultValue="1"
                  min="1"
                  max="999"
                  name={`quantity_${form.id}`}
                  style={{ width: 62, minHeight: 28, padding: "3px 6px" }}
                  type="number"
                />
              )}
            </label>
          ))}
        </div>
      </div>

      <div>
        <button className="primary-button" disabled={pending || clients.length === 0 || tasks.length === 0} type="submit">
          {pending ? "Saving..." : "Create booking"}
        </button>
      </div>
    </form>
  );
}
