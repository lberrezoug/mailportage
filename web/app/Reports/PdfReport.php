<?php

namespace App\Reports;

use App\Services\Format;
use Com\Tecnick\Pdf\Tcpdf;

/** Draws the report. Only plain text cells are used: nothing in the data is ever interpreted. */
final class PdfReport
{
    private const LEFT = 15.0;

    private const RIGHT = 195.0;

    private const BOTTOM = 278.0;

    private const PINE = '#0f2b23';

    private const INK = '#13211c';

    private const SOFT = '#51625b';

    private const LINE = '#d5ddd8';

    private const RED = '#b3202c';

    /** A report is read by people: beyond this, the CSV file has everything. */
    private const MOST_MESSAGES = 300;

    private const MOST_FOLDERS = 1500;

    private readonly Tcpdf $pdf;

    private float $y = 0;

    private int $pages = 0;

    public function __construct(private readonly Report $report)
    {
        // The library may read our fonts, and nothing else: no other file, no address.
        $this->pdf = new Tcpdf('mm', true, true, true, '', null, ['allowedPaths' => [resource_path('pdf')], 'allowedHosts' => []]);
    }

    public function render(): string
    {
        $r = $this->report;
        $t = $r->totals();
        $name = $r->overview->transfer->name;
        $this->pdf->setTitle(__('report.title', ['name' => $name]));
        $this->pdf->setCreator((string) config('app.name'));
        $this->page();
        $this->cover($name);

        $facts = [[Format::number($t['source']), __('report.at_source')], [Format::number($t['found']), __('report.found')], [Format::number($t['duplicates']), __('report.set_aside')],
            [Format::number($t['missing']), __('report.missing')], [Format::bytes($t['bytes']), __('report.volume')], ["{$t['done']} / {$t['accounts']}", __('report.accounts')]];
        foreach ($facts as $i => [$figure, $word]) {
            $this->text($figure, self::LEFT + $i * 30, $this->y, 29, 8, 14, bold: true);
            $this->text($word, self::LEFT + $i * 30, $this->y + 8, 29, 5, 7.5, self::SOFT);
        }
        $this->y += 20;
        $this->paragraph(__('report.how_counted'));

        $this->heading(__('report.by_account'));
        $columns = [[55, 'L', __('report.account')], [18, 'R', __('report.source')], [20, 'R', __('report.found_short')], [18, 'R', __('report.duplicate')], [20, 'R', __('report.missing')], [49, 'L', __('report.state')]];
        $this->table($columns, array_map(fn (Account $a): array => [$a->user, $a->measured ? Format::number($a->source) : '–', $a->measured ? Format::number($a->found) : '–',
            $a->measured ? Format::number($a->duplicates) : '–', $a->measured ? Format::number($a->missing) : '–', __("migrations.state_{$a->state}")], $r->accounts), fn (array $row): ?string => ! in_array($row[4], ['0', '–'], true) ? self::RED : null);
        $this->table($columns, [[__('report.total'), Format::number($t['source']), Format::number($t['found']), Format::number($t['duplicates']), Format::number($t['missing']), '']], bold: true, head: false);

        $missing = $r->missing();
        if ($t['missing'] > 0 || $missing !== []) {
            $this->heading(__('report.missing_title'));
            $this->table([[50, 'L', __('report.account')], [38, 'L', __('report.folder')], [48, 'L', __('report.subject')], [44, 'L', __('report.answer')]],
                array_map(fn (Missing $m): array => [$m->account, $m->folder, $m->subject === '' ? '–' : $m->subject, $m->answer], array_slice($missing, 0, self::MOST_MESSAGES)));
            $undescribed = max(0, $t['missing'] - count($missing)) + max(0, count($missing) - self::MOST_MESSAGES);
            $undescribed === 0 ?: $this->paragraph(trans_choice('report.not_listed', $undescribed, ['count' => Format::number($undescribed)]));
        }

        $failed = array_filter($r->accounts, fn (Account $a): bool => $r->why($a) !== '');
        if ($failed !== []) {
            $this->heading(__('report.remarks'));
            $this->table([[78, 'L', __('report.account')], [102, 'L', __('report.remark')]], array_map(fn (Account $a): array => [$a->user, $r->why($a)], array_values($failed)));
        }

        $this->heading(__('report.to_know'));
        foreach ($this->notes($t['duplicates']) as $note) {
            $this->paragraph($note);
        }

        $this->folders();
        $this->footers();

        return $this->pdf->getOutPDFString();
    }

