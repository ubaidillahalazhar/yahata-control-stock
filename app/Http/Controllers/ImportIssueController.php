<?php

namespace App\Http\Controllers;

use App\Models\ToolImportIssue;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Excel Belum Lengkap": baris master Excel yang ditahan pada import terakhir.
 */
class ImportIssueController extends Controller
{
    public function index(): Response
    {
        $issues = ToolImportIssue::query()->orderBy('excel_row')->get();

        return Inertia::render('ImportIssues/Index', [
            'issues' => $issues->map(fn (ToolImportIssue $issue): array => [
                'id' => $issue->id,
                'excel_row' => $issue->excel_row,
                'no' => $issue->row_data['no'] ?? null,
                'tools_name_yes' => $issue->tools_name_yes,
                'machine_name' => $issue->row_data['machine_name'] ?? null,
                'part_no' => $issue->row_data['part_no'] ?? null,
                'problems' => $issue->problems,
            ]),
            'referenceNo' => $issues->first()?->reference_no,
            'importedAt' => $issues->first()?->created_at?->format('d/m/Y H:i'),
        ]);
    }
}
