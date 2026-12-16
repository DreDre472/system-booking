<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ExpenseCatalogItem;
use App\Models\FormItem;
use App\Models\Task;
use App\Models\TaskMonitoring;
use App\Models\TaskMonitoringFormNote;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BookingController extends Controller
{
    /**
     * Show booking form.
     */
    public function index(): View
    {
        $clients = Client::query()
            ->select(['id', 'client_name'])
            ->orderBy('client_name')
            ->get();

        $contactPersons = Client::query()
            ->select(['id', 'contact_person'])
            ->whereNotNull('contact_person')
            ->where('contact_person', '!=', '')
            ->orderBy('contact_person')
            ->get();

        $tasks = Task::query()
            ->select(['id', 'agency', 'task_name', 'required_forms_documents'])
            ->orderBy('task_name')
            ->get();

        $forms = FormItem::query()
            ->select(['id', 'form_name'])
            ->orderBy('form_name')
            ->get();

        $expenseCatalog = $this->expenseCatalog();

        // Paginate with eager loading to reduce N+1
        $monitorings = TaskMonitoring::query()
            ->with([
                'client:id,client_name',
                'task:id,task_name',
                'assignedResponsiblePerson:id,contact_person',
                'formNotes:task_monitoring_id,form_id,note_status',
            ])
            ->latest('created_at')
            ->paginate(10, ['*'], 'monitorings_page');

        $formNamesById = $forms->pluck('form_name', 'id');

        // Build lookup maps from eager-loaded relations
        $formStatusesByMonitoringAndForm = [];
        foreach ($monitorings as $monitoring) {
            foreach ($monitoring->formNotes as $note) {
                $formStatusesByMonitoringAndForm[$monitoring->id.'-'.$note->form_id] = strtolower((string) $note->note_status);
            }
        }

        $taskNamesById = $tasks->pluck('task_name', 'id');

        return view('bookings', compact('clients', 'contactPersons', 'tasks', 'forms', 'monitorings', 'formNamesById', 'formStatusesByMonitoringAndForm', 'taskNamesById', 'expenseCatalog'));
    }

    /**
     * Store a newly created monitoring task entry.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $taskIds = array_values(array_unique(array_map('intval', (array) $request->input('type_of_task', []))));
        $request->merge(['type_of_task' => $taskIds]);

        $validated = $request->validate([
            'date_task_received' => ['required', 'date'],
            'client_name' => ['required', 'integer', 'exists:clients,id'],
            'type_of_task' => ['required', 'array', 'min:1'],
            'type_of_task.*' => ['integer', 'distinct', 'exists:tasks,id'],
            'required_forms_documents' => ['nullable', 'array'],
            'required_forms_documents.*' => ['integer', 'exists:forms,id'],
            'required_forms_quantities' => ['nullable', 'array'],
            'required_forms_quantities.*' => ['required', 'integer', 'min:1'],
        ]);
        $expensesBreakdown = $this->validatedExpenseBreakdown($request);

        $requiredFormIds = collect($validated['required_forms_documents'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();
        $requiredFormQuantities = collect($requiredFormIds)->mapWithKeys(fn (int $formId) => [
            $formId => max(1, (int) ($validated['required_forms_quantities'][$formId] ?? 1)),
        ])->all();

        TaskMonitoring::create([
            'date_task_received' => $validated['date_task_received'],
            'client_id' => $validated['client_name'],
            'task_id' => $validated['type_of_task'][0],
            'task_ids' => $validated['type_of_task'],
            'assigned_responsible_person_id' => $validated['client_name'],
            'required_forms_quantities' => $requiredFormQuantities,
            'required_forms_documents' => $requiredFormIds,
            'expenses_breakdown' => $expensesBreakdown,
            'submission_status' => 'pending',
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('Task created successfully.'),
            ], 201);
        }

        return Redirect::route('bookings.index')->with('status', 'task-created');
    }

    /**
     * Show the form for editing the specified monitoring entry.
     */
    public function edit(Request $request, TaskMonitoring $monitoring): View
    {
        $clients = Client::query()
            ->select(['id', 'client_name'])
            ->orderBy('client_name')
            ->get();

        $tasks = Task::query()
            ->select(['id', 'task_name'])
            ->orderBy('task_name')
            ->get();

        $contactPersons = Client::query()
            ->select(['id', 'contact_person'])
            ->whereNotNull('contact_person')
            ->where('contact_person', '!=', '')
            ->orderBy('contact_person')
            ->get();

        $forms = FormItem::query()
            ->select(['id', 'form_name'])
            ->orderBy('form_name')
            ->get();

        $notesByForm = TaskMonitoringFormNote::query()
            ->where('task_monitoring_id', $monitoring->id)
            ->get()
            ->keyBy('form_id')
            ->map(fn (TaskMonitoringFormNote $note) => [
                'notes_remarks' => $note->notes_remarks,
                'note_date' => $note->note_date ? Carbon::parse($note->note_date)->format('Y-m-d') : null,
                'note_status' => $note->note_status,
            ]);

        $showSubmissionForm = $request->boolean('show_submission_form')
            || ! empty($monitoring->date_of_submission)
            || ! empty($monitoring->receiving_officer)
            || ! empty($monitoring->acknowledgement_receipt_reference_number);

        $taskNames = $tasks->whereIn('id', $monitoring->task_ids ?: [$monitoring->task_id])->pluck('task_name')->implode(', ');
        $expenseCatalog = $this->expenseCatalog();

        return view('task-monitorings.edit', compact('monitoring', 'clients', 'tasks', 'contactPersons', 'forms', 'notesByForm', 'showSubmissionForm', 'taskNames', 'expenseCatalog'));
    }

    /**
     * Show a print-ready preview of the specified booking.
     */
    public function print(TaskMonitoring $monitoring): View
    {
        $requiredForms = $this->requiredFormsForPrint($monitoring);
        $expenses = $this->expenseSnapshotsForPrint($monitoring);
        $expenseCatalog = $this->expenseCatalog();
        $taskNames = $this->taskNamesForMonitoring($monitoring);

        return view('bookings.print', compact('monitoring', 'requiredForms', 'expenses', 'expenseCatalog', 'taskNames'));
    }

    public function updatePrintExpenses(Request $request, TaskMonitoring $monitoring): RedirectResponse
    {
        $validated = $request->validate([
            'expenses' => ['sometimes', 'array'],
            'expenses.*' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'other_expenses' => ['sometimes', 'array', 'max:50'],
            'other_expenses.*.name' => ['required', 'string', 'max:255'],
            'other_expenses.*.amount' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'download_pdf' => ['sometimes', 'boolean'],
        ]);

        $submitted = $validated['expenses'] ?? [];
        $submittedOtherExpenses = $validated['other_expenses'] ?? [];
        $submittedIds = array_keys($submitted);
        $invalidKeys = array_filter($submittedIds, fn ($id): bool => ! ctype_digit((string) $id) || (int) $id < 1);
        $catalogById = ExpenseCatalogItem::query()
            ->whereIn('id', array_map('intval', $submittedIds))
            ->get(['id', 'name', 'default_amount'])
            ->keyBy('id');
        if ($invalidKeys !== [] || $catalogById->count() !== count($submittedIds)) {
            throw ValidationException::withMessages([
                'expenses' => __('Select only expense items from the current catalog.'),
            ]);
        }

        $existingExpenses = collect($monitoring->expenses_breakdown ?? [])
            ->filter(fn ($expense): bool => is_array($expense) && isset($expense['catalog_id']))
            ->keyBy(fn (array $expense) => (int) $expense['catalog_id']);

        $catalogExpenses = collect($submitted)
            ->map(function ($amount, $catalogId) use ($catalogById, $existingExpenses): array {
                $item = $catalogById->get((int) $catalogId);
                $existing = $existingExpenses->get((int) $catalogId);

                return [
                    'catalog_id' => (int) $catalogId,
                    'catalog_name' => $existing['catalog_name'] ?? $item->name,
                    'expense_amount' => (float) $amount,
                ];
            })
            ->values();
        $otherExpenses = collect($submittedOtherExpenses)
            ->map(fn (array $expense): array => [
                'catalog_id' => null,
                'catalog_name' => trim($expense['name']),
                'expense_amount' => (float) $expense['amount'],
            ]);

        $monitoring->update([
            'expenses_breakdown' => $expensesBreakdown,
        ]);

        if (($validated['download_pdf'] ?? false) === true || $request->boolean('download_pdf')) {
            return Redirect::route('bookings.pdf', $monitoring);
        }

        return Redirect::route('bookings.print', $monitoring)->with('status', 'expenses-updated');
    }

    /**
     * Download a PDF of the specified booking.
     */
    public function downloadPdf(TaskMonitoring $monitoring)
    {
        $requiredForms = $this->requiredFormsForPrint($monitoring);
        $expenses = $this->expenseSnapshotsForPrint($monitoring);
        $taskNames = $this->taskNamesForMonitoring($monitoring);

        return Pdf::loadView('bookings.print', compact('monitoring', 'requiredForms', 'expenses', 'taskNames') + ['isPdf' => true])
            ->download('booking-'.$monitoring->id.'.pdf');
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, ExpenseCatalogItem> */
    private function expenseCatalog(): \Illuminate\Database\Eloquent\Collection
    {
        return ExpenseCatalogItem::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'default_amount']);
    }

    private function taskNamesForMonitoring(TaskMonitoring $monitoring): string
    {
        return Task::query()
            ->whereIn('id', $monitoring->task_ids ?: [$monitoring->task_id])
            ->orderBy('task_name')
            ->pluck('task_name')
            ->implode(', ');
    }

    /**
     * @return list<array{catalog_id: int|null, catalog_name: string, expense_amount: float}>
     */
    private function validatedExpenseBreakdown(Request $request, ?TaskMonitoring $monitoring = null, bool $preserveWhenOmitted = false): array
    {
        if ($preserveWhenOmitted
            && ! $request->boolean('expense_editor_submitted')
            && ! $request->exists('expenses')
            && ! $request->exists('other_expenses')) {
            return $monitoring?->expenses_breakdown ?? [];
        }

        $validated = $request->validate([
            'expenses' => ['sometimes', 'array'],
            'expenses.*' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'other_expenses' => ['sometimes', 'array', 'max:50'],
            'other_expenses.*.name' => ['required', 'string', 'max:255'],
            'other_expenses.*.amount' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'expense_editor_submitted' => ['sometimes', 'boolean'],
        ]);

        $submitted = $validated['expenses'] ?? [];
        $submittedIds = array_keys($submitted);
        $invalidKeys = array_filter($submittedIds, fn ($id): bool => ! ctype_digit((string) $id) || (int) $id < 1);
        $catalogById = ExpenseCatalogItem::query()
            ->whereIn('id', array_map('intval', $submittedIds))
            ->get(['id', 'name'])
            ->keyBy('id');

        if ($invalidKeys !== [] || $catalogById->count() !== count($submittedIds)) {
            throw ValidationException::withMessages([
                'expenses' => __('Select only expense items from the current catalog.'),
            ]);
        }

        $existingCatalogExpenses = collect($monitoring?->expenses_breakdown ?? [])
            ->filter(fn ($expense): bool => is_array($expense) && isset($expense['catalog_id']))
            ->keyBy(fn (array $expense) => (int) $expense['catalog_id']);

        $catalogExpenses = collect($submitted)
            ->map(function ($amount, $catalogId) use ($catalogById, $existingCatalogExpenses): array {
                $item = $catalogById->get((int) $catalogId);
                $existing = $existingCatalogExpenses->get((int) $catalogId);

                return [
                    'catalog_id' => (int) $catalogId,
                    'catalog_name' => $existing['catalog_name'] ?? $item->name,
                    'expense_amount' => (float) $amount,
                ];
            });
        $otherExpenses = collect($validated['other_expenses'] ?? [])
            ->map(fn (array $expense): array => [
                'catalog_id' => null,
                'catalog_name' => trim($expense['name']),
                'expense_amount' => (float) $expense['amount'],
            ]);

        return $catalogExpenses->concat($otherExpenses)->values()->all();
    }

    /**
     * Load the booking data shared by the preview and PDF responses.
     */
    private function requiredFormsForPrint(TaskMonitoring $monitoring)
    {
        $monitoring->load(['client', 'task', 'assignedResponsiblePerson']);

        $requiredFormIds = collect($monitoring->required_forms_documents ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $formsById = FormItem::query()
            ->whereIn('id', $requiredFormIds)
            ->get()
            ->keyBy('id');
        $notesByForm = TaskMonitoringFormNote::query()
            ->where('task_monitoring_id', $monitoring->id)
            ->get()
            ->keyBy('form_id');

        return $requiredFormIds->map(fn (int $formId) => [
            'id' => $formId,
            'name' => $formsById->get($formId)?->form_name ?? __('Unknown form'),
            'status' => strtolower(trim((string) ($notesByForm->get($formId)?->note_status ?? 'pending'))),
            'note' => $notesByForm->get($formId)?->notes_remarks,
            'note_date' => $notesByForm->get($formId)?->note_date,
            'quantity' => max(1, (int) ($monitoring->required_forms_quantities[$formId] ?? 1)),
        ]);
    }

    private function expenseSnapshotsForPrint(TaskMonitoring $monitoring)
    {
        return collect($monitoring->expenses_breakdown ?? [])
            ->filter(fn ($expense): bool => is_array($expense)
                && array_key_exists('catalog_id', $expense)
                && isset($expense['catalog_name'], $expense['expense_amount']))
            ->map(fn (array $expense, int $index): array => [
                'id' => $expense['catalog_id'] === null ? 'other-'.$index : (int) $expense['catalog_id'],
                'is_other' => $expense['catalog_id'] === null,
                'name' => (string) $expense['catalog_name'],
                'expense_amount' => (float) $expense['expense_amount'],
            ])
            ->values();
    }

    /**
     * Update the specified monitoring entry.
     */
    public function update(Request $request, TaskMonitoring $monitoring): RedirectResponse
    {
        $taskIds = array_values(array_unique(array_map('intval', (array) $request->input('type_of_task', []))));
        $request->merge(['type_of_task' => $taskIds]);

        $validated = $request->validate([
            'date_task_received' => ['required', 'date'],
            'client_name' => ['required', 'integer', 'exists:clients,id'],
            'type_of_task' => ['required', 'array', 'min:1'],
            'type_of_task.*' => ['integer', 'distinct', 'exists:tasks,id'],
            'assigned_responsible_person' => ['required', 'integer', 'exists:clients,id'],
            'required_forms_documents' => ['nullable', 'array'],
            'required_forms_documents.*' => ['integer', 'exists:forms,id'],
            'required_forms_quantities' => ['nullable', 'array'],
            'required_forms_quantities.*' => ['required', 'integer', 'min:1'],
            'date_of_submission' => ['nullable', 'date'],
            'receiving_officer' => ['nullable', 'string', 'max:255'],
            'acknowledgement_receipt_reference_number' => ['nullable', 'string', 'max:255'],
            'submission_decision' => ['nullable', 'string', 'in:pending,declined,accepted'],
            'submission_notes' => ['nullable', 'string'],
            'submission_notes_input' => ['nullable', 'string'],
            'existing_submission_notes' => ['nullable', 'string'],
        ]);
        $expensesBreakdown = $this->validatedExpenseBreakdown($request, $monitoring, true);

        $existingSubmissionNotes = trim((string) ($validated['existing_submission_notes'] ?? ($validated['submission_notes'] ?? $monitoring->submission_notes ?? '')));
        $newSubmissionNote = trim((string) ($validated['submission_notes_input'] ?? ''));

        $combinedSubmissionNotes = $existingSubmissionNotes;

        if ($newSubmissionNote !== '') {
            $combinedSubmissionNotes = $existingSubmissionNotes === ''
                ? $newSubmissionNote
                : $existingSubmissionNotes."\n".$newSubmissionNote;
        }

        $requiredFormIds = collect($validated['required_forms_documents'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();
        $requiredFormQuantities = collect($requiredFormIds)->mapWithKeys(fn (int $formId) => [
            $formId => max(1, (int) ($validated['required_forms_quantities'][$formId] ?? $monitoring->required_forms_quantities[$formId] ?? 1)),
        ])->all();
        $monitoring->update([
            'date_task_received' => $validated['date_task_received'],
            'client_id' => $validated['client_name'],
            'task_id' => $validated['type_of_task'][0],
            'task_ids' => $validated['type_of_task'],
            'assigned_responsible_person_id' => $validated['assigned_responsible_person'],
            'required_forms_documents' => $requiredFormIds,
            'required_forms_quantities' => $requiredFormQuantities,
            'expenses_breakdown' => $expensesBreakdown,
            'date_of_submission' => $validated['date_of_submission'] ?? null,
            'receiving_officer' => $validated['receiving_officer'] ?? null,
            'acknowledgement_receipt_reference_number' => $validated['acknowledgement_receipt_reference_number'] ?? null,
            'submission_decision' => $validated['submission_decision'] ?? null,
            'submission_notes' => $combinedSubmissionNotes !== '' ? $combinedSubmissionNotes : null,
            'submission_status' => ($validated['submission_decision'] ?? null) === 'accepted' ? 'completed' : 'pending',
        ]);

        return Redirect::route('bookings.edit', ['monitoring' => $monitoring, 'show_submission_form' => 1])
            ->withFragment('submission-action')
            ->with('status', 'task-updated');
    }

    /**
     * Remove the specified task monitoring entry.
     */
    public function destroy(TaskMonitoring $monitoring): RedirectResponse
    {
        $monitoring->delete();

        return Redirect::route('bookings.index', ['tab' => 'monitoring'])
            ->with('status', 'task-deleted');
    }

    /**
     * Save notes/remarks for a required form under a monitoring entry.
     */
    public function saveFormNote(Request $request, TaskMonitoring $monitoring): RedirectResponse
    {
        $validated = $request->validate([
            'form_id' => ['required', 'integer', 'exists:forms,id'],
            'notes_remarks_input' => ['nullable', 'string'],
            'existing_notes_remarks' => ['nullable', 'string'],
            'note_date' => ['nullable', 'date'],
            'note_status' => ['required', 'string', 'in:completed,pending'],
        ]);

        $existingRemarks = trim((string) ($validated['existing_notes_remarks'] ?? ''));
        $newRemark = trim((string) ($validated['notes_remarks_input'] ?? ''));

        $combinedRemarks = $existingRemarks;

        if ($newRemark !== '') {
            $combinedRemarks = $existingRemarks === ''
                ? $newRemark
                : $existingRemarks."\n".$newRemark;
        }

        TaskMonitoringFormNote::updateOrCreate(
            [
                'task_monitoring_id' => $monitoring->id,
                'form_id' => $validated['form_id'],
            ],
            [
                'notes_remarks' => $combinedRemarks !== '' ? $combinedRemarks : null,
                'note_date' => $validated['note_date'] ?? null,
                'note_status' => $validated['note_status'],
            ]
        );

        return Redirect::route('bookings.edit', $monitoring)->with('status', 'form-note-saved');
    }

}