    private function cover(string $name): void
    {
        $t = $this->report->overview->transfer;
        $this->rectangle(0, 0, 210, 52, self::PINE);
        $this->text((string) config('app.name'), self::LEFT, 10, 90, 6, 10, '#ffffff', bold: true);
        $this->text(__('report.heading'), self::LEFT, 19, 180, 6, 10, '#bcd3c9');
        $this->text($name, self::LEFT, 25, 180, 10, 20, '#ffffff', bold: true);
        $this->text("{$t->source_host}  >  {$t->dest_host}", self::LEFT, 36, 180, 6, 10, '#ffffff');
        $this->y = 60;
        $verdict = $this->report->verdict();
        $this->text(__("report.verdict_$verdict"), self::LEFT, $this->y, 180, 7, 12, $verdict === 'complete' ? '#0c5a44' : ($verdict === 'partial' || $verdict === 'nothing' ? self::RED : '#7f5600'), bold: true);
        $this->text($this->report->compared(), self::LEFT, $this->y + 6.5, 180, 5, 9, self::SOFT);
        $this->y += 17;
    }

    /** @return list<string> */
    private function notes(int $duplicates): array
    {
        $out = [];
        foreach ($this->report->leftOut() as $reason => $folders) {
            $out[] = __("report.left_$reason", ['folders' => implode(', ', array_slice($folders, 0, 12)).(count($folders) > 12 ? '...' : '')]);
        }
        $this->report->truncated() === [] ?: $out[] = __('report.truncated', ['accounts' => implode(', ', array_slice($this->report->truncated(), 0, 8))]);
        if ($duplicates > 0) {
            $out[] = trans_choice('report.duplicates', $duplicates, ['count' => Format::number($duplicates)]);
        }
        $out[] = __('report.not_only_mail');
        $out[] = __('report.cut');

        return $out;
    }

    private function folders(): void
    {
        $rows = [];
        $more = false;
        foreach ($this->report->folders() as [$a, $f]) {
            if ($f === null) {
                continue;
            }
            if ($more = count($rows) >= self::MOST_FOLDERS) {
                break;
            }
            $rows[] = [$a->user, $f['folder'], $f['to'] === '' ? '–' : $f['to'], Format::number($f['source']), $f['dest'] === null ? '–' : Format::number($f['dest'])];
        }
        if ($rows === []) {
            return;
        }
        $this->heading(__('report.by_folder'));
        $this->paragraph(__('report.by_folder_help'));
        $this->table([[56, 'L', __('report.account')], [46, 'L', __('report.folder')], [40, 'L', __('report.to')], [19, 'R', __('report.source')], [19, 'R', __('report.dest')]], $rows);
        ! $more ?: $this->paragraph(__('report.more_in_csv'));
    }

    private function page(): void
    {
        $this->pdf->addPage(['format' => 'A4', 'orientation' => 'P']);
        $this->pages++;
        $this->y = 18;
    }

    private function room(float $height): void
    {
        if ($this->y + $height > self::BOTTOM) {
            $this->page();
        }
    }

    private function heading(string $text): void
    {
        $this->room(28);
        $this->y += 6;
        $this->text($text, self::LEFT, $this->y, 180, 8, 13, bold: true);
        $this->y += 10;
    }

