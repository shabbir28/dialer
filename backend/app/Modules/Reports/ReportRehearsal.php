<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Provider\MockReportObservations;
use Illuminate\Support\Collection;

final class ReportRehearsal
{
    public const REPORTS = [
        'Concurrency History','Live Calls','Campaign Performance','Remote Agent Performance',
        'Transfers','Fronting & Closing','Transfer Performance','AMD Report','Schedule Adherence',
        'Skipped Leads','Inbound SLA','IVR Analytics','Call-Control Audit','API Audit','Lead Journey','SIP Report','Caller ID Sources',
    ];
    public const TRANSFER_GROUPS = ['list-trunk', 'trunk-cid', 'trunk', 'cid', 'amd'];

    public function __construct(private readonly MockReportObservations $source) {}

    public function run(string $report, string $scenario, string $group = 'list-trunk'): array
    {
        $events = $this->source->scenario($scenario);
        $calls = collect($events['calls'] ?? []);
        $transfers = collect($events['transfers'] ?? []);
        $summary = static function (Collection $items, string $key, callable $metrics): array {
            return $items->groupBy($key)->sortKeys()->map(fn ($set, $name) => [$name, ...$metrics($set)])->values()->all();
        };
        $detail = static fn (array $items, array $columns): array => array_map(
            static fn ($row) => array_map(static fn ($key) => $row[$key], $columns), array_values($items)
        );
        $pct = static fn (int|float $part, int|float $total): ?float => $total > 0 ? round(100 * $part / $total, 1) : null;
        [$columns,$rows] = match ($report) {
            'Concurrency History' => [['Minute','Channels','Agents'], $detail($events['samples'] ?? [], ['minute','channels','agents'])],
            'Live Calls' => [['At snapshot','Call','Direction','State','Agent'], $detail($calls->whereIn('state',['Connected','Ringing'])->all(), ['at','id','direction','state','agent'])],
            'Campaign Performance' => [['Campaign','Attempts','Connect %','Abandon %','Talk seconds','Sales'], $summary($calls,'campaign',
                fn ($s) => [$s->count(),$pct($s->sum('connected'),$s->count()),$pct($s->sum('abandoned'),$s->count()),$s->sum('talk'),$s->sum('sale')])],
            'Remote Agent Performance' => [['Remote agent','Offers','Accepted','Not connected','Connected %','Talk seconds'], $summary($calls,'remote',
                fn ($s) => [$s->count(),$s->sum('connected'),$s->count()-$s->sum('connected'),$pct($s->sum('connected'),$s->count()),$s->sum('talk')])],
            'Transfers' => [['Result','Transfers'], $summary($transfers,'result',fn ($s) => [$s->count()])],
            'Fronting & Closing' => [['Fronter','Closer','Outcome','Sales'], $detail($transfers->all(),['fronter','closer','result','sale'])],
            'Transfer Performance' => $this->transferBreakdown($transfers, $group, $pct),
            'AMD Report' => [['Campaign','Verdict','Calls'], $calls->groupBy(['campaign','amd'])->flatMap(fn ($results,$campaign) =>
                $results->map(fn ($s,$verdict) => [$campaign,$verdict,$s->count()])->values())->values()->all()],
            'Schedule Adherence' => [['Agent','Scheduled min','Attended min','Adherence %'], array_map(fn ($s) =>
                [$s['agent'],$s['planned'],$s['attended'],$pct($s['attended'],$s['planned'])],$events['shifts'] ?? [])],
            'Skipped Leads' => [['Campaign','Agent','Skipped leads'], collect($events['skips'] ?? [])->groupBy(['campaign','agent'])->flatMap(fn ($agents,$campaign) =>
                $agents->map(fn ($s,$agent) => [$campaign,$agent,$s->count()])->values())->values()->all()],
            'Inbound SLA' => [['Queue','Offered','Answered','Abandoned','Answered within 20s %'], $summary($calls->where('direction','inbound'),'queue',
                fn ($s) => [$s->count(),$s->sum('connected'),$s->sum('abandoned'),$pct($s->where('connected',1)->where('wait','<=',20)->count(),$s->count())])],
            'IVR Analytics' => [['Menu','Digit','Selections','Invalid'], collect($events['ivr'] ?? [])->groupBy(['menu','digit'])->flatMap(fn ($digits,$menu) =>
                $digits->map(fn ($s,$digit) => [$menu,(string)$digit,$s->count(),$s->where('valid',0)->count()])->values())->values()->all()],
            'Call-Control Audit' => [['Time','Client','Action','Call','Outcome'], $detail($events['control'] ?? [],['at','client','action','call','outcome'])],
            'API Audit' => [['Time','Client','Operation','Result','Latency ms'], $detail($events['api'] ?? [],['at','client','operation','result','ms'])],
            'Lead Journey' => [['Time','Lead','Field','Previous','New value','Actor'], $detail($events['journey'] ?? [],['at','lead','field','before','after','actor'])],
            'Caller ID Sources' => [['Source','Carrier','Calls','Answered','Answer rate %','Average talk seconds','Last SIP code'],
                $calls->groupBy(['caller_id_source','trunk'])->flatMap(fn ($carriers,$source) =>
                    $carriers->map(fn ($set,$trunk) => [$source,$trunk,$set->count(),$set->sum('connected'),
                        $pct($set->sum('connected'),$set->count()),$this->averageTalk($set),$set->sortBy('at')->last()['sip']])->values()
                )->values()->all()],
            'SIP Report' => [['Trunk','Attempts','Answered','ASR %','ACD seconds','Mean PDD ms','Rejection %','Last SIP code'], $summary($calls,'trunk',
                fn ($s) => [$s->count(),$s->sum('connected'),$pct($s->sum('connected'),$s->count()),$this->averageTalk($s),
                    round($s->avg('pdd'),1),$pct($s->where('sip','>=',400)->count(),$s->count()),$s->sortBy('at')->last()['sip']])],
        };
        return ['source'=>'mock-report-replay','scenario'=>$scenario,'report'=>$report,'columns'=>$columns,'rows'=>$rows];
    }

    private function transferBreakdown(Collection $transfers, string $group, callable $pct): array
    {
        $dimensions = match ($group) {
            'trunk-cid' => ['trunk'=>'Trunk','caller_id_source'=>'Caller ID source'],
            'trunk' => ['trunk'=>'Trunk'],
            'cid' => ['caller_id_source'=>'Caller ID source'],
            'amd' => ['amd'=>'AMD result'],
            default => ['list'=>'List','trunk'=>'Trunk'],
        };
        $keys = array_keys($dimensions);
        $rows = $transfers->groupBy(fn ($row) => json_encode(array_map(fn ($key) => $row[$key], $keys), JSON_THROW_ON_ERROR))
            ->map(fn ($items) => [
                ...array_map(fn ($key) => $items->first()[$key], $keys),
                $items->count(),
                $pct($items->where('result','Connected')->count(), $items->count()),
            ])->values()->all();
        return [[...array_values($dimensions),'Attempts','Successful %'], $rows];
    }

    private function averageTalk(Collection $calls): ?float
    {
        $average = $calls->where('connected', 1)->avg('talk');
        return $average === null ? null : round($average, 1);
    }
}
