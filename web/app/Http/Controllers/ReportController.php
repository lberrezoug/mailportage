<?php

namespace App\Http\Controllers;

use App\Import\CsvWriter;
use App\Models\Transfer;
use App\Reports\Missing;
use App\Reports\PdfReport;
use App\Reports\Report;
use App\Services\Migrations;
use App\Services\Overview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** The proof that the customer keeps. Everybody of the organisation may read it. */
final class ReportController
{
    /** The servers choose the number of folders and their names: the file must fit in memory. */
    private const MOST_ROWS = 100_000;

    private function report(string $id): Report
    {
        return new Report(new Overview(Transfer::query()->findOrFail($id)));
    }

    public function show(string $transfer): View
    {
        return view('migrations.report', ['report' => $this->report($transfer)]);
    }

    public function pdf(string $transfer): Response
    {
        $report = $this->report($transfer);

        return $this->file((new PdfReport($report))->render(), $report, 'pdf', 'application/pdf');
    }

    public function folders(string $transfer): Response
    {
        $report = $this->report($transfer);
        $rows = function () use ($report): \Generator {
            yield [__('report.source_account'), __('report.account'), __('report.folder'), __('report.to'), __('report.at_source'), __('report.dest'), __('report.bytes'), __('report.state')];
            $n = 0;
            foreach ($report->folders() as [$a, $f]) {
                if (++$n > self::MOST_ROWS) {
                    yield [__('report.csv_cut', ['count' => self::MOST_ROWS]), '', '', '', null, null, null, ''];

                    return;
                }
                yield [$a->from, $a->user, $f['folder'] ?? '', $f['to'] ?? '', $f['source'] ?? null, $f['dest'] ?? null, $f['bytes'] ?? null, __("migrations.state_{$a->state}")];
            }
        };

        return $this->file(CsvWriter::write($rows()), $report, 'csv', 'text/csv; charset=utf-8');
    }

    public function missing(string $transfer): Response
    {
        $report = $this->report($transfer);
        $rows = [[__('report.account'), __('report.folder'), __('report.subject'), __('report.date'), __('report.bytes'), __('report.answer')],
            ...array_map(fn (Missing $m): array => [$m->account, $m->folder, $m->subject, $m->date, $m->size, $m->answer], $report->missing())];

        return $this->file(CsvWriter::write($rows), $report, 'csv', 'text/csv; charset=utf-8', '-not-copied');
    }

    public function finish(string $transfer, Migrations $migrations): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = Transfer::query()->findOrFail($transfer);
        $migrations->finish($transfer);

        return redirect("/migrations/{$transfer->id}/report")->with('status', __('report.finished'));
    }

    private function file(string $content, Report $report, string $extension, string $type, string $suffix = ''): Response
    {
        $name = Str::limit(Str::slug($report->overview->transfer->name), 60, '') ?: 'migration';

        return new Response($content, 200, ['Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"report-$name$suffix.$extension\""]);
    }
}
