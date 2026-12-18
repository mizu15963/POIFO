<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Kpi\KpiReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A19 KPI（機能仕様 9.3）。会員・案件・成果・換金の数を日別・月別に出す。個人の情報は出さない。
 */
class KpiController extends Controller
{
    public function __construct(private KpiReport $report) {}

    public function index(Request $request): View
    {
        $month = $this->month($request);

        return view('admin.kpi.index', [
            'month' => $month,
            'daily' => $this->report->daily($month),
            'monthly' => $this->report->monthly($month),
            'snapshot' => $this->report->snapshot(),
        ]);
    }

    /** 日別（選んだ月）または月別（選んだ月までの12か月）の CSV */
    public function export(Request $request): StreamedResponse
    {
        $month = $this->month($request);
        $monthly = $request->query('type') === 'monthly';

        $columns = KpiReport::COLUMNS;
        if ($monthly) {
            $columns += ['members_end' => '月末の会員数', 'cohort_clicked' => 'その月の登録者のうちクリックした人数', 'cohort_converted' => 'その月の登録者のうち成果が出た人数'];
            $rows = $this->report->monthly($month);
        } else {
            $rows = $this->report->daily($month);
        }

        $name = 'poifo-kpi-'.($monthly ? 'monthly-' : 'daily-').$month->format('Ym').'.csv';

        return response()->streamDownload(function () use ($rows, $columns, $monthly) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [$monthly ? '月' : '日付', ...array_values($columns)], escape: '', eol: "\r\n");
            foreach ($rows as $key => $row) {
                fputcsv($out, [$key, ...array_map(fn ($c) => $row[$c] ?? '', array_keys($columns))], escape: '', eol: "\r\n");
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function month(Request $request): CarbonImmutable
    {
        $value = (string) $request->query('month', '');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            return CarbonImmutable::createFromFormat('Y-m-d', $value.'-01')->startOfDay();
        }

        return CarbonImmutable::now()->startOfMonth();
    }
}