    private function paragraph(string $text): void
    {
        // About 118 letters of this size in 180 mm; the library cuts no word, so neither do we.
        foreach (explode("\n", wordwrap(preg_replace('/\s+/u', ' ', $text) ?? '', 112, "\n", false)) as $line) {
            $this->room(5);
            $this->text($line, self::LEFT, $this->y, 180, 5, 9, self::SOFT);
            $this->y += 4.6;
        }
        $this->y += 1.5;
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string}>  $columns  width, side, title
     * @param  list<list<string>>  $rows
     * @param  (callable(list<string>): ?string)|null  $colour
     */
    private function table(array $columns, array $rows, ?callable $colour = null, bool $bold = false, bool $head = true): void
    {
        $titles = array_column($columns, 2);
        if ($head) {
            $this->row($columns, $titles, self::SOFT, false, 0.35);
        }
        foreach ($rows as $row) {
            if ($this->y + 6.6 > self::BOTTOM) {
                $this->page();
                $this->row($columns, $titles, self::SOFT, false, 0.35);
            }
            $this->row($columns, $row, ($colour === null ? null : $colour($row)) ?? self::INK, $bold, 0.12);
        }
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string}>  $columns
     * @param  list<string>  $cells
     */
    private function row(array $columns, array $cells, string $colour, bool $bold, float $rule): void
    {
        $x = self::LEFT;
        foreach ($columns as $i => [$width, $side]) {
            // Some air between a number and the words that follow it.
            $air = $side === 'L' && $i > 0 && $columns[$i - 1][1] === 'R' ? 4 : 0;
            $this->text($cells[$i], $x + $air, $this->y, $width - 2 - $air, 5.6, 8.5, $colour, $bold, $side);
            $x += $width;
        }
        $this->y += 6.2;
        $this->pdf->page->addContent($this->pdf->graph->getLine(self::LEFT, $this->y, self::RIGHT, $this->y, ['lineWidth' => $rule, 'lineColor' => $rule > 0.2 ? self::INK : self::LINE]));
        $this->y += 0.4;
    }

    private function footers(): void
    {
        $by = config('mailportage.operator_name') ?: config('app.name');
        for ($i = 0; $i < $this->pages; $i++) {
            $this->pdf->page->setCurrentPage($i);
            $this->text(__('report.made', ['by' => $by, 'when' => Format::when(now())]), self::LEFT, 284, 140, 5, 8, self::SOFT);
            $this->text(($i + 1).' / '.$this->pages, 165, 284, 30, 5, 8, self::SOFT, side: 'R');
        }
    }

    private function rectangle(float $x, float $y, float $w, float $h, string $colour): void
    {
        $this->pdf->page->addContent($this->pdf->graph->getBasicRect($x, $y, $w, $h, 'F', ['fillColor' => $colour, 'lineWidth' => 0]));
    }

    /** One line, cut when it is too long for its place. */
    private function text(string $text, float $x, float $y, float $w, float $h, float $size, string $colour = self::INK, bool $bold = false, string $side = 'L'): void
    {
        $text = trim((string) preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', mb_substr($text, 0, 300)));
        if ($text === '') {
            return;
        }
        // Plex has the European alphabets, DejaVu nearly all the others.
        $file = preg_match('/^[\x{20}-\x{17F}\x{2010}-\x{2026}\x{202F}\x{20AC}]*$/u', $text) === 1 ? ($bold ? 'plexsemib' : 'plex') : 'dejavusans';
        // Asked again each time: the library measures the text with the font on top.
        $out = $this->pdf->font->insert($this->pdf->pon, $file, '', $size, null, null, resource_path("pdf/$file.json"))['out'];
        $this->pdf->page->addContent($this->pdf->color->getPdfColor($colour).$out
            .$this->pdf->getTextCell($text, $x, $y, $w, $h, valign: 'C', halign: $side, drawcell: false, clip: false, fit: 'T'));
    }
}
