<?php

namespace App\Http\Controllers;

use App\Models\TaskMonitoring;
use Barryvdh\DomPDF\Facade\Pdf;
use Generator;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class ExpenseController extends Controller
{
    private const PER_PAGE = 25;
    private const PRINT_ROW_LIMIT = 2000;

    public function index(Request $request): View
    {
        $filters = $this->validatedFilters($request);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $offset = ($page - 1) * self::PER_PAGE;
        $entriesOnPage = [];
        $expenseCount = 0;
        $totalExpenses = 0.0;
        $taskCount = 0;
        $lastTaskId = null;

        foreach ($this->expenseEntries($filters) as $entry) {
            if ($entry['task_id'] !== $lastTaskId) {
                $taskCount++;
                $lastTaskId = $entry['task_id'];
            }

            if ($expenseCount >= $offset && $expenseCount < $offset + self::PER_PAGE) {
                $entriesOnPage[] = $entry;
            }

            $expenseCount++;
            $totalExpenses += $entry['amount'];
        }

        $entries = new LengthAwarePaginator(
            $entriesOnPage,
            $expenseCount,
            self::PER_PAGE,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => $request->query(),
            ]
        );

        return view('expenses.index', [
            'entries' => $entries,
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'search' => $filters['search'] ?? '',
            'totalExpenses' => round($totalExpenses, 2),
            'expenseCount' => $expenseCount,
            'taskCount' => $taskCount,
        ]);
    }

    public function print(Request $request): View
    {
        return view('expenses.print', $this->printData($request));
    }

    public function downloadPdf(Request $request)
    {
        return Pdf::loadView('expenses.print', $this->printData($request) + ['isPdf' => true])
            ->setPaper('a4', 'landscape')
            ->download('expenses-report-'.now()->format('Ymd_His').'.pdf');
    }

    /**
     * @return array{from?: string, to?: string, search?: string}
     */
    private function validatedFilters(Request $request): array
    {
        $validator = Validator::make($request->query(), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        if ($validator->fails()) {
            abort(422, $validator->errors()->first());
        }

        return $validator->validated();
    }

    /**
     * Read monitoring records in bounded chunks and yield only matching expense lines.
     *
     * @param  array{from?: string, to?: string, search?: string}  $filters
     * @return Generator<int, array{task_id: int, date: ?string, client: string, task: string, item: string, amount: float}>
     */
    private function expenseEntries(array $filters): Generator
    {
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $query = TaskMonitoring::query()
            ->with(['client:id,client_name', 'task:id,task_name'])
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('date_task_received', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('date_task_received', '<=', $to));

        foreach ($query->lazyByIdDesc(250) as $monitoring) {
            foreach ($monitoring->expenses_breakdown ?? [] as $expense) {
                if (! is_array($expense)
                    || ! array_key_exists('catalog_id', $expense)
                    || ! isset($expense['catalog_name'], $expense['expense_amount'])) {
                    continue;
                }

                $entry = [
                    'task_id' => (int) $monitoring->id,
                    'date' => $monitoring->date_task_received?->format('Y-m-d'),
                    'client' => $monitoring->client?->client_name ?? '—',
                    'task' => $monitoring->task?->task_name ?? '—',
                    'item' => (string) $expense['catalog_name'],
                    'amount' => (float) $expense['expense_amount'],
                ];

                if ($search !== '' && ! str_contains(mb_strtolower(implode(' ', [
                    $entry['task_id'],
                    $entry['client'],
                    $entry['task'],
                    $entry['item'],
                ])), $search)) {
                    continue;
                }

                yield $entry;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function printData(Request $request): array
    {
        $filters = $this->validatedFilters($request);
        $entries = [];
        $totalExpenses = 0.0;
        $taskCount = 0;
        $lastTaskId = null;

        foreach ($this->expenseEntries($filters) as $entry) {
            if (count($entries) >= self::PRINT_ROW_LIMIT) {
                abort(422, __('This report is too large for print or PDF. Narrow the date range.'));
            }

            if ($entry['task_id'] !== $lastTaskId) {
                $taskCount++;
                $lastTaskId = $entry['task_id'];
            }

            $entries[] = $entry;
            $totalExpenses += $entry['amount'];
        }

        return [
            'entries' => collect($entries),
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'search' => trim((string) ($filters['search'] ?? '')),
            'totalExpenses' => round($totalExpenses, 2),
            'expenseCount' => count($entries),
            'taskCount' => $taskCount,
            'title' => __('Expenses Report'),
            'backUrl' => route('expenses.index', $request->query()),
            'downloadUrl' => route('expenses.pdf', $request->query()),
        ];
    }
}
