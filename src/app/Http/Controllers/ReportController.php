<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Task;
use App\Models\TaskMonitoring;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const PREVIEW_LIMIT = 200;
    private const PDF_ROW_LIMIT = 2000;

    /**
     * Show a bounded preview of the selected report.
     */
    public function index(Request $request): Response
    {
        [$title, $headers, $rows] = $this->reportData($request);
        $preview = [];

        foreach ($rows as $row) {
            $preview[] = $row;
            if (count($preview) > self::PREVIEW_LIMIT) {
                break;
            }
        }

        $previewLimited = count($preview) > self::PREVIEW_LIMIT;
        if ($previewLimited) {
            array_pop($preview);
        }

        return response()->view('reports.index', [
            'reportType' => $this->validatedFilters($request)['type'] ?? 'clients',
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'title' => $title,
            'headers' => $headers,
            'rows' => $preview,
            'previewLimited' => $previewLimited,
        ]);
    }

    /**
     * Stream the complete selected report as an Excel-compatible CSV file.
     */
    public function export(Request $request): StreamedResponse
    {
        [$title, $headers, $rows] = $this->reportData($request);
        $filename = Str::slug($title, '_').'_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($headers, $rows): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new \RuntimeException('Unable to open the CSV output stream.');
            }

            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $headers);

            foreach ($rows as $row) {
                fputcsv($output, array_map($this->safeCsvCell(...), $row));
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Download a bounded PDF report; use CSV for larger result sets.
     */
    public function exportPdf(Request $request)
    {
        [$title, $headers, $rows] = $this->reportData($request);
        $rows = $this->boundedPdfRows($rows);
        $filename = Str::slug($title, '_').'_'.now()->format('Ymd_His').'.pdf';

        return Pdf::loadView('reports.pdf', [
            'title' => $title,
            'headers' => $headers,
            'rows' => $rows,
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ])->setPaper('a4', 'landscape')->download($filename);
    }

    /**
     * Show a print-friendly report, with the same row limit as PDF export.
     */
    public function print(Request $request): Response
    {
        [$title, $headers, $rows] = $this->reportData($request);
        $rows = $this->boundedPdfRows($rows);

        return response()->view('reports.print', [
            'title' => $title,
            'headers' => $headers,
            'rows' => $rows,
            'from' => $request->query('from'),
            'to' => $request->query('to'),
            'reportType' => $this->validatedFilters($request)['type'] ?? 'clients',
        ]);
    }

    /**
     * @return array{0: string, 1: list<string>, 2: LazyCollection<int, list<string|int|null>>}
     */
    private function reportData(Request $request): array
    {
        $filters = $this->validatedFilters($request);
        $type = $filters['type'] ?? 'clients';
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        return match ($type) {
            'tasks' => $this->tasksReport($from, $to),
            'bookings' => $this->bookingsReport($from, $to),
            'staff' => $this->responsibleContactsReport($from, $to),
            default => $this->clientsReport($from, $to),
        };
    }

    /**
     * @return array{type?: string, from?: string, to?: string}
     */
    private function validatedFilters(Request $request): array
    {
        $validator = Validator::make($request->query(), [
            'type' => ['nullable', Rule::in(['clients', 'tasks', 'bookings', 'staff'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        if ($validator->fails()) {
            abort(422, $validator->errors()->first());
        }

        return $validator->validated();
    }

    /**
     * @return array{0: string, 1: list<string>, 2: LazyCollection<int, list<string|int|null>>}
     */
    private function clientsReport(?string $from, ?string $to): array
    {
        $query = Client::query();
        $this->applyCreatedDateFilter($query, $from, $to);

        $rows = $query->lazyByIdDesc(500)->map(fn (Client $client): array => [
            $client->id,
            $client->client_name,
            $client->business_name,
            $client->address,
            $client->residential_address,
            $client->tin,
            $client->tel_phone_number,
            $client->email_address,
            $client->created_at?->format('Y-m-d'),
        ]);

        return ['Client Records', ['ID', 'Name', 'Business Name', 'Business Address', 'Residential Address', 'TIN', 'Contact Number', 'Email Address', 'Created'], $rows];
    }

    /**
     * @return array{0: string, 1: list<string>, 2: LazyCollection<int, list<string|int|null>>}
     */
    private function tasksReport(?string $from, ?string $to): array
    {
        $query = Task::query();
        $this->applyCreatedDateFilter($query, $from, $to);

        $rows = $query->lazyByIdDesc(500)->map(fn (Task $task): array => [
            $task->id,
            $task->task_name,
            $task->created_at?->format('Y-m-d'),
        ]);

        return ['Task Records', ['ID', 'Task Name', 'Created'], $rows];
    }

    /**
     * @return array{0: string, 1: list<string>, 2: LazyCollection<int, list<string|int|null>>}
     */
    private function bookingsReport(?string $from, ?string $to): array
    {
        $query = TaskMonitoring::query()
            ->with(['client:id,client_name', 'task:id,task_name']);
        $this->applyReceivedDateFilter($query, $from, $to);

        $rows = $query->lazyByIdDesc(500)->map(fn (TaskMonitoring $booking): array => [
            $booking->id,
            $booking->client?->client_name,
            $booking->task?->task_name,
            $booking->date_task_received?->format('Y-m-d'),
            ucfirst($booking->submission_status ?: 'pending'),
            $booking->created_at?->format('Y-m-d'),
        ]);

        return ['Booking Records', ['ID', 'Client', 'Task', 'Date Received', 'Status', 'Created'], $rows];
    }

    /**
     * @return array{0: string, 1: list<string>, 2: LazyCollection<int, list<string|int|null>>}
     */
    private function responsibleContactsReport(?string $from, ?string $to): array
    {
        $bookingQuery = TaskMonitoring::query();
        $this->applyReceivedDateFilter($bookingQuery, $from, $to);
        $workload = $bookingQuery
            ->selectRaw('assigned_responsible_person_id, COUNT(*) as total')
            ->groupBy('assigned_responsible_person_id')
            ->get()
            ->keyBy('assigned_responsible_person_id');

        $rows = Client::query()
            ->whereIn('id', $workload->keys())
            ->select(['id', 'client_name', 'contact_person'])
            ->lazyByIdDesc(500)
            ->map(fn (Client $client): array => [
                $client->id,
                $client->client_name,
                $client->contact_person,
                (int) ($workload->get($client->id)?->total ?? 0),
            ]);

        return ['Responsible Contact Workload', ['Client ID', 'Client', 'Responsible Contact', 'Assigned Bookings'], $rows];
    }

    private function applyCreatedDateFilter($query, ?string $from, ?string $to): void
    {
        if ($from !== null) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate('created_at', '<=', $to);
        }
    }

    private function applyReceivedDateFilter($query, ?string $from, ?string $to): void
    {
        if ($from !== null) {
            $query->whereDate('date_task_received', '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate('date_task_received', '<=', $to);
        }
    }

    /**
     * @param  iterable<list<string|int|null>>  $rows
     * @return list<list<string|int|null>>
     */
    private function boundedPdfRows(iterable $rows): array
    {
        $boundedRows = [];
        foreach ($rows as $row) {
            if (count($boundedRows) >= self::PDF_ROW_LIMIT) {
                abort(422, __('This report is too large for print or PDF. Narrow the date range or export CSV.'));
            }

            $boundedRows[] = $row;
        }

        return $boundedRows;
    }

    private function safeCsvCell(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
